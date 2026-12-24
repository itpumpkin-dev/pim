<?php

use App\Http\Controllers\Catalog\MarketplaceListingSearchController;
use App\Models\Attribute;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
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
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/**
 * "ค้นหารายการสินค้ามาร์เกตเพลส": one product number → its listings on every shop the user can
 * access, from marketplace_listings (+ the cached detail's category / brand). Controller called
 * directly, as in MarketplacePushHistoryControllerTest.
 */
function mlsrShop(string $platformName = 'Shopee'): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'MLS '.uniqid()]);
}

function mlsrListing(SalesPlatformShop $shop, array $attrs = []): MarketplaceListing
{
    return MarketplaceListing::create(array_merge([
        'sales_platform_shop_id' => $shop->id,
        'platform' => strtolower((string) $shop->platform?->name),
        'item_id' => (string) random_int(1_000_000, 9_999_999),
        'variant_id' => '',
        'seller_sku' => 'SELLER-'.uniqid(),
        'name' => 'Listing '.uniqid(),
        'status' => 'NORMAL',
        'is_active' => true,
        'price' => '199.00',
        'quantity' => 12,
    ], $attrs));
}

function mlsrProps(User $user, ?string $q): array
{
    $request = Request::create('/catalog/marketplace/listing-search', 'GET', $q === null ? [] : ['q' => $q]);
    $request->setUserResolver(fn () => $user);
    $response = app(MarketplaceListingSearchController::class)->index($request);

    return (fn () => $this->props)->call($response);
}

/** the list (รายการผูกข้อมูลสินค้า) for some query params */
function mlsrList(User $user, array $query = []): array
{
    $request = Request::create('/catalog/marketplace/listing-search', 'GET', $query);
    $request->setUserResolver(fn () => $user);
    $response = app(MarketplaceListingSearchController::class)->index($request);
    $props = (fn () => $this->props)->call($response);

    return ['rows' => collect($props['list']->items()), 'total' => $props['list']->total(), 'filters' => $props['filters']];
}

function mlsrIds(User $user, string $q): array
{
    return collect(mlsrProps($user, $q)['results']['rows'])->pluck('id')->sort()->values()->all();
}

beforeEach(function () {
    $this->user = User::factory()->create();
});

test('without a search there are no results yet', function () {
    mlsrShop();

    $props = mlsrProps($this->user, null);

    expect($props['q'])->toBe('')
        ->and($props['hasShops'])->toBeTrue()
        ->and($props['results'])->toBeNull();
    expect(mlsrProps($this->user, '   ')['results'])->toBeNull();
});

test('finds a product number by seller SKU, item id, model id or the matched PIM SKU, on every platform, exactly and ignoring case', function () {
    $shopee = mlsrShop('Shopee');
    $lazada = mlsrShop('Lazada');
    $product = Product::create(['sku' => 'MLS-PIM-'.uniqid(), 'type' => 'simple', 'enabled' => true]);

    $bySellerSku = mlsrListing($shopee, ['seller_sku' => 'ABC-123']);
    $byItem = mlsrListing($lazada, ['item_id' => '5550001']);
    $byVariant = mlsrListing($shopee, ['item_id' => '5550002', 'variant_id' => '7770001']);
    $byPim = mlsrListing($lazada, ['product_id' => $product->id]);
    mlsrListing($shopee, ['seller_sku' => 'ABC-1234']); // only a prefix match: not this product

    expect(mlsrIds($this->user, 'abc-123'))->toBe([$bySellerSku->id])
        ->and(mlsrIds($this->user, ' 5550001 '))->toBe([$byItem->id])
        ->and(mlsrIds($this->user, '7770001'))->toBe([$byVariant->id])
        ->and(mlsrIds($this->user, strtolower($product->sku)))->toBe([$byPim->id])
        ->and(mlsrIds($this->user, 'nothing-like-this'))->toBe([]);
});

test('a PIM SKU also finds listings of its variants and of bundles that contain it', function () {
    $shop = mlsrShop();
    $parent = Product::create(['sku' => 'MLS-PARENT-'.uniqid(), 'type' => 'configurable', 'enabled' => true]);
    $variant = Product::create(['sku' => 'MLS-VAR-'.uniqid(), 'type' => 'simple', 'enabled' => true, 'parent_id' => $parent->id]);

    $ofVariant = mlsrListing($shop, ['product_id' => $variant->id]);
    $bundle = mlsrListing($shop);
    MarketplaceListingComponent::create(['marketplace_listing_id' => $bundle->id, 'product_id' => $variant->id, 'quantity' => 2]);

    expect(mlsrIds($this->user, $parent->sku))->toBe([$ofVariant->id, $bundle->id])
        ->and(mlsrIds($this->user, $variant->sku))->toBe([$ofVariant->id, $bundle->id]);
});

test('a row carries the table columns, with category and brand from the cached detail when it was fetched', function () {
    $shop = mlsrShop('Shopee');
    $fetched = mlsrListing($shop, ['seller_sku' => 'MLS-ROW', 'item_id' => '8880001', 'variant_id' => '9990001', 'image_url' => 'https://img/x.jpg', 'is_active' => false, 'status' => 'UNLIST', 'quantity' => 0]);
    $notFetched = mlsrListing($shop, ['seller_sku' => 'MLS-ROW', 'item_id' => '8880002']);
    MarketplaceListingDetail::create([
        'sales_platform_shop_id' => $shop->id,
        'platform' => 'shopee',
        'item_id' => '8880001',
        'category_id' => '101',
        'category_name' => 'Drills',
        'brand_name' => 'Bosch',
    ]);

    $rows = collect(mlsrProps($this->user, 'MLS-ROW')['results']['rows'])->keyBy('id');

    expect($rows[$fetched->id])->toMatchArray([
        'image_url' => 'https://img/x.jpg',
        'item_id' => '8880001',
        'variant_id' => '9990001',
        'platform' => 'shopee',
        'platform_label' => 'Shopee',
        'shop' => $shop->name,
        'status' => 'UNLIST',
        'is_active' => false,
        'quantity' => 0,
        'detail' => ['category' => 'Drills', 'category_id' => '101', 'brand' => 'Bosch'],
    ])
        ->and($rows[$notFetched->id]['detail'])->toBeNull();
});

test('only shops the user can access are searched', function () {
    $allowed = mlsrShop('Shopee');
    $hidden = mlsrShop('Shopee');
    $role = Role::create(['label' => 'MLS restricted '.uniqid()]);
    $this->user->roles()->attach($role->id);
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $role->id, 'sales_platform_id' => $allowed->sales_platform_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $role->id, 'sales_platform_shop_id' => $allowed->id, 'created_at' => now(), 'updated_at' => now()]);

    $seen = mlsrListing($allowed, ['seller_sku' => 'MLS-SHARED']);
    mlsrListing($hidden, ['seller_sku' => 'MLS-SHARED']);

    expect(mlsrIds($this->user->fresh(), 'MLS-SHARED'))->toBe([$seen->id]);
});

test('the route needs the marketplace list permission', function () {
    $route = Route::getRoutes()->getByName('catalog.marketplace.listingSearch');

    expect($route->uri())->toBe('catalog/marketplace/listing-search')
        ->and($route->gatherMiddleware())->toContain('permission:marketplace,list_marketplace');
});

test('each row says whether what "จัดการ" binds is all in place — product, category, brand — and what is missing', function () {
    LazadaCategory::updateOrCreate(['id' => 12131], ['name' => 'Grinders', 'is_leaf' => true]);
    LazadaBrand::updateOrCreate(['id' => 930], ['name' => 'Bosch']);
    LazadaAttribute::updateOrCreate(['name' => 'mls_power'], ['label' => 'Power', 'input_type' => 'singleSelect', 'attribute_type' => 'normal']);
    LazadaAttribute::updateOrCreate(['name' => 'price'], ['label' => 'Price', 'input_type' => 'numeric', 'attribute_type' => 'sku']);
    DB::table('lazada_category_attributes')->where('category_id', 12131)->delete();
    DB::table('lazada_category_attributes')->insert([
        // price is sent from the fixed price field: never "missing"
        ['category_id' => 12131, 'lazada_attribute_name' => 'price', 'mandatory' => true, 'created_at' => now(), 'updated_at' => now()],
        ['category_id' => 12131, 'lazada_attribute_name' => 'mls_power', 'mandatory' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $lazada = mlsrShop('Lazada');
    $product = Product::create(['sku' => 'MLS-B-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $detail = fn (MarketplaceListing $l, array $attrs = []) => MarketplaceListingDetail::create(array_merge([
        'sales_platform_shop_id' => $lazada->id, 'platform' => 'lazada', 'item_id' => $l->item_id,
        'category_id' => '12131', 'brand_name' => 'bosch', 'fetched_at' => now(),
    ], $attrs));

    $bare = mlsrListing($lazada, ['seller_sku' => 'MLS-BIND']);
    $detail($bare);
    $notFetched = mlsrListing($lazada, ['seller_sku' => 'MLS-BIND', 'product_id' => $product->id]);
    $noBrand = mlsrListing($lazada, ['seller_sku' => 'MLS-BIND', 'product_id' => $product->id]);
    $detail($noBrand, ['brand_name' => 'No Brand']);
    $woo = mlsrListing(mlsrShop('WooCommerce'), ['seller_sku' => 'MLS-BIND', 'product_id' => $product->id]);

    $status = fn () => collect(mlsrProps($this->user, 'mls-bind')['results']['rows'])->pluck('binding', 'id');

    expect($status()[$bare->id])->toBe(['state' => 'incomplete', 'missing' => ['สินค้า PIM', 'หมวดหมู่', 'แบรนด์']])
        ->and($status()[$notFetched->id]['state'])->toBe('unknown')
        ->and($status()[$noBrand->id]['missing'])->toBe(['หมวดหมู่'])
        // WooCommerce binds the rest per site: only the product link counts
        ->and($status()[$woo->id])->toBe(['state' => 'complete', 'missing' => []]);

    // bind everything
    Category::create(['code' => 'MLS-C-'.uniqid(), 'name' => 'เครื่องเจียร', 'slug' => 'mls-'.uniqid(), 'is_active' => true, 'lazada_category_id' => 12131]);
    Brand::create(['code' => 'MLS-BR-'.uniqid(), 'name' => 'Bosch', 'lazada_brand_id' => 930]);
    $power = Attribute::create(['code' => 'mls_power_'.uniqid(), 'name' => 'กำลังไฟ', 'type' => 'select']);
    LazadaAttributeMapping::create(['attribute_id' => $power->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => 'mls_power', 'sort_order' => 0]);
    $bare->update(['product_id' => $product->id]);

    expect($status()[$bare->id])->toBe(['state' => 'complete', 'missing' => []])
        ->and($status()[$noBrand->id])->toBe(['state' => 'complete', 'missing' => []]);

    // attributes don't count: a category whose attributes were never synced is complete too
    $other = mlsrListing($lazada, ['seller_sku' => 'MLS-BIND', 'product_id' => $product->id]);
    LazadaCategory::updateOrCreate(['id' => 12132], ['name' => 'Saws', 'is_leaf' => true]);
    DB::table('lazada_category_attributes')->where('category_id', 12132)->delete();
    Category::create(['code' => 'MLS-C2-'.uniqid(), 'name' => 'เลื่อย', 'slug' => 'mls-'.uniqid(), 'is_active' => true, 'lazada_category_id' => 12132]);
    $detail($other, ['category_id' => '12132']);
    expect($status()[$other->id])->toBe(['state' => 'complete', 'missing' => []]);
});

test('without a search the list shows every listing of the user\'s shops with its PIM SKU, category and brand; a search hides it', function () {
    $shopee = mlsrShop('Shopee');
    $lazada = mlsrShop('Lazada');
    $product = Product::create(['sku' => 'MLSL-PIM-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $linked = mlsrListing($shopee, ['product_id' => $product->id, 'name' => 'Drill one']);
    $bundle = mlsrListing($lazada, ['name' => 'Bundle two']);
    MarketplaceListingComponent::create(['marketplace_listing_id' => $bundle->id, 'product_id' => $product->id, 'quantity' => 2]);
    $loose = mlsrListing($shopee, ['name' => 'Loose three']);
    MarketplaceListingDetail::create(['sales_platform_shop_id' => $shopee->id, 'platform' => 'shopee', 'item_id' => $linked->item_id, 'category_name' => 'Power Drills', 'brand_name' => 'PUMPKIN']);

    $list = mlsrList($this->user, ['per_page' => 100]);
    $row = $list['rows']->firstWhere('id', $linked->id);

    expect($list['rows']->pluck('id')->all())->toContain($linked->id, $bundle->id, $loose->id)
        ->and($row['sku'])->toBe($product->sku)
        ->and($row['detail'])->toMatchArray(['category' => 'Power Drills', 'brand' => 'PUMPKIN'])
        ->and($list['rows']->firstWhere('id', $bundle->id)['sku'])->toBe($product->sku)
        ->and($list['rows']->firstWhere('id', $loose->id)['sku'])->toBeNull()
        ->and($list['filters']['per_page'])->toBe(100)
        ->and(mlsrProps($this->user, 'anything')['list'])->toBeNull();
});

test('the list takes its column header filters and sorts on the server', function () {
    $shopee = mlsrShop('Shopee');
    $lazada = mlsrShop('Lazada');
    $product = Product::create(['sku' => 'MLSF-PIM-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $a = mlsrListing($shopee, ['product_id' => $product->id, 'item_id' => '8800001', 'name' => 'Alpha']);
    $b = mlsrListing($lazada, ['item_id' => '8800002', 'name' => 'Beta']);
    MarketplaceListingDetail::create(['sales_platform_shop_id' => $lazada->id, 'platform' => 'lazada', 'item_id' => '8800002', 'category_name' => 'Hammers', 'brand_name' => 'Arca']);
    $ids = fn (array $f, array $more = []) => mlsrList($this->user, ['f' => $f, 'per_page' => 100] + $more)['rows']->pluck('id')->all();

    expect($ids(['sku' => 'mlsf-pim']))->toBe([$a->id])
        ->and($ids(['item_id' => '880000', 'platform' => 'lazada']))->toBe([$b->id])
        ->and($ids(['item_id' => '880000', 'shop' => (string) $shopee->id]))->toBe([$a->id])
        ->and($ids(['category' => 'hammer']))->toBe([$b->id])
        ->and($ids(['brand' => 'arca', 'sku' => '__empty__']))->toBe([$b->id])
        ->and($ids(['item_id' => '880000'], ['sort' => 'name', 'dir' => 'desc']))->toBe([$b->id, $a->id])
        ->and($ids(['item_id' => '880000'], ['sort' => 'platform']))->toBe([$b->id, $a->id]);
});
