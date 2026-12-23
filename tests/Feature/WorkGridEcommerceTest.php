<?php

use App\Jobs\SyncProductToMarketplaceJob;
use App\Models\Attribute;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaCategory;
use App\Models\LazadaCategoryAttribute;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\Product;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WooCommerceAttributeMapping;
use App\Models\WooCommerceBrand;
use App\Models\WooCommerceCategory;
use App\Models\WooCommerceSite;
use App\Models\WorkGridView;
use App\Services\Catalog\EcommercePush;
use App\Services\Catalog\EcommerceReadiness;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

/**
 * ตารางงานแผนก › E-Commerce grid: its rows are the marketplace listings whose binding to PIM is
 * complete (ListingBindingStatus), one per listing, with a work status per listing.
 */
function wgeUser(array $actions = ['list_work_grids', 'create_work_grids', 'manage_work_grids']): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'WGE '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($actions as $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'work_grids', 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function wgeShop(string $platformName = 'WooCommerce'): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'WGE '.uniqid()]);
}

function wgeListing(SalesPlatformShop $shop, array $attrs = []): MarketplaceListing
{
    return MarketplaceListing::create(array_merge([
        'sales_platform_shop_id' => $shop->id,
        'platform' => strtolower((string) $shop->platform?->name),
        'item_id' => (string) random_int(1_000_000, 9_999_999),
        'variant_id' => '',
        'seller_sku' => 'WGE-'.uniqid(),
        'name' => 'Listing '.uniqid(),
        'status' => 'publish',
        'is_active' => true,
    ], $attrs));
}

/** a WooCommerce site whose name and price come from the given PIM attributes; the shops push to it */
function wgeWooSite(array $fields, SalesPlatformShop ...$shops): WooCommerceSite
{
    $site = WooCommerceSite::create(['name' => 'WGE '.uniqid(), 'url' => 'https://wge-'.uniqid().'.test']);
    foreach ($fields as $field => $attributeId) {
        WooCommerceAttributeMapping::create(['woocommerce_site_id' => $site->id, 'attribute_id' => $attributeId, 'target_field' => $field, 'sort_order' => 0]);
    }
    foreach ($shops as $shop) {
        $shop->forceFill(['woocommerce_site_id' => $site->id])->save();
    }

    return $site;
}

function wgeValue(Product $product, Attribute $attribute, string $value): void
{
    DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $attribute->id, 'value' => $value]);
}

beforeEach(function () {
    $this->caption = Attribute::create(['code' => 'wge_caption_'.uniqid(), 'type' => 'text']);
    $this->product = Product::create(['sku' => 'WGE-P-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $this->shop = wgeShop();
});

test('a grid made as E-Commerce lists the listings fully bound to PIM, with the E-Commerce columns', function () {
    wgeUser();
    $this->post('/catalog/work-grids', ['name' => 'Online', 'is_ecommerce' => true])->assertRedirect();
    $grid = WorkGridView::where('name', 'Online')->firstOrFail();
    expect($grid->is_ecommerce)->toBeTrue();
    // renaming keeps what the rows are
    $this->put("/catalog/work-grids/{$grid->id}", ['name' => 'Online 2', 'is_ecommerce' => false])->assertRedirect();
    expect($grid->fresh()->is_ecommerce)->toBeTrue();

    // WooCommerce: the product link is all its binding needs; an unlinked listing is not bound
    $bound = wgeListing($this->shop, ['product_id' => $this->product->id, 'variant_id' => '77']);
    wgeListing($this->shop);

    $this->get('/catalog/work-grids?view='.$grid->id)->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('current.is_ecommerce', true)
            ->where('views.0.is_ecommerce', true)
            ->where('rows.total', 1)
            ->where('rows.data.0.id', $bound->id)
            ->where('rows.data.0.product_id', $this->product->id)
            ->where('rows.data.0.sku', $this->product->sku)
            ->where('rows.data.0.name', $bound->name)
            ->where('rows.data.0.item_id', (string) $bound->item_id)
            ->where('rows.data.0.variant_id', '77')
            ->where('rows.data.0.platform', 'woocommerce')
            ->where('rows.data.0.platform_label', 'WooCommerce')
            ->where('rows.data.0.shop', $this->shop->name)
            ->where('rows.data.0.listing_status', 'publish')
            ->where('rows.data.0.work_status', 'done')
            // the status counts come after the page (deferred)
            ->missing('counts')
            ->loadDeferredProps(fn ($reload) => $reload->where('counts.all', 1)));

    // a product grid is unchanged
    $this->post('/catalog/work-grids', ['name' => 'Products'])->assertRedirect();
    expect(WorkGridView::where('name', 'Products')->first()->is_ecommerce)->toBeFalse();
});

test('the work status is per listing: done once its binding is complete (its being a row), or set by hand', function () {
    $user = wgeUser();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'columns' => [$this->caption->id], 'created_by' => $user->id]);
    $name = Attribute::create(['code' => 'wge_name_'.uniqid(), 'type' => 'text']);
    $price = Attribute::create(['code' => 'wge_price_'.uniqid(), 'type' => 'text']);
    $otherShop = wgeShop('WooCommerce');
    wgeWooSite(['name' => $name->id, 'price' => $price->id], $this->shop, $otherShop);
    $a = wgeListing($this->shop, ['product_id' => $this->product->id]);
    $b = wgeListing($otherShop, ['product_id' => $this->product->id]);
    wgeValue($this->product, $this->caption, 'hello');
    wgeValue($this->product, $name, 'Kettle');

    $statuses = fn () => collect($this->get("/catalog/work-grids?view={$grid->id}")->viewData('page')['props']['rows']['data'])->pluck('work_status', 'id');
    // bound (product, category, brand): done, whatever a push would still need (no price yet)
    expect($statuses()->all())->toBe([$a->id => 'done', $b->id => 'done']);

    $this->put("/catalog/work-grids/{$grid->id}/status", ['listing_id' => $a->id, 'status' => 'in_progress'])->assertRedirect();

    expect($statuses()->all())->toBe([$a->id => 'in_progress', $b->id => 'done']);

    $this->put("/catalog/work-grids/{$grid->id}/status", ['listing_id' => $a->id, 'status' => 'auto'])->assertRedirect();
    expect($statuses()[$a->id])->toBe('done');

    // only a row of the grid: a listing not bound to PIM is not
    $other = wgeListing($this->shop);
    $this->put("/catalog/work-grids/{$grid->id}/status", ['listing_id' => $other->id, 'status' => 'done'])->assertForbidden();
    $this->put("/catalog/work-grids/{$grid->id}/status", ['product_id' => $this->product->id, 'status' => 'done'])->assertSessionHasErrors('listing_id');
});

test('search and status filter work on the listings; a bundle shows its products', function () {
    $user = wgeUser();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'columns' => [$this->caption->id], 'created_by' => $user->id]);
    $single = wgeListing($this->shop, ['product_id' => $this->product->id, 'item_id' => '5551234']);
    $other = Product::create(['sku' => 'WGE-Q-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $bundle = wgeListing($this->shop);
    $bundle->components()->create(['product_id' => $this->product->id, 'quantity' => 2]);
    $bundle->components()->create(['product_id' => $other->id, 'quantity' => 1]);

    $rows = fn (string $query) => collect($this->get("/catalog/work-grids?view={$grid->id}&{$query}")->viewData('page')['props']['rows']['data']);

    expect($rows('search=5551234')->pluck('id')->all())->toBe([$single->id])
        ->and($rows('search='.$other->sku)->pluck('id')->all())->toBe([$bundle->id])
        ->and($rows('search='.$other->sku)->first()['sku'])->toBe($this->product->sku.' × 2, '.$other->sku)
        // bound, a bundle too: done until set otherwise by hand
        ->and($rows('status=done')->pluck('id')->sort()->values()->all())->toBe(collect([$single->id, $bundle->id])->sort()->values()->all())
        ->and($rows('status=not_started')->all())->toBe([]);
});

test('only listings on the shops the user can access', function () {
    $user = wgeUser(['list_work_grids']);
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    $mine = wgeListing($this->shop, ['product_id' => $this->product->id]);
    $theirs = wgeListing(wgeShop('WooCommerce'), ['product_id' => $this->product->id]);
    $role = $user->roles()->first();
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $role->id, 'sales_platform_id' => $this->shop->sales_platform_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $role->id, 'sales_platform_shop_id' => $this->shop->id, 'created_at' => now(), 'updated_at' => now()]);

    $ids = collect($this->get("/catalog/work-grids?view={$grid->id}")->viewData('page')['props']['rows']['data'])->pluck('id')->all();
    expect($ids)->toBe([$mine->id])->not->toContain($theirs->id);
});

test('the platform filter narrows the rows and counts; each platform has its count', function () {
    $user = wgeUser();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    $woo = wgeListing($this->shop, ['product_id' => $this->product->id]);
    $woo2 = wgeListing($this->shop, ['product_id' => $this->product->id]);

    $props = fn (string $query) => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$grid->id}&{$query}"));

    $all = $props('');
    expect($all['filters']['platform'])->toBe('all')
        ->and($all['platformCounts'])->toBe(['lazada' => 0, 'shopee' => 0, 'tiktok' => 0, 'woocommerce' => 2, 'all' => 2]);

    $lazada = $props('platform=lazada');
    expect($lazada['filters']['platform'])->toBe('lazada')
        ->and($lazada['rows']['total'])->toBe(0)
        ->and($lazada['counts']['all'])->toBe(0)
        // the per-platform counts don't narrow themselves
        ->and($lazada['platformCounts']['woocommerce'])->toBe(2);

    expect(collect($props('platform=woocommerce')['rows']['data'])->pluck('id')->sort()->values()->all())->toBe(collect([$woo->id, $woo2->id])->sort()->values()->all())
        // an unknown platform is ignored
        ->and($props('platform=nope')['rows']['total'])->toBe(2);
});

test('the shop filter narrows the rows and counts; its options are the shops with rows on the platform picked', function () {
    $user = wgeUser();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    $other = wgeShop();
    $a = wgeListing($this->shop, ['product_id' => $this->product->id]);
    wgeListing($this->shop, ['product_id' => $this->product->id]);
    $b = wgeListing($other, ['product_id' => $this->product->id]);

    $props = fn (string $query) => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$grid->id}&{$query}"));

    $all = $props('');
    expect($all['filters']['shop'])->toBeNull()
        ->and(collect($all['shopOptions'])->pluck('count', 'id')->all())->toEqual([$this->shop->id => 2, $other->id => 1])
        ->and($all['shopOptions'][0]['platform'])->toBe('woocommerce');

    $one = $props("shop={$other->id}");
    expect($one['filters']['shop'])->toBe($other->id)
        ->and(collect($one['rows']['data'])->pluck('id')->all())->toBe([$b->id])
        ->and($one['counts']['all'])->toBe(1)
        // the platform counts and the shop options don't narrow themselves
        ->and($one['platformCounts']['woocommerce'])->toBe(3)
        ->and($one['shopOptions'])->toHaveCount(2);

    // on another platform: no rows, and the shop picked stays an option (with none)
    $lazada = $props("platform=lazada&shop={$other->id}");
    expect($lazada['rows']['total'])->toBe(0)
        ->and(collect($lazada['shopOptions'])->pluck('count', 'id')->all())->toEqual([$other->id => 0]);

    // searched: only the shops with a match
    expect(collect($props('search='.$a->seller_sku)['shopOptions'])->pluck('id')->all())->toBe([$this->shop->id]);
});

test('a shop the user cannot access is not a shop filter option, even when asked for', function () {
    $user = wgeUser(['list_work_grids']);
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    wgeListing($this->shop, ['product_id' => $this->product->id]);
    $hidden = wgeShop('WooCommerce');
    wgeListing($hidden, ['product_id' => $this->product->id]);
    $role = $user->roles()->first();
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $role->id, 'sales_platform_id' => $this->shop->sales_platform_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $role->id, 'sales_platform_shop_id' => $this->shop->id, 'created_at' => now(), 'updated_at' => now()]);

    $props = $this->get("/catalog/work-grids?view={$grid->id}&shop={$hidden->id}")->viewData('page')['props'];
    expect($props['rows']['total'])->toBe(0)
        ->and(collect($props['shopOptions'])->pluck('id')->all())->toBe([$this->shop->id]);
});

test('each row counts the push fields of its platform that have a value, read from the attributes mapped to them', function () {
    $user = wgeUser();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    $first = Attribute::create(['code' => 'wge_title_'.uniqid(), 'type' => 'text']);
    $second = Attribute::create(['code' => 'wge_title2_'.uniqid(), 'type' => 'text']);
    $price = Attribute::create(['code' => 'wge_price_'.uniqid(), 'type' => 'text']);
    $site = wgeWooSite(['price' => $price->id], $this->shop);
    // name: the first mapped attribute with a value wins
    WooCommerceAttributeMapping::create(['woocommerce_site_id' => $site->id, 'attribute_id' => $first->id, 'target_field' => 'name', 'sort_order' => 0]);
    WooCommerceAttributeMapping::create(['woocommerce_site_id' => $site->id, 'attribute_id' => $second->id, 'target_field' => 'name', 'sort_order' => 1]);
    wgeValue($this->product, $second, 'Second title');
    $listing = wgeListing($this->shop, ['product_id' => $this->product->id]);
    // another site's mappings are not this shop's
    $elsewhere = wgeShop('WooCommerce');
    wgeWooSite(['name' => $first->id], $elsewhere);
    $there = wgeListing($elsewhere, ['product_id' => $this->product->id]);

    $rows = collect($this->get("/catalog/work-grids?view={$grid->id}")->viewData('page')['props']['rows']['data'])->keyBy('id');
    $row = $rows[$listing->id];

    // the push fields are not columns any more (the listing's own values are on its online product page)
    expect($row)->not->toHaveKeys(['fields', 'mandatory', 'compare'])
        ->and([$row['filled'], $row['total']])->toBe([1, 2])
        ->and($row['work_status'])->toBe('done')
        ->and([$rows[$there->id]['filled'], $rows[$there->id]['total']])->toBe([0, 2]);
});

test('a listing needs a value for the attribute mapped to each mandatory attribute of its category', function () {
    $shop = wgeShop('Lazada');
    $category = LazadaCategory::create(['id' => random_int(900_000_000, 999_999_999), 'name' => 'WGE', 'is_leaf' => true]);
    $color = LazadaAttribute::create(['name' => 'wge_color_'.uniqid(), 'label' => 'Color family', 'input_type' => 'singleSelect']);
    $material = LazadaAttribute::create(['name' => 'wge_material_'.uniqid(), 'label' => 'Material', 'input_type' => 'text']);
    $optional = LazadaAttribute::create(['name' => 'wge_opt_'.uniqid(), 'label' => 'Optional', 'input_type' => 'text']);
    LazadaCategoryAttribute::create(['category_id' => $category->id, 'lazada_attribute_name' => $color->name, 'mandatory' => true]);
    LazadaCategoryAttribute::create(['category_id' => $category->id, 'lazada_attribute_name' => $material->name, 'mandatory' => true]);
    LazadaCategoryAttribute::create(['category_id' => $category->id, 'lazada_attribute_name' => $optional->name, 'mandatory' => false]);
    $pimColor = Attribute::create(['code' => 'wge_color_'.uniqid(), 'type' => 'text']);
    LazadaAttributeMapping::create(['attribute_id' => $pimColor->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => $color->name, 'sort_order' => 0]);
    wgeValue($this->product, $pimColor, 'Red');
    $listing = wgeListing($shop, ['product_id' => $this->product->id]);
    MarketplaceListingDetail::create(['sales_platform_shop_id' => $shop->id, 'platform' => 'lazada', 'item_id' => $listing->item_id, 'category_id' => (string) $category->id]);

    $out = app(EcommerceReadiness::class)->forListings([(object) $listing->only('id', 'product_id', 'platform', 'sales_platform_shop_id', 'item_id')], [])[$listing->id];

    // Material has no mapped attribute: missing, by its Lazada label
    expect($out['attributes'])->toBe(['filled' => 1, 'total' => 2, 'missing' => ['Material']])
        // Lazada's description is one of its attributes, not a push field
        ->and($out['fields']['description']['state'])->toBe('unused')
        ->and($out['fields']['weight']['state'])->toBe('missing')
        ->and($out['status'])->toBe('in_progress');
});

test('ส่งอัปเดต queues a content-only push of the listings that are ready, and says why not for the others', function () {
    Queue::fake();
    $user = wgeUser();
    $role = $user->roles()->first();
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'marketplace_woocommerce', 'action' => 'push_products_woocommerce', 'granted' => true]);
    $user->forceFill(['permissions_version' => (int) $user->permissions_version + 1])->save();
    $this->actingAs($user->fresh())->withSession(['permissions_version' => $user->fresh()->permissions_version]);

    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    $name = Attribute::create(['code' => 'wge_name_'.uniqid(), 'type' => 'text']);
    $price = Attribute::create(['code' => 'wge_price_'.uniqid(), 'type' => 'text']);
    $site = wgeWooSite(['name' => $name->id, 'price' => $price->id], $this->shop);
    // the primary site: its mappings are the products' own columns
    WooCommerceSite::whereKeyNot($site->id)->update(['is_primary' => false]);
    $site->forceFill(['is_primary' => true])->save();
    WooCommerceSiteContext::using($site->id, function () {
        WooCommerceCategory::create(['id' => 555, 'name' => 'Test Category']);
        WooCommerceBrand::create(['id' => 999, 'name' => 'Test Brand']);
    });

    $this->product->forceFill(['woocommerce_category_id' => 555, 'woocommerce_brand_id' => 999])->save();
    DB::table('product_platform_shops')->insert(['product_id' => $this->product->id, 'sales_platform_shop_id' => $this->shop->id, 'created_at' => now(), 'updated_at' => now()]);
    wgeValue($this->product, $name, 'Kettle');
    wgeValue($this->product, $price, '199');
    $ready = wgeListing($this->shop, ['product_id' => $this->product->id, 'item_id' => '7001']);

    // no price, not published on the shop, no category or brand
    $other = Product::create(['sku' => 'WGE-R-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    wgeValue($other, $name, 'Pot');
    $blocked = wgeListing($this->shop, ['product_id' => $other->id]);

    $rows = collect($this->get("/catalog/work-grids?view={$grid->id}")->viewData('page')['props']['rows']['data'])->keyBy('id');
    expect($rows[$ready->id]['push'])->toBe(['reasons' => [], 'last' => null])
        ->and($rows[$blocked->id]['push']['reasons'])->toContain('ยังขาดฟิลด์ที่แพลตฟอร์มต้องใช้ 1 ช่อง', 'ยังไม่ได้ผูกหมวดหมู่ของแพลตฟอร์ม');

    $response = $this->postJson("/catalog/work-grids/{$grid->id}/push", ['listing_ids' => [$ready->id, $blocked->id]])->assertOk();
    expect($response->json('queued'))->toBe(1)
        ->and($response->json("results.{$blocked->id}.job_id"))->toBeNull()
        ->and($response->json("results.{$blocked->id}.reasons"))->not->toBeEmpty();

    $job = ProductMarketplaceSyncJob::findOrFail($response->json("results.{$ready->id}.job_id"));
    expect($job->only('product_id', 'sales_platform_shop_id', 'platform', 'action', 'status', 'user_id'))
        ->toBe(['product_id' => $this->product->id, 'sales_platform_shop_id' => $this->shop->id, 'platform' => 'woocommerce', 'action' => 'push', 'status' => 'queued', 'user_id' => $user->id])
        ->and($job->options)->toBe(['content_only' => true, 'refresh_item_id' => '7001', 'listing_id' => $ready->id]);
    Queue::assertPushed(SyncProductToMarketplaceJob::class, 1);

    // waiting for it: no second push; the page polls it
    $row = collect($this->get("/catalog/work-grids?view={$grid->id}")->viewData('page')['props']['rows']['data'])->firstWhere('id', $ready->id);
    expect($row['push']['last']['status'])->toBe('queued')->and($row['push']['reasons'])->toContain('กำลังส่งอยู่ — รอให้เสร็จก่อน');
    expect($this->getJson("/catalog/work-grids/{$grid->id}/push-jobs?ids[]={$job->id}")->json("jobs.{$job->id}.status"))->toBe('queued');

    // at most 50 at a time; only the grid's rows
    $this->postJson("/catalog/work-grids/{$grid->id}/push", ['listing_ids' => range(1, 51)])->assertUnprocessable();
    $this->postJson("/catalog/work-grids/{$grid->id}/push", ['listing_ids' => [wgeListing($this->shop)->id]])->assertForbidden();
});

test('ส่งอัปเดต needs the platform push permission, and is not for TikTok, bundles or packs', function () {
    $user = wgeUser();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $user->id]);
    $woo = wgeListing($this->shop, ['product_id' => $this->product->id]);
    $pack = wgeListing($this->shop, ['product_id' => $this->product->id, 'pack_quantity' => 2]);
    $tiktok = (object) ['id' => 999999, 'product_id' => $this->product->id, 'platform' => 'tiktok', 'sales_platform_shop_id' => $this->shop->id, 'pack_quantity' => null];

    $reasons = app(EcommercePush::class)->reasons($user, [$woo, $pack, $tiktok], []);

    expect($reasons[$woo->id])->toContain('ไม่มีสิทธิ์ส่งสินค้าขึ้นแพลตฟอร์มนี้')
        ->and($reasons[$pack->id])->toContain('ขายเป็นแพ็ก — ราคาและน้ำหนักเป็นของทั้งแพ็ก ส่งจากตารางนี้ไม่ได้')
        ->and($reasons[999999])->toContain('TikTok ยังส่งแบบไม่แตะสต็อกไม่ได้');
    $this->postJson("/catalog/work-grids/{$grid->id}/push", ['listing_ids' => [$woo->id]])->assertOk()->assertJsonPath('queued', 0);
});

test('ส่งอัปเดต and สร้างสินค้า need the grid at Edit or up: View-only sees the grid, not the buttons', function () {
    $owner = User::factory()->create();
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $owner->id]);
    $listing = wgeListing($this->shop, ['product_id' => $this->product->id]);
    $user = wgeUser(['list_work_grids']);
    $role = $user->roles()->first();
    DB::table('work_grid_system_role_settings')->insert(['role_id' => $role->id, 'view_mode' => 'all', 'created_at' => now(), 'updated_at' => now()]);
    foreach (['marketplace_woocommerce' => 'push_products_woocommerce', 'marketplace_shopee' => 'push_products_shopee'] as $resource => $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }

    $props = $this->get("/catalog/work-grids?view={$grid->id}")->viewData('page')['props'];
    expect($props['current']['id'])->toBe($grid->id)
        ->and($props['can']['push'])->toBeFalse()
        ->and($props['can']['createListing'])->toBeFalse();
    $this->postJson("/catalog/work-grids/{$grid->id}/push", ['listing_ids' => [$listing->id]])->assertForbidden();
});
