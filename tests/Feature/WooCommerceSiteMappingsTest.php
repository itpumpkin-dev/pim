<?php

use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Models\ProductValue;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WooCommerceAttribute;
use App\Models\WooCommerceAttributeMapping;
use App\Models\WooCommerceBrand;
use App\Models\WooCommerceCategory;
use App\Models\WooCommerceSite;
use App\Services\Marketplace\MarketplaceSyncGate;
use App\Services\WooCommerce\WooCommerceProductSyncService;
use App\Services\WooCommerce\WooCommerceSiteContext;
use App\Services\WooCommerce\WooCommerceSiteMappings;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/**
 * Phase 2 of multi-site WooCommerce: each site has its own synced categories / brands / attributes
 * and mappings. The primary site's category / brand mappings stay in the single-site columns,
 * other sites' in woocommerce_site_* tables; a push uses its shop's site's mappings and term ids.
 */
function wsUser(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    $grants = [
        'marketplace_woocommerce' => ['edit_category_mapping_woocommerce', 'edit_brand_mapping_woocommerce', 'edit_attribute_mapping_woocommerce'],
        'marketplace_connections' => ['list_marketplace_connections', 'manage_marketplace_connections'],
    ];
    foreach ($grants as $resource => $actions) {
        foreach ($actions as $action) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
        }
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function wsSite(string $host, bool $primary = false): WooCommerceSite
{
    return WooCommerceSite::create(['name' => $host, 'url' => "https://{$host}", 'consumer_key' => 'ck_'.uniqid(), 'consumer_secret' => 'cs_'.uniqid(), 'is_primary' => $primary]);
}

function wsShop(WooCommerceSite $site): SalesPlatformShop
{
    $woo = SalesPlatform::firstOrCreate(['code' => 'woocommerce'], ['name' => 'WooCommerce']);

    return SalesPlatformShop::create(['sales_platform_id' => $woo->id, 'code' => 'woo_'.uniqid(), 'name' => $site->name, 'is_active' => true, 'woocommerce_site_id' => $site->id]);
}

beforeEach(function () {
    // the testing database was migrated with .env present, which moved a site in
    WooCommerceSite::query()->delete();
    $this->primary = wsSite('primary.example', true);
    $this->other = wsSite('other.example');
});

it('syncs categories, brands and attributes into the picked site only, keeping term ids apart', function () {
    wsUser();
    Http::fake([
        'other.example/wp-json/wc/v3/products/categories*' => Http::response([
            ['id' => 7, 'parent' => 0, 'name' => 'Tools'],
            ['id' => 8, 'parent' => 7, 'name' => 'Drills'],
        ]),
        'other.example/wp-json/wc/v3/products/brands*' => Http::response([['id' => 7, 'name' => 'Texus', 'slug' => 'texus']]),
        'other.example/wp-json/wc/v3/products/attributes*' => Http::response([['id' => 3, 'name' => 'Color', 'slug' => 'pa_color', 'type' => 'select']]),
    ]);
    // the primary site already has a term 7 of its own
    WooCommerceCategory::create(['id' => 7, 'name' => 'Primary seven', 'is_leaf' => true]);

    $site = '?woo_site='.$this->other->id;
    $this->post('/catalog/categories/sync-woocommerce'.$site)->assertSessionHas('success');
    $this->post('/catalog/brands/sync-woocommerce'.$site)->assertSessionHas('success');
    $this->postJson('/catalog/attributes/woocommerce-mapping/sync'.$site)->assertOk()->assertJson(['count' => 1]);
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'primary.example'));

    $tools = WooCommerceCategory::forSite($this->other->id)->where('term_id', 7)->first();
    $drills = WooCommerceCategory::forSite($this->other->id)->where('term_id', 8)->first();
    expect($tools->id)->not->toBe(7)
        ->and($tools->is_leaf)->toBeFalse()
        ->and($drills->parent_id)->toBe($tools->id)
        ->and($drills->is_leaf)->toBeTrue()
        ->and(WooCommerceCategory::find(7)->name)->toBe('Primary seven') // primary context
        ->and(WooCommerceCategory::count())->toBe(1)
        ->and(WooCommerceBrand::forSite($this->other->id)->value('name'))->toBe('Texus')
        ->and(WooCommerceAttribute::forSite($this->other->id)->value('term_id'))->toBe(3);

    // re-sync keeps our own ids (mappings point at them)
    $this->post('/catalog/categories/sync-woocommerce'.$site);
    expect(WooCommerceCategory::forSite($this->other->id)->where('term_id', 7)->value('id'))->toBe($tools->id);
});

it('maps categories and brands per site: the primary in the old columns, others in their own table', function () {
    wsUser();
    Attribute::firstOrCreate(['code' => 'pbrand'], ['type' => 'select']);
    $category = Category::create(['code' => 'cat_'.uniqid(), 'name' => 'Drills']);
    $brand = Brand::create(['code' => 'br_'.uniqid(), 'name' => 'Texus']);
    $primaryCat = WooCommerceCategory::create(['id' => 70, 'name' => 'P drills', 'is_leaf' => true]);
    $otherCat = WooCommerceCategory::query()->withoutGlobalScopes()->create(['woocommerce_site_id' => $this->other->id, 'term_id' => 70, 'name' => 'O drills', 'is_leaf' => true]);
    $otherBrand = WooCommerceBrand::query()->withoutGlobalScopes()->create(['woocommerce_site_id' => $this->other->id, 'term_id' => 5, 'name' => 'Texus']);

    $this->post('/catalog/categories/woocommerce-mapping', ['mappings' => [['category_id' => $category->id, 'woocommerce_category_id' => $primaryCat->id]]]);
    $this->post('/catalog/categories/woocommerce-mapping?woo_site='.$this->other->id, ['mappings' => [['category_id' => $category->id, 'woocommerce_category_id' => $otherCat->id]]]);
    // another site's category is refused for this site
    $this->post('/catalog/categories/woocommerce-mapping?woo_site='.$this->other->id, ['mappings' => [['category_id' => $category->id, 'woocommerce_category_id' => $primaryCat->id]]]);

    expect($category->fresh()->woocommerce_category_id)->toBe($primaryCat->id)
        ->and(DB::table('woocommerce_site_category_maps')->where('woocommerce_site_id', $this->other->id)->value('woocommerce_category_id'))->toBe($otherCat->id);

    $this->postJson('/catalog/brands/woocommerce-mapping?woo_site='.$this->other->id, ['mappings' => [['option_id' => $brand->id, 'marketplace_brand_id' => $otherBrand->id]]])
        ->assertOk()->assertJson(['updated' => 1]);
    expect($brand->fresh()->woocommerce_brand_id)->toBeNull()
        ->and(app(WooCommerceSiteMappings::class)->brandMap($this->other->id)->all())->toBe([$brand->id => $otherBrand->id]);

    $this->getJson('/catalog/categories/woocommerce-mapping/woocommerce-brands?woo_site='.$this->other->id)
        ->assertOk()->assertJsonPath('data.0.mapped.id', $brand->id)->assertJsonPath('data.0.term_id', 5);

    $this->get('/catalog/categories/woocommerce-mapping?filter=all&woo_site='.$this->other->id)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('catalog/categories/woocommerce-mapping')
            ->where('wooSites.current', $this->other->id)
            ->has('wooSites.sites', 2)
            ->has('categories.data', 1)
            ->where('categories.data.0.name', 'O drills')
            ->where('categories.data.0.mapped_categories.0.id', $category->id));
});

it('pushes to a non-primary site with that site\'s mappings and term ids', function () {
    $shop = wsShop($this->other);
    $product = Product::create(['sku' => 'TX-1']);
    $category = Category::create(['code' => 'cat_'.uniqid(), 'name' => 'Drills']);
    $product->categories()->attach($category->id);
    $brand = Brand::create(['code' => 'texus', 'name' => 'Texus']);
    $pbrand = Attribute::firstOrCreate(['code' => 'pbrand'], ['type' => 'select']);
    ProductValue::create(['product_id' => $product->id, 'attribute_id' => $pbrand->id, 'value' => 'texus']);

    WooCommerceSiteContext::using($this->other->id, function () use ($category, $brand, $product) {
        $name = Attribute::create(['code' => 'pname_'.uniqid(), 'type' => 'text']);
        $price = Attribute::create(['code' => 'price_'.uniqid(), 'type' => 'text']);
        $color = Attribute::create(['code' => 'color_'.uniqid(), 'type' => 'text']);
        foreach ([[$name, 'name'], [$price, 'price']] as [$attribute, $field]) {
            WooCommerceAttributeMapping::create(['attribute_id' => $attribute->id, 'target_field' => $field]);
        }
        $wcColor = WooCommerceAttribute::create(['term_id' => 33, 'name' => 'Color']);
        WooCommerceAttributeMapping::create(['attribute_id' => $color->id, 'target_field' => 'wc_attribute', 'woocommerce_attribute_id' => $wcColor->id]);
        foreach ([[$name, 'Drill'], [$price, '990'], [$color, 'Red']] as [$attribute, $value]) {
            ProductValue::create(['product_id' => $product->id, 'attribute_id' => $attribute->id, 'value' => $value]);
        }

        $wcCat = WooCommerceCategory::create(['term_id' => 44, 'name' => 'Drills', 'is_leaf' => true]);
        $wcBrand = WooCommerceBrand::create(['term_id' => 55, 'name' => 'Texus']);
        app(WooCommerceSiteMappings::class)->setCategory($this->other->id, $category, $wcCat->id);
        app(WooCommerceSiteMappings::class)->setBrand($this->other->id, $brand, $wcBrand->id);
    });

    $payload = WooCommerceProductSyncService::forShop($shop)->buildPayload($product, $shop);
    expect($payload['name'])->toBe('Drill')
        ->and($payload['categories'])->toBe([['id' => 44]])
        ->and($payload['brands'])->toBe([['id' => 55]])
        ->and($payload['attributes'])->toBe([['id' => 33, 'options' => ['Red'], 'visible' => true, 'variation' => false]]);

    // the primary site has none of these mappings
    expect(fn () => WooCommerceProductSyncService::forShop(wsShop($this->primary))->buildPayload($product, wsShop($this->primary)))
        ->toThrow(RuntimeException::class, 'missing a name or price');

    // the pre-push gate reads the shop's site too
    $gate = new MarketplaceSyncGate;
    $primaryShop = wsShop($this->primary);
    expect($gate->categoryMapped($product, 'woocommerce', $shop))->toBeTrue()
        ->and($gate->brandMapped($product, 'woocommerce', $shop))->toBeTrue()
        ->and($gate->categoryMapped($product, 'woocommerce', $primaryShop))->toBeFalse()
        ->and($gate->brandMapped($product, 'woocommerce', $primaryShop))->toBeFalse();
});

it('moves the mappings between the old columns and the per-site tables when the primary site changes', function () {
    wsUser();
    $category = Category::create(['code' => 'cat_'.uniqid(), 'name' => 'Drills']);
    $primaryCat = WooCommerceCategory::create(['id' => 70, 'name' => 'P', 'is_leaf' => true]);
    $otherCat = WooCommerceCategory::query()->withoutGlobalScopes()->create(['woocommerce_site_id' => $this->other->id, 'term_id' => 9, 'name' => 'O', 'is_leaf' => true]);
    $mappings = app(WooCommerceSiteMappings::class);
    $mappings->setCategory($this->primary->id, $category, $primaryCat->id);
    $mappings->setCategory($this->other->id, $category, $otherCat->id);

    $this->post('/catalog/marketplace-connections/woocommerce/sites/'.$this->other->id.'/primary')->assertSessionHas('success');

    expect(WooCommerceSite::primary()->id)->toBe($this->other->id)
        ->and($this->primary->fresh()->is_primary)->toBeFalse()
        ->and($category->fresh()->woocommerce_category_id)->toBe($otherCat->id)
        ->and($mappings->categoryMap($this->primary->id)->all())->toBe([$category->id => $primaryCat->id])
        ->and($mappings->categoryMap($this->other->id)->all())->toBe([$category->id => $otherCat->id])
        ->and(DB::table('woocommerce_site_category_maps')->count())->toBe(1);

    // and back
    $this->post('/catalog/marketplace-connections/woocommerce/sites/'.$this->primary->id.'/primary');
    expect($category->fresh()->woocommerce_category_id)->toBe($primaryCat->id)
        ->and($mappings->categoryMap($this->other->id)->all())->toBe([$category->id => $otherCat->id]);
});

it('starts a new site with the primary site\'s content mappings, keeps attribute mappings per site', function () {
    wsUser();
    $name = Attribute::create(['code' => 'pname_'.uniqid(), 'type' => 'text']);
    $color = Attribute::create(['code' => 'color_'.uniqid(), 'type' => 'text']);
    $wcColor = WooCommerceAttribute::create(['term_id' => 3, 'name' => 'Color']);
    WooCommerceAttributeMapping::create(['attribute_id' => $name->id, 'target_field' => 'name']);
    WooCommerceAttributeMapping::create(['attribute_id' => $color->id, 'target_field' => 'wc_attribute', 'woocommerce_attribute_id' => $wcColor->id]);

    $this->post('/catalog/marketplace-connections/woocommerce/sites', ['name' => 'New', 'url' => 'https://new.example', 'consumer_key' => 'ck_a1', 'consumer_secret' => 'cs_b2'])->assertSessionHas('success');
    $new = WooCommerceSite::where('url', 'https://new.example')->first();

    expect(WooCommerceAttributeMapping::forSite($new->id)->pluck('target_field', 'attribute_id')->all())->toBe([$name->id => 'name']);

    // saving for one site leaves the other alone; another site's attribute is refused
    $this->post('/catalog/attributes/woocommerce-mapping?woo_site='.$new->id, ['mappings' => [['attribute_id' => $name->id, 'target_field' => 'price']]])->assertSessionHasNoErrors();
    $this->post('/catalog/attributes/woocommerce-mapping?woo_site='.$new->id, ['mappings' => [['attribute_id' => $color->id, 'target_field' => 'wc_attribute', 'woocommerce_attribute_id' => $wcColor->id]]])
        ->assertSessionHasErrors('mappings.0.woocommerce_attribute_id');
    expect(WooCommerceAttributeMapping::forSite($new->id)->where('attribute_id', $name->id)->value('target_field'))->toBe('price')
        ->and(WooCommerceAttributeMapping::where('attribute_id', $name->id)->value('target_field'))->toBe('name');

    $this->get('/catalog/marketplace/woocommerce/attribute-mapping?woo_site='.$new->id)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('wooSites.current', $new->id)->has('wooCommerceAttributes', 0));
});

it('never removes the primary site', function () {
    wsUser();
    $this->other->delete();

    $this->delete('/catalog/marketplace-connections/woocommerce/sites/'.$this->primary->id)->assertSessionHas('error');
    expect(WooCommerceSite::count())->toBe(1);
});
