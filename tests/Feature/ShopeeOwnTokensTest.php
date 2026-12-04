<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeCredentials;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * Shopee calls use this app's own tokens (Shopee Access Token page) for
 * shops linked to one, n8n's shopee_tokens only as the fallback
 * (ShopeeAccountResolver / ShopeeCredentials). Only live tokens are picked
 * automatically.
 */
function ownShopeeToken(array $attrs = [], string $env = 'live'): MarketplaceToken
{
    $app = MarketplaceApp::firstOrCreate(
        ['platform' => 'shopee', 'environment' => $env],
        ['partner_id' => $env === 'live' ? '2001' : '1001', 'partner_key' => 'sp-key-'.$env],
    );

    return MarketplaceToken::create(array_merge([
        'marketplace_app_id' => $app->id,
        'platform' => 'shopee',
        'shop_id' => '88001',
        'shop_name' => 'Pumpkin Shopee',
        'region' => 'TH',
        'access_token' => 'sp-access',
        'refresh_token' => 'sp-refresh',
        'access_token_expires_at' => now()->addHours(3),
        'refresh_token_expires_at' => now()->addDays(25),
        'status' => MarketplaceToken::STATUS_ACTIVE,
    ], $attrs));
}

function spPlatform(): SalesPlatform
{
    return SalesPlatform::firstOrCreate(['code' => 'shopee'], ['name' => 'Shopee']);
}

function spEditor(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ([['sales_platforms', 'list_sales_platforms'], ['sales_platforms', 'edit_sales_platforms'], ['marketplace_connections', 'list_marketplace_connections']] as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function spWithoutN8n(): void
{
    config(['database.connections.n8n.database' => 'pimpk_no_such_n8n_db']);
    DB::purge('n8n');
}

it('gives a linked shop its own token on the environment host', function () {
    config(['services.shopee.hosts.test' => 'https://partner.test-stg.shopeemobile.com']);
    $token = ownShopeeToken([], 'test');
    $shop = SalesPlatformShop::create(['sales_platform_id' => spPlatform()->id, 'code' => 'x', 'name' => 'X', 'marketplace_token_id' => $token->id]);

    $c = $shop->shopeeCredentials();

    expect($c->source)->toBe('pim')
        ->and($c->partnerId)->toBe('1001')
        ->and($c->partnerKey)->toBe('sp-key-test')
        ->and($c->accessToken)->toBe('sp-access')
        ->and($c->shopId)->toBe('88001')
        ->and($c->baseUrl)->toBe('https://partner.test-stg.shopeemobile.com');
});

it('says why when the linked token can no longer be used and there is no n8n account', function () {
    $token = ownShopeeToken(['access_token_expires_at' => now()->subMinute()]);
    $shop = SalesPlatformShop::create(['sales_platform_id' => spPlatform()->id, 'code' => 'y', 'name' => 'Y', 'marketplace_token_id' => $token->id]);

    expect(fn () => $shop->shopeeCredentials())->toThrow(RuntimeException::class, 'access token expired');
});

it('uses only a live own token for shop-independent calls', function () {
    ownShopeeToken(['shop_id' => '1', 'access_token' => 'sandbox'], 'test');
    expect(ShopeeAccountResolver::usableTokens()->count())->toBe(1);

    ownShopeeToken(['shop_id' => '2', 'access_token' => 'live-one']);
    $c = ShopeeAccountResolver::any();

    expect($c->source)->toBe('pim')->and($c->accessToken)->toBe('live-one');
});

it('signs calls with the own partner, token and shop', function () {
    config(['services.shopee.hosts.live' => 'https://partner.shopeemobile.com']);
    Http::fake(['*' => Http::response(['response' => ['category_list' => []]])]);
    $token = ownShopeeToken();

    (new ShopeeClient(ShopeeCredentials::fromToken($token)))->getCategoryTree();

    Http::assertSent(function (HttpRequest $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);
        $base = '2001'.parse_url($request->url(), PHP_URL_PATH).$q['timestamp'].'sp-access'.'88001';

        return str_starts_with($request->url(), 'https://partner.shopeemobile.com/api/v2/')
            && $q['partner_id'] === '2001' && $q['shop_id'] === '88001' && $q['access_token'] === 'sp-access'
            && $q['sign'] === hash_hmac('sha256', $base, 'sp-key-live');
    });
});

it('links shops to live tokens by n8n shop id, shop code or name — never to a test token', function () {
    $live = ownShopeeToken();
    $byCode = ownShopeeToken(['shop_id' => '88002', 'shop_name' => 'Other']);
    $byName = ownShopeeToken(['shop_id' => '88003', 'shop_name' => 'Pumpkin Garden']);
    ownShopeeToken(['shop_id' => '99999', 'shop_name' => 'Sandbox'], 'test');
    $p = spPlatform();
    $a = SalesPlatformShop::create(['sales_platform_id' => $p->id, 'code' => 'manual_a', 'name' => 'A', 'shopee_seller_account_id' => '88001']);
    $b = SalesPlatformShop::create(['sales_platform_id' => $p->id, 'code' => 'shop_88002', 'name' => 'B']);
    $c = SalesPlatformShop::create(['sales_platform_id' => $p->id, 'code' => 'c', 'name' => 'pumpkin garden']);
    $d = SalesPlatformShop::create(['sales_platform_id' => $p->id, 'code' => 'shop_99999', 'name' => 'Sandbox']);

    expect(ShopeeAccountResolver::linkShops())->toEqual([$live->id => $a->id, $byCode->id => $b->id, $byName->id => $c->id])
        ->and($d->fresh()->marketplace_token_id)->toBeNull()
        ->and(SalesPlatformShop::linkedToShopee()->pluck('id')->sort()->values()->all())->toBe([$a->id, $b->id, $c->id]);
});

it('creates shops for live tokens on Sync from Shopee and shows the link on both pages', function () {
    spEditor();
    $token = ownShopeeToken();
    ownShopeeToken(['shop_id' => '99999'], 'test');
    spWithoutN8n();

    $this->post('/catalog/sales-platforms/sync-shopee')->assertRedirect();

    expect(SalesPlatformShop::where('marketplace_token_id', $token->id)->value('code'))->toBe('shop_88001')
        ->and(SalesPlatformShop::where('code', 'shop_99999')->exists())->toBeFalse();

    $this->get('/catalog/marketplace-connections/shopee')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tokens', fn ($rows) => collect($rows)->firstWhere('id', $token->id)['linked_shop'] === 'Pumpkin Shopee'));

    $this->get('/catalog/sales-platforms')->assertOk()->assertInertia(function ($page) {
        $platform = collect($page->toArray()['props']['platforms'])->firstWhere('code', 'shopee');
        expect(collect($platform['shops'])->firstWhere('code', 'shop_88001')['token_source']['source'])->toBe('pim')
            ->and(collect($page->toArray()['props']['tokenOptions']['shopee'])->pluck('label')->implode('|'))->toContain('TEST');

        return $page;
    });
});

it('lets the shop dialog pick a Shopee token, one shop per token', function () {
    spEditor();
    $token = ownShopeeToken();
    $a = SalesPlatformShop::create(['sales_platform_id' => spPlatform()->id, 'code' => 'a', 'name' => 'A']);
    $b = SalesPlatformShop::create(['sales_platform_id' => spPlatform()->id, 'code' => 'b', 'name' => 'B']);

    $this->put("/catalog/sales-platforms/shops/{$a->id}", ['name' => 'A', 'is_active' => true, 'marketplace_token' => (string) $token->id])->assertSessionHasNoErrors();
    expect($a->fresh()->marketplace_token_id)->toBe($token->id);

    $this->put("/catalog/sales-platforms/shops/{$b->id}", ['name' => 'B', 'is_active' => true, 'marketplace_token' => (string) $token->id])->assertSessionHasErrors('marketplace_token');
});
