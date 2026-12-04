<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\User;
use App\Services\TikTok\TikTokAuthService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * TikTok Access Token page — this app's own TikTok Shop seller authorisation
 * and automatic token refresh (TikTokConnectionController /
 * TikTokAuthService / marketplace:refresh-tokens).
 */
function tiktokManager(): User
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

function tiktokApp(): MarketplaceApp
{
    return MarketplaceApp::create(['platform' => 'tiktok', 'environment' => 'live', 'partner_id' => 'abc123key', 'partner_key' => 'tt-secret', 'meta' => ['service_id' => '7000111222']]);
}

function tiktokTokenResponse(string $at, string $rt): array
{
    return [
        'code' => 0,
        'message' => 'success',
        'data' => [
            'access_token' => $at,
            'access_token_expire_in' => now()->addDays(7)->getTimestamp(),
            'refresh_token' => $rt,
            'refresh_token_expire_in' => now()->addDays(60)->getTimestamp(),
            'open_id' => str_repeat('o', 54), // real open_ids are 54 chars
            'seller_name' => 'Pumpkin Official',
            'seller_base_region' => 'TH',
        ],
    ];
}

function tiktokShopsResponse(): array
{
    return ['code' => 0, 'data' => ['shops' => [['id' => '7495', 'name' => 'Pumpkin TH', 'region' => 'TH', 'code' => 'THLC', 'cipher' => 'ROW_secret_cipher']]]];
}

it('saves app key, secret (encrypted) and service id', function () {
    tiktokManager();

    $this->get('/catalog/marketplace-connections/tiktok')->assertOk()
        ->assertInertia(fn ($page) => $page->component('catalog/marketplace-connections/tiktok')
            ->where('app', null)
            ->where('callbackUrl', route('catalog.marketplaceConnections.tiktok.callback')));

    $this->put('/catalog/marketplace-connections/tiktok/app', ['app_key' => 'abc123key', 'app_secret' => 'tt-secret', 'service_id' => '7000111222'])->assertRedirect();
    $app = MarketplaceApp::where('platform', 'tiktok')->firstOrFail();
    expect($app->partner_key)->toBe('tt-secret')
        ->and($app->meta['service_id'])->toBe('7000111222')
        ->and(DB::table('marketplace_apps')->value('partner_key'))->not->toContain('tt-secret');

    $this->put('/catalog/marketplace-connections/tiktok/app', ['app_key' => 'newkey', 'app_secret' => '', 'service_id' => '7000999'])->assertRedirect();
    expect($app->fresh()->partner_id)->toBe('newkey')->and($app->fresh()->partner_key)->toBe('tt-secret')->and($app->fresh()->meta['service_id'])->toBe('7000999');
});

it('signs like TikTokClient', function () {
    $app = tiktokApp();
    $params = ['app_key' => 'abc123key', 'timestamp' => 1700000000, 'access_token' => 'ignored'];

    expect((new TikTokAuthService)->sign($app, '/authorization/202309/shops', $params))
        ->toBe(hash_hmac('sha256', 'tt-secret/authorization/202309/shopsapp_keyabc123keytimestamp1700000000tt-secret', 'tt-secret'));
});

it('connects a seller: authorise link, state check, token, shop list', function () {
    tiktokManager();
    tiktokApp();
    Http::fake([
        'auth.tiktok-shops.com/api/v2/token/get*' => Http::response(tiktokTokenResponse('AT1', 'RT1')),
        'open-api.tiktokglobalshop.com/authorization/202309/shops*' => Http::response(tiktokShopsResponse()),
    ]);

    $location = $this->get('/catalog/marketplace-connections/tiktok/connect')->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $q);
    expect($location)->toStartWith('https://services.tiktokshop.com/open/authorize?')
        ->and($q['service_id'])->toBe('7000111222')
        ->and($q['state'])->toBe(session('tiktok_auth')['state']);

    $this->get('/catalog/marketplace-connections/tiktok/callback?state=nope&code=C')->assertSessionHas('error');
    expect(MarketplaceToken::count())->toBe(0);

    $this->get('/catalog/marketplace-connections/tiktok/connect');
    $state = session('tiktok_auth')['state'];
    $this->get("/catalog/marketplace-connections/tiktok/callback?state={$state}&code=C")->assertSessionHas('success');

    $token = MarketplaceToken::firstOrFail();
    expect($token->platform)->toBe('tiktok')
        ->and($token->shop_id)->toBe(str_repeat('o', 54))
        ->and($token->shop_name)->toBe('Pumpkin Official')
        ->and($token->access_token)->toBe('AT1')
        ->and($token->access_token_expires_at->diffInDays(now(), true))->toBeGreaterThan(6.9)
        ->and($token->refresh_token_expires_at->diffInDays(now(), true))->toBeGreaterThan(59)
        ->and($token->meta['shops'][0]['cipher'])->toBe('ROW_secret_cipher');

    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/v2/token/get')
        && $r['auth_code'] === 'C' && $r['app_key'] === 'abc123key' && $r['grant_type'] === 'authorized_code');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/authorization/202309/shops') && $r->header('x-tts-access-token')[0] === 'AT1');

    // the page lists the shops but never their cipher
    $this->get('/catalog/marketplace-connections/tiktok')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tokens.0.shops.0.name', 'Pumpkin TH')->missing('tokens.0.shops.0.cipher'));
});

it('shows the TikTok error message when the code exchange fails', function () {
    tiktokManager();
    tiktokApp();
    Http::fake(['auth.tiktok-shops.com/*' => Http::response(['code' => 36004004, 'message' => 'auth code is invalid', 'data' => null])]);

    $this->get('/catalog/marketplace-connections/tiktok/connect');
    $state = session('tiktok_auth')['state'];
    $this->get("/catalog/marketplace-connections/tiktok/callback?state={$state}&code=bad")
        ->assertSessionHas('error', fn (string $m) => str_contains($m, 'auth code is invalid'));
    expect(MarketplaceToken::count())->toBe(0);
});

it('refreshes TikTok tokens due within a day from the scheduled command', function () {
    $app = tiktokApp();
    $due = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'tiktok', 'shop_id' => 'OPEN-1', 'access_token' => 'OLD', 'refresh_token' => 'R-OLD',
        'access_token_expires_at' => now()->addHours(10), 'refresh_token_expires_at' => now()->addDays(50),
    ]);
    Http::fake(['auth.tiktok-shops.com/api/v2/token/refresh*' => Http::response(tiktokTokenResponse('NEW', 'R-NEW'))]);

    $this->artisan('marketplace:refresh-tokens')->assertSuccessful();

    expect($due->fresh()->access_token)->toBe('NEW')->and($due->fresh()->refresh_token)->toBe('R-NEW');
    Http::assertSent(fn (HttpRequest $r) => str_contains($r->url(), '/api/v2/token/refresh') && $r['refresh_token'] === 'R-OLD' && $r['grant_type'] === 'refresh_token');
});

it('needs a service id before connecting', function () {
    tiktokManager();
    MarketplaceApp::create(['platform' => 'tiktok', 'environment' => 'live', 'partner_id' => 'k', 'partner_key' => 's']);

    $this->get('/catalog/marketplace-connections/tiktok/connect')->assertSessionHas('error');
});
