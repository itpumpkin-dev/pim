<?php

use App\Http\Controllers\Catalog\MarketplaceListingSyncController;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingSyncRun;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * "ซิงค์สินค้ามาร์เก็ตเพลส" (every shop's sync state) and "ประวัติการซิงค์สินค้ามาร์เก็ตเพลส"
 * (the latest runs of every shop). Controller called directly, as in ProductMatchingControllerTest.
 */
function mlscShop(string $platformName = 'Shopee'): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'MLS '.uniqid()]);
}

function mlscRun(SalesPlatformShop $shop, array $attrs = []): MarketplaceListingSyncRun
{
    return MarketplaceListingSyncRun::create(array_merge([
        'sales_platform_shop_id' => $shop->id,
        'trigger' => 'manual',
        'status' => 'success',
        'started_at' => now()->subHour(),
        'finished_at' => now()->subHour()->addMinute(),
        'duration_ms' => 60000,
        'stats' => ['fetched' => 3, 'matched' => 2, 'unmatched' => 1],
    ], $attrs));
}

function mlscProps(User $user, string $method, array $query = []): array
{
    $request = Request::create('/catalog/marketplace/listing-sync', 'GET', $query);
    $request->setUserResolver(fn () => $user);
    $response = app(MarketplaceListingSyncController::class)->{$method}($request);

    return (fn () => $this->props)->call($response);
}

test('the sync page lists every shop with its counts, last run and whether it is syncing now', function () {
    $user = User::factory()->create();
    $shopee = mlscShop('Shopee');
    $lazada = mlscShop('Lazada');
    MarketplaceListing::create(['sales_platform_shop_id' => $shopee->id, 'platform' => 'shopee', 'item_id' => '1', 'variant_id' => '', 'is_active' => true]);
    mlscRun($shopee, ['status' => 'failed', 'error' => 'token expired']);
    mlscRun($lazada, ['status' => 'running', 'started_at' => now()->subMinutes(2), 'finished_at' => null, 'duration_ms' => null, 'stats' => null]);

    $shops = collect(mlscProps($user, 'index')['shops'])->keyBy('id');

    // Lazada first (PLATFORM_ORDER), then Shopee
    expect($shops->keys()->search($lazada->id))->toBeLessThan($shops->keys()->search($shopee->id))
        ->and($shops[$shopee->id]['listing_count'])->toBe(1)
        ->and($shops[$shopee->id]['last_run']['status'])->toBe('failed')
        ->and($shops[$shopee->id]['running'])->toBeFalse()
        ->and($shops[$lazada->id]['running'])->toBeTrue()
        ->and($shops[$lazada->id]['platform_label'])->toBe('Lazada');
});

test('the history page lists the runs of every shop newest first, by platform / shop / status / trigger', function () {
    $user = User::factory()->create();
    $shopee = mlscShop('Shopee');
    $lazada = mlscShop('Lazada');
    $old = mlscRun($shopee, ['started_at' => now()->subDays(2)]);
    $failed = mlscRun($shopee, ['status' => 'failed', 'error' => 'boom', 'trigger' => 'schedule', 'started_at' => now()->subDay()]);
    $newest = mlscRun($lazada, ['started_at' => now()->subMinutes(5)]);

    $props = mlscProps($user, 'history');
    $rows = collect($props['runs']->items());
    expect($rows->pluck('id')->all())->toBe([$newest->id, $failed->id, $old->id])
        ->and($rows->first()['shop_name'])->toBe($lazada->name)
        ->and($rows->first()['platform'])->toBe('lazada');

    expect(collect(mlscProps($user, 'history', ['platform' => 'shopee'])['runs']->items())->pluck('id')->all())->toBe([$failed->id, $old->id])
        ->and(collect(mlscProps($user, 'history', ['shop_id' => $lazada->id])['runs']->items())->pluck('id')->all())->toBe([$newest->id])
        ->and(collect(mlscProps($user, 'history', ['status' => 'failed'])['runs']->items())->pluck('id')->all())->toBe([$failed->id])
        ->and(collect(mlscProps($user, 'history', ['trigger' => 'schedule'])['runs']->items())->pluck('id')->all())->toBe([$failed->id]);

    // a shop of another platform than the one asked for is dropped
    $props = mlscProps($user, 'history', ['platform' => 'shopee', 'shop_id' => $lazada->id]);
    expect($props['filters']['shop_id'])->toBeNull()
        ->and(collect($props['runs']->items())->pluck('id')->all())->toBe([$failed->id, $old->id]);
});
