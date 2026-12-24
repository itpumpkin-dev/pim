<?php

use App\Http\Controllers\Catalog\MarketplacePushHistoryController;
use App\Models\Product;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * "ประวัติการแชร์สินค้า": every push / deactivate / delete of a product to a marketplace shop
 * (ProductMarketplaceSyncJob rows), newest first. Controller called directly, as in
 * MarketplaceListingSyncControllerTest.
 */
function mphShop(string $platformName = 'Shopee'): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'MPH '.uniqid()]);
}

function mphJob(Product $product, SalesPlatformShop $shop, array $attrs = []): ProductMarketplaceSyncJob
{
    $job = ProductMarketplaceSyncJob::create(array_merge([
        'product_id' => $product->id,
        'sales_platform_shop_id' => $shop->id,
        'platform' => 'shopee',
        'action' => 'push',
        'status' => 'completed',
        'message' => 'ok',
    ], array_diff_key($attrs, ['created_at' => true])));
    if (isset($attrs['created_at'])) {
        $job->forceFill(['created_at' => $attrs['created_at']])->save();
    }

    return $job;
}

function mphProps(User $user, array $query = []): array
{
    $request = Request::create('/catalog/marketplace/push-history', 'GET', $query);
    $request->setUserResolver(fn () => $user);
    $response = app(MarketplacePushHistoryController::class)->index($request);

    return (fn () => $this->props)->call($response);
}

function mphIds(User $user, array $query = []): array
{
    return collect(mphProps($user, $query)['jobs']->items())->pluck('id')->all();
}

test('lists every push newest first with product, shop, platform and who sent it', function () {
    $user = User::factory()->create(['first_name' => 'Somchai', 'last_name' => 'Jaidee']);
    $shopee = mphShop('Shopee');
    $lazada = mphShop('Lazada');
    $product = Product::create(['sku' => 'MPH-A-'.uniqid(), 'type' => 'simple', 'enabled' => true]);

    $old = mphJob($product, $shopee, ['created_at' => now()->subDay(), 'user_id' => $user->id]);
    $newest = mphJob($product, $lazada, ['platform' => 'lazada', 'status' => 'failed', 'message' => 'boom', 'created_at' => now()->subMinute()]);

    $props = mphProps($user);
    $rows = collect($props['jobs']->items());

    expect($rows->pluck('id')->all())->toBe([$newest->id, $old->id])
        ->and($rows[0]['platform'])->toBe('lazada')
        ->and($rows[0]['shop_name'])->toBe($lazada->name)
        ->and($rows[0]['user'])->toBeNull() // auto-sync
        ->and($rows[1]['sku'])->toBe($product->sku)
        ->and($rows[1]['user'])->toBe('Somchai Jaidee')
        ->and($rows[1]['open_product_id'])->toBe($product->id);
});

test('filters by search / platform / shop / action / status / trigger', function () {
    $user = User::factory()->create();
    $shopee = mphShop('Shopee');
    $lazada = mphShop('Lazada');
    $a = Product::create(['sku' => 'MPH-FIND-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $b = Product::create(['sku' => 'MPH-OTHER-'.uniqid(), 'type' => 'simple', 'enabled' => true]);

    $push = mphJob($a, $shopee, ['user_id' => $user->id, 'created_at' => now()->subHours(3)]);
    $deactivate = mphJob($b, $shopee, ['action' => 'deactivate', 'created_at' => now()->subHours(2)]);
    $failed = mphJob($b, $lazada, ['platform' => 'lazada', 'status' => 'failed', 'user_id' => $user->id, 'created_at' => now()->subHour()]);

    expect(mphIds($user, ['search' => 'mph-find']))->toBe([$push->id])
        ->and(mphIds($user, ['platform' => 'shopee']))->toBe([$deactivate->id, $push->id])
        ->and(mphIds($user, ['shop_id' => $lazada->id]))->toBe([$failed->id])
        ->and(mphIds($user, ['action' => 'deactivate']))->toBe([$deactivate->id])
        ->and(mphIds($user, ['status' => 'failed']))->toBe([$failed->id])
        ->and(mphIds($user, ['trigger' => 'manual']))->toBe([$failed->id, $push->id])
        ->and(mphIds($user, ['trigger' => 'auto']))->toBe([$deactivate->id]);

    // unknown values are ignored; a shop of another platform than the one asked for is dropped
    $props = mphProps($user, ['platform' => 'shopee', 'shop_id' => $lazada->id, 'status' => 'nope']);
    expect($props['filters']['shop_id'])->toBeNull()
        ->and($props['filters']['status'])->toBe('')
        ->and(collect($props['jobs']->items())->pluck('id')->all())->toBe([$deactivate->id, $push->id]);
});

test('the product header filter takes (not empty) / (empty) as the product link, not as a search', function () {
    $user = User::factory()->create();
    $job = mphJob(Product::create(['sku' => 'MPH-F-'.uniqid(), 'type' => 'simple', 'enabled' => true]), mphShop());

    expect(mphIds($user, ['f' => ['product' => '__filled__']]))->toContain($job->id)
        ->and(mphIds($user, ['f' => ['product' => '__empty__']]))->toBe([]);
});
