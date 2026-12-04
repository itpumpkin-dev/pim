<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * ระบบ > ตั้งค่ามาร์เก็ตเพลส — one card page over the Channels and the
 * Shopee / Lazada / TikTok Access Token + WooCommerce Connection pages; the
 * cards follow the viewer's permissions.
 */
function msUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

it('is forbidden without either permission', function () {
    msUser([]);

    $this->get('/catalog/marketplace-settings')->assertForbidden();
});

it('shows only the channel card to a channels-only user', function () {
    msUser([['channels', 'list_channels']]);

    $this->get('/catalog/marketplace-settings')->assertOk()->assertInertia(fn ($page) => $page
        ->component('catalog/marketplace-settings/index')
        ->has('channels.channels')
        ->where('tokens', null)
        ->where('woocommerce', null));
});

it('summarises tokens per platform for a connections user', function () {
    msUser([['marketplace_connections', 'list_marketplace_connections']]);
    $app = MarketplaceApp::firstOrCreate(['platform' => 'lazada', 'environment' => 'live'], ['partner_id' => '1', 'partner_key' => 'k']);
    $base = ['marketplace_app_id' => $app->id, 'platform' => 'lazada', 'access_token' => 'a', 'refresh_token' => 'r', 'region' => 'TH'];
    $ok = MarketplaceToken::create($base + ['shop_id' => '1', 'shop_name' => 'A', 'status' => MarketplaceToken::STATUS_ACTIVE, 'access_token_expires_at' => now()->addDay()]);
    MarketplaceToken::create($base + ['shop_id' => '2', 'shop_name' => 'B', 'status' => MarketplaceToken::STATUS_REFRESH_FAILED]);
    MarketplaceToken::create($base + ['shop_id' => '3', 'shop_name' => 'C', 'status' => MarketplaceToken::STATUS_ACTIVE, 'access_token_expires_at' => now()->subMinute()]);
    $platform = SalesPlatform::firstOrCreate(['code' => 'lazada'], ['name' => 'Lazada']);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'a', 'name' => 'A', 'marketplace_token_id' => $ok->id]);

    $this->get('/catalog/marketplace-settings')->assertOk()->assertInertia(fn ($page) => $page
        ->where('channels', null)
        ->where('tokens.lazada.connected', 3)
        ->where('tokens.lazada.problems', 2)
        ->where('tokens.lazada.linked', 1)
        ->where('tokens.shopee.connected', 0)
        ->has('woocommerce'));
});

it('shows token health and which shops still call through n8n', function () {
    msUser([['marketplace_connections', 'list_marketplace_connections']]);
    $app = MarketplaceApp::firstOrCreate(['platform' => 'lazada', 'environment' => 'live'], ['partner_id' => '1', 'partner_key' => 'k']);
    $base = ['marketplace_app_id' => $app->id, 'platform' => 'lazada', 'access_token' => 'a', 'refresh_token' => 'r', 'region' => 'TH', 'last_refreshed_at' => now()];
    $ok = MarketplaceToken::create($base + ['shop_id' => '1', 'shop_name' => 'A', 'status' => MarketplaceToken::STATUS_ACTIVE,
        'access_token_expires_at' => now()->addDay(), 'refresh_token_expires_at' => now()->addDays(20)]);
    $soon = MarketplaceToken::create($base + ['shop_id' => '2', 'shop_name' => 'B', 'status' => MarketplaceToken::STATUS_ACTIVE,
        'access_token_expires_at' => now()->addDay(), 'refresh_token_expires_at' => now()->addDays(3)]);
    $broken = MarketplaceToken::create($base + ['shop_id' => '3', 'shop_name' => 'C', 'status' => MarketplaceToken::STATUS_REFRESH_FAILED, 'last_error' => 'boom']);
    $platform = SalesPlatform::firstOrCreate(['code' => 'lazada'], ['name' => 'Lazada']);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'a', 'name' => 'A', 'marketplace_token_id' => $ok->id]);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'b', 'name' => 'B', 'marketplace_token_id' => $soon->id]);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'c', 'name' => 'C', 'marketplace_token_id' => $broken->id, 'lazada_seller_account_id' => 9]);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'd', 'name' => 'D']);

    $this->get('/catalog/marketplace-settings/token-health')->assertOk()->assertInertia(function ($page) use ($ok, $soon, $broken) {
        $props = $page->toArray()['props'];
        $tokens = collect($props['tokens'])->keyBy('id');

        expect($props['summary'])->toMatchArray(['shops' => 4, 'pim' => 2, 'n8n' => 1, 'none' => 1, 'tokens' => 3, 'errors' => 1, 'warnings' => 1])
            ->and($tokens[$ok->id]['health'])->toBe('ok')
            ->and($tokens[$soon->id]['issues'])->toBe(['refresh_token_expiring'])
            ->and($tokens[$broken->id]['health'])->toBe('error')
            ->and($tokens[$broken->id]['last_error'])->toBe('boom')
            ->and($tokens[$broken->id])->not->toHaveKey('access_token');

        return $page;
    });
});

it('keeps token health behind the connections permission', function () {
    msUser([['channels', 'list_channels']]);

    $this->get('/catalog/marketplace-settings/token-health')->assertForbidden();
});
