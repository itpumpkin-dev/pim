<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\User;
use App\Services\Shopee\ShopeeAuthService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Shopee Access Token page — this app's own Shopee shop authorisation and
 * automatic token refresh (ShopeeConnectionController / ShopeeAuthService /
 * marketplace:refresh-tokens).
 */
function shopeeManager(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach (['list_marketplace_connections', 'manage_marketplace_connections'] as $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'marketplace_connections', 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function shopeeApp(): MarketplaceApp
{
    return MarketplaceApp::create(['platform' => 'shopee', 'environment' => 'test', 'partner_id' => '1000123', 'partner_key' => 'shpk-secret']);
}

it('stores the partner key encrypted and keeps it when the field is left blank', function () {
    shopeeManager();

    $this->put('/catalog/marketplace-connections/shopee/apps/test', ['partner_id' => '1000123', 'partner_key' => 'shpk-secret'])->assertRedirect();
    $app = MarketplaceApp::where('environment', 'test')->firstOrFail();
    expect($app->partner_key)->toBe('shpk-secret')
        ->and(DB::table('marketplace_apps')->value('partner_key'))->not->toContain('shpk-secret');

    $this->put('/catalog/marketplace-connections/shopee/apps/test', ['partner_id' => '1000999', 'partner_key' => ''])->assertRedirect();
    expect($app->fresh()->partner_id)->toBe('1000999')->and($app->fresh()->partner_key)->toBe('shpk-secret');
});

it('builds a signed authorisation link', function () {
    $app = shopeeApp();
    $url = (new ShopeeAuthService())->authUrl($app, 'https://pim.example/callback?state=x');
    parse_str(parse_url($url, PHP_URL_QUERY), $q);

    expect($url)->toStartWith('https://partner.test-stg.shopeemobile.com/api/v2/shop/auth_partner?')
        ->and($q['sign'])->toBe(hash_hmac('sha256', '1000123/api/v2/shop/auth_partner'.$q['timestamp'], 'shpk-secret'))
        ->and($q['redirect'])->toBe('https://pim.example/callback?state=x');
});

it('connects a shop: state check, code exchange, shop info', function () {
    shopeeManager();
    $app = shopeeApp();
    Http::fake([
        '*/api/v2/auth/token/get*' => Http::response(['access_token' => 'AT1', 'refresh_token' => 'RT1', 'expire_in' => 14400, 'error' => '']),
        '*/api/v2/shop/get_shop_info*' => Http::response(['shop_name' => 'Pumpkin Official', 'region' => 'TH', 'expire_time' => now()->addYear()->timestamp, 'error' => '']),
    ]);

    $redirect = $this->get('/catalog/marketplace-connections/shopee/connect/test');
    expect($redirect->headers->get('Location'))->toStartWith('https://partner.test-stg.shopeemobile.com/');
    $state = session('shopee_auth')['state'];

    // wrong state is refused
    $this->get('/catalog/marketplace-connections/shopee/callback?state=nope&code=C&shop_id=555')->assertSessionHas('error');
    expect(MarketplaceToken::count())->toBe(0);

    $this->get('/catalog/marketplace-connections/shopee/connect/test');
    $state = session('shopee_auth')['state'];
    $this->get("/catalog/marketplace-connections/shopee/callback?state={$state}&code=C&shop_id=555")->assertSessionHas('success');

    $token = MarketplaceToken::firstOrFail();
    expect($token->shop_id)->toBe('555')
        ->and($token->access_token)->toBe('AT1')
        ->and($token->shop_name)->toBe('Pumpkin Official')
        ->and($token->authorization_expires_at)->not->toBeNull()
        ->and($token->marketplace_app_id)->toBe($app->id);

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/v2/auth/token/get') && $r['code'] === 'C' && $r['shop_id'] === 555 && $r['partner_id'] === 1000123);
});

it('accepts a callback without state only from the session that started it, within 10 minutes', function () {
    shopeeManager();
    shopeeApp();
    Http::fake([
        '*/api/v2/auth/token/get*' => Http::response(['access_token' => 'AT1', 'refresh_token' => 'RT1', 'expire_in' => 14400, 'error' => '']),
        '*/api/v2/shop/get_shop_info*' => Http::response(['shop_name' => 'S', 'error' => '']),
    ]);

    // no connect started in this session
    $this->get('/catalog/marketplace-connections/shopee/callback?code=C&shop_id=1')->assertSessionHas('error');

    $this->get('/catalog/marketplace-connections/shopee/connect/test');
    $this->travel(11)->minutes();
    $this->get('/catalog/marketplace-connections/shopee/callback?code=C&shop_id=1')->assertSessionHas('error');
    $this->travelBack();

    $this->get('/catalog/marketplace-connections/shopee/connect/test');
    $this->get('/catalog/marketplace-connections/shopee/callback?code=C&shop_id=1')->assertSessionHas('success');
    expect(MarketplaceToken::where('shop_id', '1')->exists())->toBeTrue();
});

it('refreshes tokens about to expire and flags failures once', function () {
    $user = User::factory()->create();
    $app = shopeeApp();
    $due = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '1', 'access_token' => 'old', 'refresh_token' => 'R-old',
        'access_token_expires_at' => now()->addMinutes(20), 'refresh_token_expires_at' => now()->addDays(20), 'connected_by' => $user->id,
    ]);
    $fresh = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '2', 'access_token' => 'keep', 'refresh_token' => 'R-keep',
        'access_token_expires_at' => now()->addHours(3), 'refresh_token_expires_at' => now()->addDays(20),
    ]);
    Http::fake(['*/api/v2/auth/access_token/get*' => Http::response(['access_token' => 'new', 'refresh_token' => 'R-new', 'expire_in' => 14400, 'error' => ''])]);

    $this->artisan('marketplace:refresh-tokens')->assertSuccessful();

    expect($due->fresh()->access_token)->toBe('new')->and($due->fresh()->refresh_token)->toBe('R-new')
        ->and($fresh->fresh()->access_token)->toBe('keep');
    Http::assertSent(fn (HttpRequest $r) => $r['refresh_token'] === 'R-old' && $r['shop_id'] === 1);

});

it('flags a failed refresh once, not on every run', function () {
    $user = User::factory()->create();
    $app = shopeeApp();
    $due = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '1', 'access_token' => 'old', 'refresh_token' => 'R-old',
        'access_token_expires_at' => now()->addMinutes(5), 'refresh_token_expires_at' => now()->addDays(20), 'connected_by' => $user->id,
    ]);
    Http::fake(['*' => Http::response(['error' => 'error_auth', 'message' => 'Invalid refresh_token'])]);

    $this->artisan('marketplace:refresh-tokens')->assertSuccessful();
    $this->artisan('marketplace:refresh-tokens')->assertSuccessful();

    expect($due->fresh()->status)->toBe(MarketplaceToken::STATUS_REFRESH_FAILED)
        ->and($due->fresh()->last_error)->toContain('Invalid refresh_token')
        ->and($user->notifications()->count())->toBe(1);
});

it('marks a token expired once its refresh token is past 30 days', function () {
    $app = shopeeApp();
    $token = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '1', 'access_token' => 'a', 'refresh_token' => 'r',
        'access_token_expires_at' => now()->subDay(), 'refresh_token_expires_at' => now()->subMinute(),
    ]);
    Http::fake();

    $this->artisan('marketplace:refresh-tokens')->assertSuccessful();

    expect($token->fresh()->status)->toBe(MarketplaceToken::STATUS_EXPIRED);
    Http::assertNothingSent();
});

it('never sends tokens or the partner key to the page', function () {
    shopeeManager();
    $app = shopeeApp();
    MarketplaceToken::create(['marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '1', 'access_token' => 'SECRET-AT', 'refresh_token' => 'SECRET-RT']);

    $html = $this->get('/catalog/marketplace-connections/shopee')->assertOk()->getContent();
    expect($html)->not->toContain('SECRET-AT')->not->toContain('SECRET-RT')->not->toContain('shpk-secret');
});
