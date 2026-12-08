<?php

use App\Http\Controllers\Catalog\MarketplaceProductMappingController;
use App\Models\Category;
use App\Models\LazadaCategory;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * "สินค้า (Product Mapping)" of every platform in one table — a row per product and platform,
 * with the matched shops; platform / shop / mapping / matching filters.
 */
function mpmShop(string $name, string $code): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['code' => $code], ['name' => $name]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => "{$name} shop ".uniqid()]);
}

function mpmProps(User $user, array $query = []): array
{
    $request = Request::create('/catalog/marketplace/product-mapping', 'GET', $query);
    $request->setUserResolver(fn () => $user);
    $response = app(MarketplaceProductMappingController::class)->index($request);

    return (fn () => $this->props)->call($response);
}

test('every product is listed once per platform, with the shops it is matched on there', function () {
    $user = User::factory()->create();
    $lazadaShop = mpmShop('Lazada', 'lazada');
    mpmShop('Shopee', 'shopee');
    $product = Product::create(['sku' => 'MPM-1']);
    MarketplaceListing::create(['sales_platform_shop_id' => $lazadaShop->id, 'platform' => 'lazada', 'item_id' => '1', 'variant_id' => '', 'is_active' => true, 'product_id' => $product->id]);

    $rows = collect(mpmProps($user, ['search' => 'MPM-'])['rows']->items());

    expect($rows->pluck('platform')->all())->toBe(['lazada', 'shopee', 'tiktok', 'woocommerce'])
        ->and($rows->pluck('id')->unique()->all())->toBe([$product->id])
        ->and($rows[0]['matching']['shops'])->toBe([$lazadaShop->name])
        ->and($rows[1]['matching']['matched'])->toBeFalse();
});

test('platform, shop, mapping and matching filters narrow the rows', function () {
    $user = User::factory()->create();
    $lazadaShop = mpmShop('Lazada', 'lazada');
    mpmShop('Shopee', 'shopee');
    LazadaCategory::create(['id' => 123, 'parent_id' => null, 'name' => 'Lazada leaf', 'is_leaf' => true]);
    $mappedCategory = Category::create(['code' => 'MPM-CAT', 'name' => 'Mapped', 'lazada_category_id' => 123]);
    $matched = Product::create(['sku' => 'MPM-A']);
    $mapped = Product::create(['sku' => 'MPM-B']);
    $mapped->categories()->attach($mappedCategory->id);
    Product::create(['sku' => 'MPM-C']);
    MarketplaceListing::create(['sales_platform_shop_id' => $lazadaShop->id, 'platform' => 'lazada', 'item_id' => '1', 'variant_id' => '', 'is_active' => true, 'product_id' => $matched->id]);

    $skus = fn (array $query) => collect(mpmProps($user, ['search' => 'MPM-'] + $query)['rows']->items())
        ->map(fn ($row) => $row['platform'].':'.$row['sku'])->sort()->values()->all();

    expect($skus(['platform' => 'lazada']))->toBe(['lazada:MPM-A', 'lazada:MPM-B', 'lazada:MPM-C'])
        // a shop = the products matched on it, on its own platform
        ->and($skus(['shop_id' => $lazadaShop->id]))->toBe(['lazada:MPM-A'])
        ->and($skus(['platform' => 'lazada', 'mapping' => 'mapped']))->toBe(['lazada:MPM-B'])
        ->and($skus(['platform' => 'lazada', 'mapping' => 'unmapped']))->toBe(['lazada:MPM-A', 'lazada:MPM-C'])
        ->and($skus(['platform' => 'lazada', 'matching' => 'matched']))->toBe(['lazada:MPM-A'])
        ->and($skus(['platform' => 'shopee', 'matching' => 'matched']))->toBe([]);

    $props = mpmProps($user, ['search' => 'MPM-', 'platform' => 'lazada', 'mapping' => 'mapped']);
    expect($props['rows']->items()[0]['platform_category'])->toBe(['id' => 123, 'path' => 'Lazada leaf'])
        ->and($props['rows']->items()[0]['category_mapped'])->toBeTrue();

    // a shop of another platform than the one asked for is dropped
    $props = mpmProps($user, ['search' => 'MPM-', 'platform' => 'shopee', 'shop_id' => $lazadaShop->id]);
    expect($props['filters']['shop_id'])->toBeNull()
        ->and($props['rows']->total())->toBe(3);
});
