<?php

use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LazadaBrand;
use App\Models\LazadaCategory;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingComponent;
use App\Models\MarketplaceListingDetail;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * "จัดการ" on ค้นหารายการสินค้ามาร์เกตเพลส: the listing's marketplace category / brand and the PIM
 * ones bound to them (categories.{platform}_category_id, brands.{platform}_brand_id).
 */
function mlmUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'MLM '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function mlmEditor(): User
{
    return mlmUser([
        ['marketplace', 'list_marketplace'],
        ['marketplace_lazada', 'edit_category_mapping_lazada'],
        ['marketplace_lazada', 'edit_brand_mapping_lazada'],
    ]);
}

function mlmShop(string $platformName = 'Lazada'): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'MLM '.uniqid()]);
}

/** a listing whose detail (category 12121 / brand 900) is already fetched — no API call */
function mlmListing(SalesPlatformShop $shop, array $detail = []): MarketplaceListing
{
    $itemId = (string) random_int(1_000_000, 9_999_999);
    MarketplaceListingDetail::create(array_merge([
        'sales_platform_shop_id' => $shop->id,
        'platform' => strtolower((string) $shop->platform?->name),
        'item_id' => $itemId,
        'category_id' => '12121',
        'category_name' => 'Drills',
        'brand_id' => '900',
        'brand_name' => 'Bosch',
        'fetched_at' => now(),
    ], $detail));

    return MarketplaceListing::create([
        'sales_platform_shop_id' => $shop->id,
        'platform' => strtolower((string) $shop->platform?->name),
        'item_id' => $itemId,
        'variant_id' => '',
        'seller_sku' => 'MLM-'.uniqid(),
        'name' => 'Drill',
        'is_active' => true,
    ]);
}

function mlmPimCategory(string $name, array $attrs = []): Category
{
    return Category::create(array_merge(['code' => 'MLM-'.uniqid(), 'name' => $name, 'slug' => 'mlm-'.uniqid(), 'is_active' => true], $attrs));
}

beforeEach(function () {
    LazadaCategory::firstOrCreate(['id' => 100], ['name' => 'Tools', 'is_leaf' => false]);
    LazadaCategory::updateOrCreate(['id' => 12121], ['name' => 'Drills', 'parent_id' => 100, 'is_leaf' => true]);
    LazadaCategory::updateOrCreate(['id' => 12122], ['name' => 'Saws', 'parent_id' => 100, 'is_leaf' => true]);
    LazadaBrand::updateOrCreate(['id' => 900], ['name' => 'Bosch']);
    LazadaBrand::updateOrCreate(['id' => 901], ['name' => 'Makita']);
    $this->shop = mlmShop();
});

test('show lists the marketplace category / brand and the PIM ones bound to them', function () {
    mlmEditor();
    $root = mlmPimCategory('เครื่องมือ');
    $bound = mlmPimCategory('สว่าน', ['parent_id' => $root->id, 'lazada_category_id' => 12121]);
    mlmPimCategory('เลื่อย', ['lazada_category_id' => 12122]);
    $brand = Brand::create(['code' => 'MLM-B-'.uniqid(), 'name' => 'Bosch PIM', 'lazada_brand_id' => 900]);
    $listing = mlmListing($this->shop);

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertOk()->json();

    expect($json['platform'])->toBe('lazada')
        ->and($json['editable'])->toBeTrue()
        ->and($json['category']['id'])->toBe('12121')
        ->and($json['category']['synced'])->toBe(['id' => '12121', 'name' => 'Drills', 'path' => 'Tools > Drills', 'is_leaf' => true])
        ->and($json['category']['bound'])->toBe([['id' => $bound->id, 'name' => 'สว่าน', 'path' => 'เครื่องมือ > สว่าน']])
        ->and($json['category']['can_edit'])->toBeTrue()
        ->and($json['brand']['synced'])->toBe(['id' => '900', 'name' => 'Bosch'])
        ->and($json['brand']['bound'])->toBe([['id' => $brand->id, 'name' => 'Bosch PIM']])
        ->and($json['brand']['can_edit'])->toBeTrue();
});

test('a brand the platform reports by name only is found by its exact name', function () {
    mlmEditor();
    $listing = mlmListing($this->shop, ['brand_id' => null, 'brand_name' => 'makita']);

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertOk()->json();

    expect($json['brand']['synced'])->toBe(['id' => '901', 'name' => 'Makita']);
});

test('saving the category binds the chosen PIM categories, unbinds the dropped ones, and reports one moved from another category', function () {
    mlmEditor();
    $kept = mlmPimCategory('kept', ['lazada_category_id' => 12121]);
    $dropped = mlmPimCategory('dropped', ['lazada_category_id' => 12121]);
    $moved = mlmPimCategory('moved', ['lazada_category_id' => 12122]);
    $added = mlmPimCategory('added');
    $listing = mlmListing($this->shop);

    $json = $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/category", [
        'category_ids' => [$kept->id, $moved->id, $added->id],
    ])->assertOk()->json();

    expect($kept->fresh()->lazada_category_id)->toBe(12121)
        ->and($dropped->fresh()->lazada_category_id)->toBeNull()
        ->and($moved->fresh()->lazada_category_id)->toBe(12121)
        ->and($added->fresh()->lazada_category_id)->toBe(12121)
        ->and($json['changed'])->toBe(3)
        ->and($json['moved'])->toBe([['id' => $moved->id, 'name' => 'moved', 'from' => 12122]])
        ->and(collect($json['category']['bound'])->pluck('id')->sort()->values()->all())->toBe(collect([$kept->id, $moved->id, $added->id])->sort()->values()->all())
        ->and(AuditLog::where('event', 'lazada_category_mapped')->where('auditable_id', $dropped->id)->exists())->toBeTrue();
});

test('saving the brand binds the chosen PIM brands and unbinds the dropped ones', function () {
    mlmEditor();
    $old = Brand::create(['code' => 'MLM-B-'.uniqid(), 'name' => 'Old', 'lazada_brand_id' => 900]);
    $new = Brand::create(['code' => 'MLM-B-'.uniqid(), 'name' => 'New']);
    $listing = mlmListing($this->shop);

    $json = $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/brand", ['brand_ids' => [$new->id]])
        ->assertOk()->json();

    expect($old->fresh()->lazada_brand_id)->toBeNull()
        ->and($new->fresh()->lazada_brand_id)->toBe(900)
        ->and($json['brand']['bound'])->toBe([['id' => $new->id, 'name' => 'New']])
        ->and(AuditLog::where('event', 'brand_lazada_mapped')->count())->toBe(2);
});

test('only a leaf category that is synced can be bound, and only a synced brand', function () {
    mlmEditor();
    $category = mlmPimCategory('x');
    $brand = Brand::create(['code' => 'MLM-B-'.uniqid(), 'name' => 'B']);

    $parent = mlmListing($this->shop, ['category_id' => '100']);
    $this->putJson("/catalog/marketplace/listing-search/listings/{$parent->id}/mapping/category", ['category_ids' => [$category->id]])
        ->assertStatus(422)->assertJsonPath('message', 'ผูกได้เฉพาะหมวดหมู่ย่อยสุด (leaf) ของแพลตฟอร์ม');

    $unsynced = mlmListing($this->shop, ['category_id' => '55555', 'brand_id' => '55555', 'brand_name' => 'Nobody']);
    $this->putJson("/catalog/marketplace/listing-search/listings/{$unsynced->id}/mapping/category", ['category_ids' => [$category->id]])->assertStatus(422);
    $this->putJson("/catalog/marketplace/listing-search/listings/{$unsynced->id}/mapping/brand", ['brand_ids' => [$brand->id]])->assertStatus(422);

    expect($category->fresh()->lazada_category_id)->toBeNull()
        ->and($brand->fresh()->lazada_brand_id)->toBeNull();
});

test('saving needs the platform\'s mapping permission; viewing only the marketplace one', function () {
    mlmUser([['marketplace', 'list_marketplace'], ['marketplace_lazada', 'edit_brand_mapping_lazada']]);
    $category = mlmPimCategory('x');
    $listing = mlmListing($this->shop);

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertOk()->json();
    expect($json['category']['can_edit'])->toBeFalse()
        ->and($json['brand']['can_edit'])->toBeTrue();

    $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/category", ['category_ids' => [$category->id]])->assertForbidden();
    expect($category->fresh()->lazada_category_id)->toBeNull();

    mlmUser([['products', 'list_products']]);
    $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertForbidden();
});

test('a shop the user cannot access is 403', function () {
    $user = mlmEditor();
    $allowed = mlmShop();
    $role = $user->roles()->first();
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $role->id, 'sales_platform_id' => $allowed->sales_platform_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $role->id, 'sales_platform_shop_id' => $allowed->id, 'created_at' => now(), 'updated_at' => now()]);
    $listing = mlmListing($this->shop);

    $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertForbidden();
    $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/brand", ['brand_ids' => []])->assertForbidden();
});

test('WooCommerce is shown read-only', function () {
    mlmUser([['marketplace', 'list_marketplace'], ['marketplace_woocommerce', 'edit_category_mapping_woocommerce']]);
    $listing = mlmListing(mlmShop('WooCommerce'));

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertOk()->json();
    expect($json['editable'])->toBeFalse()
        ->and($json['category']['can_edit'])->toBeFalse()
        ->and($json['category']['name'])->toBe('Drills');

    $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/category", ['category_ids' => []])->assertStatus(422);
});

test('the PIM pickers search with only the marketplace permission', function () {
    mlmUser([['marketplace', 'list_marketplace']]);

    $this->getJson('/catalog/marketplace/listing-search/pim-categories?q=x')->assertOk()->assertJsonStructure(['data']);
    $this->getJson('/catalog/marketplace/listing-search/pim-brands?q=x')->assertOk()->assertJsonStructure(['data']);
});

// --- รหัสสินค้า: the listing's own link to PIM ---

test('show lists the marketplace product codes and the PIM product it is linked to, or a bundle', function () {
    mlmUser([['marketplace', 'list_marketplace'], ['products', 'edit_products']]);
    $product = Product::create(['sku' => 'MLM-P-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $listing = mlmListing($this->shop);
    $listing->forceFill(['product_id' => $product->id, 'pack_quantity' => 3, 'match_method' => 'manual', 'variant_id' => '777'])->save();

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->assertOk()->json('product');

    expect($json)->toMatchArray(['seller_sku' => $listing->seller_sku, 'item_id' => $listing->item_id, 'variant_id' => '777', 'can_edit' => true])
        ->and($json['link'])->toMatchArray(['type' => 'single', 'pack_quantity' => 3, 'match_method' => 'manual'])
        ->and($json['link']['products'][0])->toMatchArray(['id' => $product->id, 'sku' => $product->sku, 'quantity' => null]);

    $bundle = mlmListing($this->shop);
    $other = Product::create(['sku' => 'MLM-P2-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    MarketplaceListingComponent::create(['marketplace_listing_id' => $bundle->id, 'product_id' => $product->id, 'quantity' => 2]);
    MarketplaceListingComponent::create(['marketplace_listing_id' => $bundle->id, 'product_id' => $other->id, 'quantity' => 1]);
    $bundle->forceFill(['match_method' => 'bundle'])->save();

    $link = $this->getJson("/catalog/marketplace/listing-search/listings/{$bundle->id}/mapping")->assertOk()->json('product.link');
    expect($link['type'])->toBe('bundle')
        ->and(collect($link['products'])->pluck('quantity', 'id')->all())->toBe([$product->id => 2, $other->id => 1]);

    $unlinked = mlmListing($this->shop);
    expect($this->getJson("/catalog/marketplace/listing-search/listings/{$unlinked->id}/mapping")->json('product.link'))->toBeNull();
});

test('saving the product links the listing to one PIM product (a pack of N), replacing a bundle, and null unlinks it', function () {
    $user = mlmUser([['marketplace', 'list_marketplace'], ['products', 'edit_products']]);
    $product = Product::create(['sku' => 'MLM-P-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $listing = mlmListing($this->shop);
    MarketplaceListingComponent::create(['marketplace_listing_id' => $listing->id, 'product_id' => $product->id, 'quantity' => 2]);

    $json = $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/product", ['product_id' => $product->id, 'pack_quantity' => 6])
        ->assertOk()->json('product.link');

    $listing->refresh();
    expect($listing->product_id)->toBe($product->id)
        ->and($listing->pack_quantity)->toBe(6)
        ->and($listing->match_method)->toBe('manual')
        ->and($listing->matched_by)->toBe($user->id)
        ->and($listing->components()->count())->toBe(0)
        ->and($json['type'])->toBe('single')
        ->and(AuditLog::where('event', 'marketplace_listing_linked')->where('auditable_id', $listing->id)->exists())->toBeTrue();

    // a pack of 1 is the product itself
    $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/product", ['product_id' => $product->id, 'pack_quantity' => 1])->assertOk();
    expect($listing->fresh()->pack_quantity)->toBeNull();

    $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/product", ['product_id' => null])
        ->assertOk()->assertJsonPath('product.link', null);
    expect($listing->fresh()->product_id)->toBeNull()
        ->and($listing->fresh()->match_method)->toBeNull()
        ->and(AuditLog::where('event', 'marketplace_listing_unlinked')->where('auditable_id', $listing->id)->exists())->toBeTrue();
});

test('linking the product needs products.edit_products, and works for WooCommerce too', function () {
    mlmUser([['marketplace', 'list_marketplace']]);
    $product = Product::create(['sku' => 'MLM-P-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $listing = mlmListing($this->shop);

    expect($this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping")->json('product.can_edit'))->toBeFalse();
    $this->putJson("/catalog/marketplace/listing-search/listings/{$listing->id}/mapping/product", ['product_id' => $product->id])->assertForbidden();
    expect($listing->fresh()->product_id)->toBeNull();

    mlmUser([['marketplace', 'list_marketplace'], ['products', 'edit_products']]);
    $woo = mlmListing(mlmShop('WooCommerce'));
    $this->putJson("/catalog/marketplace/listing-search/listings/{$woo->id}/mapping/product", ['product_id' => $product->id])->assertOk();
    expect($woo->fresh()->product_id)->toBe($product->id);
});
