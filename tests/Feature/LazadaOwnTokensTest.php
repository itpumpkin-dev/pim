<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaCredentials;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Lazada calls use this app's own tokens (Lazada Access Token page) for
 * shops linked to one, n8n's lazada_tokens only as the fallback
 * (LazadaAccountResolver / LazadaCredentials).
 */
function ownLazadaToken(array $attrs = []): MarketplaceToken
{
    $app = MarketplaceApp::firstOrCreate(
        ['platform' => 'lazada', 'environment' => 'live'],
        ['partner_id' => '135790', 'partner_key' => 'lzd-secret'],
    );

    return MarketplaceToken::create(array_merge([
        'marketplace_app_id' => $app->id,
        'platform' => 'lazada',
        'shop_id' => '100200300',
        'shop_name' => 'Pumpkin Lazada',
        'region' => 'TH',
        'access_token' => 'own-access',
        'refresh_token' => 'own-refresh',
        'access_token_expires_at' => now()->addDays(5),
        'refresh_token_expires_at' => now()->addDays(25),
        'status' => MarketplaceToken::STATUS_ACTIVE,
    ], $attrs));
}

function lazadaPlatform(): SalesPlatform
{
    return SalesPlatform::firstOrCreate(['code' => 'lazada'], ['name' => 'Lazada']);
}

it('gives a linked shop its own token, on the seller country host', function () {
    $token = ownLazadaToken(['region' => 'MY']);
    $shop = SalesPlatformShop::create(['sales_platform_id' => lazadaPlatform()->id, 'code' => 'shop_a', 'name' => 'A', 'marketplace_token_id' => $token->id]);

    $c = $shop->lazadaCredentials();

    expect($c)->toBeInstanceOf(LazadaCredentials::class)
        ->and($c->source)->toBe('pim')
        ->and($c->appKey)->toBe('135790')
        ->and($c->appSecret)->toBe('lzd-secret')
        ->and($c->accessToken)->toBe('own-access')
        ->and($c->baseUrl)->toBe('https://api.lazada.com.my/rest');
});

it('says why when the linked token can no longer be used and there is no n8n account', function () {
    $token = ownLazadaToken(['status' => MarketplaceToken::STATUS_REFRESH_FAILED]);
    $shop = SalesPlatformShop::create(['sales_platform_id' => lazadaPlatform()->id, 'code' => 'shop_b', 'name' => 'B', 'marketplace_token_id' => $token->id]);

    expect(fn () => $shop->lazadaCredentials())->toThrow(RuntimeException::class, 'Lazada Access Token page');
});

it('returns null for a shop linked to nothing', function () {
    $shop = SalesPlatformShop::create(['sales_platform_id' => lazadaPlatform()->id, 'code' => 'shop_c', 'name' => 'C']);

    expect($shop->lazadaCredentials())->toBeNull();
});

it('uses a usable own token for shop-independent calls, preferring TH', function () {
    ownLazadaToken(['shop_id' => '1', 'region' => 'MY', 'access_token' => 'my-token']);
    ownLazadaToken(['shop_id' => '2', 'region' => 'TH', 'access_token' => 'th-token']);
    ownLazadaToken(['shop_id' => '3', 'region' => 'TH', 'access_token' => 'old', 'access_token_expires_at' => now()->subMinute()]);

    $c = LazadaAccountResolver::any();

    expect($c->source)->toBe('pim')->and($c->accessToken)->toBe('th-token');
});

it('signs calls with the own app and token', function () {
    Http::fake(['*' => Http::response(['code' => '0', 'data' => ['products' => [], 'total_products' => 0]])]);
    $token = ownLazadaToken();

    (new LazadaClient(LazadaCredentials::fromToken($token)))->getLiveProducts();

    Http::assertSent(function (HttpRequest $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $params);
        $sign = $params['sign'];
        unset($params['sign']);
        ksort($params);
        $base = '/products/get';
        foreach ($params as $k => $v) {
            $base .= $k.$v;
        }

        return str_starts_with($request->url(), 'https://api.lazada.co.th/rest/products/get')
            && $params['app_key'] === '135790'
            && $params['access_token'] === 'own-access'
            && $sign === strtoupper(hash_hmac('sha256', $base, 'lzd-secret'));
    });
});

it('links shops to own tokens by seller id, once', function () {
    $token = ownLazadaToken();
    $platform = lazadaPlatform();
    $match = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'seller_100200300', 'name' => 'Match']);
    $other = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'seller_999', 'name' => 'Other']);

    expect(LazadaAccountResolver::linkShops())->toBe([$token->id => $match->id])
        ->and($match->fresh()->marketplace_token_id)->toBe($token->id)
        ->and($other->fresh()->marketplace_token_id)->toBeNull()
        ->and(LazadaAccountResolver::linkShops())->toBe([]);

    expect(SalesPlatformShop::linkedToLazada()->pluck('id')->all())->toBe([$match->id]);
});

it('creates a shop for an own token on Sync from Lazada and shows it on the Access Token page', function () {
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ([['sales_platforms', 'edit_sales_platforms'], ['marketplace_connections', 'list_marketplace_connections']] as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $token = ownLazadaToken();

    // n8n may be unreachable in tests — own tokens are synced either way
    $this->post('/catalog/sales-platforms/sync-lazada')->assertRedirect();

    $shop = SalesPlatformShop::where('marketplace_token_id', $token->id)->first();
    expect($shop)->not->toBeNull()
        ->and($shop->code)->toBe('seller_100200300')
        ->and($shop->name)->toBe('Pumpkin Lazada');

    $this->get('/catalog/marketplace-connections/lazada')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tokens.0.linked_shop', 'Pumpkin Lazada'));
});
