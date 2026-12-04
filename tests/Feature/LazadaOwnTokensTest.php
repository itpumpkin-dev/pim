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

/** Point the n8n connection at a database that doesn't exist — the sync must work without n8n. */
function withoutN8n(): void
{
    config(['database.connections.n8n.database' => 'pimpk_no_such_n8n_db']);
    DB::purge('n8n');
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
    withoutN8n();

    $this->post('/catalog/sales-platforms/sync-lazada')->assertRedirect();

    $shop = SalesPlatformShop::where('marketplace_token_id', $token->id)->first();
    expect($shop)->not->toBeNull()
        ->and($shop->code)->toBe('seller_100200300')
        ->and($shop->name)->toBe('Pumpkin Lazada');

    $this->get('/catalog/marketplace-connections/lazada')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tokens.0.linked_shop', 'Pumpkin Lazada'));
});

function salesPlatformEditor(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach (['list_sales_platforms', 'create_sales_platforms', 'edit_sales_platforms'] as $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'sales_platforms', 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

it('shows on the Sales Platforms page whether each shop uses the PIM token or n8n, and why', function () {
    salesPlatformEditor();
    $platform = lazadaPlatform();
    $ok = ownLazadaToken();
    $bad = ownLazadaToken(['shop_id' => '555', 'status' => MarketplaceToken::STATUS_REFRESH_FAILED]);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'a', 'name' => 'A Pim', 'marketplace_token_id' => $ok->id, 'lazada_seller_account_id' => 1]);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'b', 'name' => 'B Fallback', 'marketplace_token_id' => $bad->id, 'lazada_seller_account_id' => 2]);
    SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'c', 'name' => 'C N8n', 'lazada_seller_account_id' => 3]);

    $this->get('/catalog/sales-platforms')->assertOk()->assertInertia(function ($page) use ($platform, $ok) {
        $shops = collect($page->toArray()['props']['platforms'])->firstWhere('id', $platform->id)['shops'];
        $byName = collect($shops)->keyBy('name');

        expect($byName['A Pim']['token_source']['source'])->toBe('pim')
            ->and($byName['A Pim']['token_source']['token']['id'])->toBe($ok->id)
            ->and($byName['B Fallback']['token_source'])->toMatchArray(['source' => 'n8n', 'n8n_id' => 2, 'problem' => 'refresh_failed'])
            ->and($byName['C N8n']['token_source'])->toMatchArray(['source' => 'n8n', 'n8n_id' => 3, 'problem' => null])
            ->and(collect($page->toArray()['props']['tokenOptions']['lazada'])->pluck('value')->all())->toContain((string) $ok->id);

        return $page;
    });
});

it('lets the shop dialog pick a Lazada token, one shop per token, Lazada shops only', function () {
    salesPlatformEditor();
    $platform = lazadaPlatform();
    $token = ownLazadaToken();
    $a = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'a', 'name' => 'A']);
    $b = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'b', 'name' => 'B']);

    $this->put("/catalog/sales-platforms/shops/{$a->id}", ['name' => 'A', 'is_active' => true, 'marketplace_token' => (string) $token->id])->assertSessionHasNoErrors();
    expect($a->fresh()->marketplace_token_id)->toBe($token->id);

    $this->put("/catalog/sales-platforms/shops/{$b->id}", ['name' => 'B', 'is_active' => true, 'marketplace_token' => (string) $token->id])
        ->assertSessionHasErrors('marketplace_token');

    $this->put("/catalog/sales-platforms/shops/{$a->id}", ['name' => 'A', 'is_active' => true, 'marketplace_token' => ''])->assertSessionHasNoErrors();
    expect($a->fresh()->marketplace_token_id)->toBeNull();

    $shopee = SalesPlatform::firstOrCreate(['code' => 'shopee'], ['name' => 'Shopee']);
    $s = SalesPlatformShop::create(['sales_platform_id' => $shopee->id, 'code' => 's', 'name' => 'S']);
    $this->put("/catalog/sales-platforms/shops/{$s->id}", ['name' => 'S', 'is_active' => true, 'marketplace_token' => (string) $token->id])
        ->assertSessionHasErrors('marketplace_token');
});

it('links by shop name when the seller id gives no match', function () {
    $token = ownLazadaToken(['shop_name' => 'DuraGears']);
    $shop = SalesPlatformShop::create(['sales_platform_id' => lazadaPlatform()->id, 'code' => 'seller_1', 'name' => 'dura gears']);

    expect(LazadaAccountResolver::linkShops())->toBe([$token->id => $shop->id]);
});

it('does not create a duplicate shop while a Lazada shop is still without a token', function () {
    salesPlatformEditor();
    ownLazadaToken(['shop_name' => 'Brand New Name']);
    SalesPlatformShop::create(['sales_platform_id' => lazadaPlatform()->id, 'code' => 'seller_1', 'name' => 'duragears']);
    withoutN8n();

    $this->post('/catalog/sales-platforms/sync-lazada')->assertRedirect()
        // n8n is down here, so the notice comes as the error flash
        ->assertSessionHas('error', fn (string $m) => str_contains($m, '1 Lazada token(s) matched no shop'));

    expect(SalesPlatformShop::where('code', 'seller_100200300')->exists())->toBeFalse();
});
