<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\User;
use App\Services\Lazada\LazadaAuthService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Lazada Access Token page — this app's own Lazada seller authorisation and
 * automatic token refresh (LazadaConnectionController / LazadaAuthService /
 * marketplace:refresh-tokens).
 */
function lazadaManager(): User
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

function lazadaApp(): MarketplaceApp
{
    return MarketplaceApp::create(['platform' => 'lazada', 'environment' => 'live', 'partner_id' => '135790', 'partner_key' => 'lzd-secret']);
}

function lazadaTokenResponse(string $at, string $rt): array
{
    return [
        'code' => '0',
        'access_token' => $at,
        'refresh_token' => $rt,
        'expires_in' => 604800,
        'refresh_expires_in' => 2592000,
        'account' => 'seller@pumpkin.example',
        'country' => 'th',
        'country_user_info' => [['country' => 'th', 'user_id' => '900', 'seller_id' => '100200300', 'short_code' => 'THXXXX']],
    ];
}

it('shows the page with the callback URL and stores the secret encrypted', function () {
    lazadaManager();

    $this->get('/catalog/marketplace-connections/lazada')->assertOk()
        ->assertInertia(fn ($page) => $page->component('catalog/marketplace-connections/lazada')
            ->where('app', null)
            ->where('callbackUrl', route('catalog.marketplaceConnections.lazada.callback')));

    $this->put('/catalog/marketplace-connections/lazada/app', ['app_key' => '135790', 'app_secret' => 'lzd-secret'])->assertRedirect();
    $app = MarketplaceApp::where('platform', 'lazada')->firstOrFail();
    expect($app->partner_key)->toBe('lzd-secret')
        ->and(DB::table('marketplace_apps')->value('partner_key'))->not->toContain('lzd-secret');

    $this->put('/catalog/marketplace-connections/lazada/app', ['app_key' => '246800', 'app_secret' => ''])->assertRedirect();
    expect($app->fresh()->partner_id)->toBe('246800')->and($app->fresh()->partner_key)->toBe('lzd-secret');
});

it('signs requests like the Lazada SDK', function () {
    $app = lazadaApp();
    $params = ['app_key' => '135790', 'timestamp' => '1700000000000', 'sign_method' => 'sha256', 'code' => 'C'];

    expect((new LazadaAuthService)->sign($app, '/auth/token/create', $params))
        ->toBe(strtoupper(hash_hmac('sha256', '/auth/token/createapp_key135790codeCsign_methodsha256timestamp1700000000000', 'lzd-secret')));
});

it('connects a seller: authorise link, state check, code exchange, seller name', function () {
    lazadaManager();
    lazadaApp();
    Http::fake([
        'auth.lazada.com/rest/auth/token/create' => Http::response(lazadaTokenResponse('AT1', 'RT1')),
        'api.lazada.co.th/rest/seller/get*' => Http::response(['code' => '0', 'data' => ['name' => 'Pumpkin Official', 'seller_id' => 100200300]]),
    ]);

    $location = $this->get('/catalog/marketplace-connections/lazada/connect')->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $q);
    expect($location)->toStartWith('https://auth.lazada.com/oauth/authorize?')
        ->and($q['client_id'])->toBe('135790')
        ->and($q['redirect_uri'])->toBe(route('catalog.marketplaceConnections.lazada.callback'))
        ->and($q['state'])->toBe(session('lazada_auth')['state']);

    // wrong state is refused
    $this->get('/catalog/marketplace-connections/lazada/callback?state=nope&code=C')->assertSessionHas('error');
    expect(MarketplaceToken::count())->toBe(0);

    $this->get('/catalog/marketplace-connections/lazada/connect');
    $state = session('lazada_auth')['state'];
    $this->get("/catalog/marketplace-connections/lazada/callback?state={$state}&code=C")->assertSessionHas('success');

    $token = MarketplaceToken::firstOrFail();
    expect($token->platform)->toBe('lazada')
        ->and($token->shop_id)->toBe('100200300')
        ->and($token->region)->toBe('TH')
        ->and($token->shop_name)->toBe('Pumpkin Official')
        ->and($token->access_token)->toBe('AT1')
        ->and($token->refresh_token)->toBe('RT1')
        ->and($token->access_token_expires_at->diffInDays(now(), true))->toBeGreaterThan(6.9)
        ->and($token->authorization_expires_at->equalTo($token->refresh_token_expires_at))->toBeTrue();

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/auth/token/create')
        && $r['code'] === 'C' && $r['app_key'] === '135790' && $r['sign_method'] === 'sha256' && strlen($r['sign']) === 64);

    // the page loads with a connected shop (connected_by → users.first_name / last_name)
    $this->get('/catalog/marketplace-connections/lazada')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tokens.0.shop_name', 'Pumpkin Official')->has('tokens.0.connected_by'));
});

it('accepts a callback without state from the same session within 10 minutes', function () {
    lazadaManager();
    lazadaApp();
    Http::fake([
        'auth.lazada.com/*' => Http::response(lazadaTokenResponse('AT1', 'RT1')),
        'api.lazada.co.th/*' => Http::response(['code' => '0', 'data' => ['name' => 'Pumpkin Official']]),
    ]);

    $this->get('/catalog/marketplace-connections/lazada/connect');
    $this->get('/catalog/marketplace-connections/lazada/callback?code=C')->assertSessionHas('success');
    expect(MarketplaceToken::count())->toBe(1);

    $this->get('/catalog/marketplace-connections/lazada/connect');
    $this->travel(11)->minutes();
    $this->get('/catalog/marketplace-connections/lazada/callback?code=C')->assertSessionHas('error');
});

it('shows a Lazada error message when the code exchange fails', function () {
    lazadaManager();
    lazadaApp();
    Http::fake(['auth.lazada.com/*' => Http::response(['code' => 'InvalidCode', 'message' => 'Invalid authorization code', 'request_id' => 'x'])]);

    $this->get('/catalog/marketplace-connections/lazada/connect');
    $state = session('lazada_auth')['state'];
    $this->get("/catalog/marketplace-connections/lazada/callback?state={$state}&code=bad")
        ->assertSessionHas('error', fn (string $m) => str_contains($m, 'Invalid authorization code'));
    expect(MarketplaceToken::count())->toBe(0);
});

it('refreshes Lazada tokens due within a day from the scheduled command', function () {
    $app = lazadaApp();
    $due = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'lazada', 'shop_id' => '1', 'access_token' => 'OLD', 'refresh_token' => 'R-OLD',
        'access_token_expires_at' => now()->addHours(10), 'refresh_token_expires_at' => now()->addDays(20),
    ]);
    $fresh = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'lazada', 'shop_id' => '2', 'access_token' => 'KEEP', 'refresh_token' => 'R-KEEP',
        'access_token_expires_at' => now()->addDays(5), 'refresh_token_expires_at' => now()->addDays(20),
    ]);
    Http::fake(['auth.lazada.com/rest/auth/token/refresh' => Http::response(lazadaTokenResponse('NEW', 'R-NEW'))]);

    $this->artisan('marketplace:refresh-tokens')->assertSuccessful();

    expect($due->fresh()->access_token)->toBe('NEW')
        ->and($due->fresh()->refresh_token)->toBe('R-NEW')
        ->and($fresh->fresh()->access_token)->toBe('KEEP');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/auth/token/refresh') && $r['refresh_token'] === 'R-OLD');
});

it('refuses refresh / disconnect of a token from another platform', function () {
    lazadaManager();
    $shopee = MarketplaceApp::create(['platform' => 'shopee', 'environment' => 'test', 'partner_id' => '1', 'partner_key' => 'k']);
    $token = MarketplaceToken::create(['marketplace_app_id' => $shopee->id, 'platform' => 'shopee', 'shop_id' => '9', 'access_token' => 'a', 'refresh_token' => 'r']);

    $this->post("/catalog/marketplace-connections/lazada/tokens/{$token->id}/refresh")->assertNotFound();
    $this->delete("/catalog/marketplace-connections/lazada/tokens/{$token->id}")->assertNotFound();
    expect($token->fresh())->not->toBeNull();
});
