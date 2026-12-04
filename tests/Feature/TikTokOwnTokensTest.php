<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\TikTok\TikTokAccountResolver;
use App\Services\TikTok\TikTokClient;
use App\Services\TikTok\TikTokCredentials;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

/**
 * TikTok calls use this app's own tokens (TikTok Access Token page) for
 * shops linked to one of a token's shops, n8n's tiktok_tokens only as the
 * fallback (TikTokAccountResolver / TikTokCredentials).
 */
function ownTikTokToken(array $attrs = []): MarketplaceToken
{
    $app = MarketplaceApp::firstOrCreate(
        ['platform' => 'tiktok', 'environment' => 'live'],
        ['partner_id' => 'ttkey', 'partner_key' => 'tt-secret', 'meta' => ['service_id' => '7000']],
    );

    return MarketplaceToken::create(array_merge([
        'marketplace_app_id' => $app->id,
        'platform' => 'tiktok',
        'shop_id' => str_repeat('o', 54),
        'shop_name' => 'Pumpkin Seller',
        'region' => 'TH',
        'access_token' => 'tt-access',
        'refresh_token' => 'tt-refresh',
        'access_token_expires_at' => now()->addDays(5),
        'refresh_token_expires_at' => now()->addDays(25),
        'status' => MarketplaceToken::STATUS_ACTIVE,
        'meta' => ['shops' => [
            ['id' => '7001', 'name' => 'Pumpkin Tools', 'region' => 'TH', 'code' => 'THAAA111', 'cipher' => 'cipher-1'],
            ['id' => '7002', 'name' => 'Pumpkin Garden', 'region' => 'TH', 'code' => 'THBBB222', 'cipher' => 'cipher-2'],
        ]],
    ], $attrs));
}

function ttPlatform(): SalesPlatform
{
    return SalesPlatform::firstOrCreate(['code' => 'tiktok'], ['name' => 'TikTok']);
}

function ttEditor(): User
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

function ttWithoutN8n(): void
{
    config(['database.connections.n8n.database' => 'pimpk_no_such_n8n_db']);
    DB::purge('n8n');
}

it('gives a linked shop the own token with that shop\'s cipher', function () {
    $token = ownTikTokToken();
    $shop = SalesPlatformShop::create(['sales_platform_id' => ttPlatform()->id, 'code' => 'x', 'name' => 'X', 'marketplace_token_id' => $token->id, 'marketplace_shop_id' => '7002']);

    $c = $shop->tiktokCredentials();

    expect($c->source)->toBe('pim')
        ->and($c->appKey)->toBe('ttkey')
        ->and($c->appSecret)->toBe('tt-secret')
        ->and($c->accessToken)->toBe('tt-access')
        ->and($c->shopCipher)->toBe('cipher-2');
});

it('says why when the linked token or its shop can no longer be used', function () {
    $token = ownTikTokToken();
    $gone = SalesPlatformShop::create(['sales_platform_id' => ttPlatform()->id, 'code' => 'g', 'name' => 'Gone', 'marketplace_token_id' => $token->id, 'marketplace_shop_id' => '9999']);
    expect(fn () => $gone->tiktokCredentials())->toThrow(RuntimeException::class, 'shop_missing');

    $token->update(['status' => MarketplaceToken::STATUS_REFRESH_FAILED]);
    $shop = SalesPlatformShop::create(['sales_platform_id' => ttPlatform()->id, 'code' => 'f', 'name' => 'Failed', 'marketplace_token_id' => $token->id, 'marketplace_shop_id' => '7001']);
    expect(fn () => $shop->tiktokCredentials())->toThrow(RuntimeException::class, 'TikTok Access Token page');
});

it('uses a usable own token for shop-independent calls', function () {
    ownTikTokToken(['access_token_expires_at' => now()->subMinute(), 'access_token' => 'old']);
    ownTikTokToken(['shop_id' => str_repeat('p', 54), 'access_token' => 'fresh']);

    $c = TikTokAccountResolver::any();

    expect($c->source)->toBe('pim')->and($c->accessToken)->toBe('fresh')->and($c->shopCipher)->toBe('cipher-1');
});

it('signs calls with the own app, token and shop cipher', function () {
    Http::fake(['*' => Http::response(['code' => 0, 'data' => ['products' => [], 'total_count' => 0]])]);
    $token = ownTikTokToken();

    (new TikTokClient(TikTokCredentials::fromToken($token, '7001')))->searchProducts([], 10);

    Http::assertSent(function (HttpRequest $request) {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $q);

        return $request->header('x-tts-access-token')[0] === 'tt-access'
            && $q['app_key'] === 'ttkey'
            && $q['shop_cipher'] === 'cipher-1'
            && ! empty($q['sign']);
    });
});

it('links shops by TikTok shop code, then by name, one shop per token shop', function () {
    $token = ownTikTokToken();
    $platform = ttPlatform();
    $byCode = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_THAAA111', 'name' => 'Something else']);
    $byName = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_9', 'name' => 'pumpkin garden']);
    $none = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_8', 'name' => 'Unrelated']);

    expect(TikTokAccountResolver::linkShops())->toEqual([$token->id.':7001' => $byCode->id, $token->id.':7002' => $byName->id])
        ->and($byCode->fresh()->marketplace_shop_id)->toBe('7001')
        ->and($byName->fresh()->marketplace_shop_id)->toBe('7002')
        ->and($none->fresh()->marketplace_token_id)->toBeNull()
        ->and(SalesPlatformShop::linkedToTikTok()->pluck('id')->sort()->values()->all())->toBe([$byCode->id, $byName->id]);
});

it('creates shops for own token shops on Sync from TikTok and shows the link on both pages', function () {
    ttEditor();
    $token = ownTikTokToken();
    ttWithoutN8n();

    $this->post('/catalog/sales-platforms/sync-tiktok')->assertRedirect();

    $shops = SalesPlatformShop::where('marketplace_token_id', $token->id)->orderBy('marketplace_shop_id')->get();
    expect($shops->pluck('code')->all())->toBe(['shop_THAAA111', 'shop_THBBB222'])
        ->and($shops->pluck('name')->all())->toBe(['Pumpkin Tools', 'Pumpkin Garden']);

    $this->get('/catalog/marketplace-connections/tiktok')->assertOk()
        ->assertInertia(fn ($page) => $page->where('tokens.0.shops.0.linked_shop', 'Pumpkin Tools'));

    $this->get('/catalog/sales-platforms')->assertOk()->assertInertia(function ($page) {
        $platform = collect($page->toArray()['props']['platforms'])->firstWhere('code', 'tiktok');
        $source = collect($platform['shops'])->firstWhere('name', 'Pumpkin Tools')['token_source'];
        expect($source['source'])->toBe('pim')
            ->and($source['token']['shop_name'])->toBe('Pumpkin Tools (THAAA111)')
            ->and(collect($page->toArray()['props']['tokenOptions']['tiktok'])->pluck('value')->all())->toHaveCount(2);

        return $page;
    });
});

it('lets the shop dialog pick a TikTok token shop, once', function () {
    ttEditor();
    $token = ownTikTokToken();
    $a = SalesPlatformShop::create(['sales_platform_id' => ttPlatform()->id, 'code' => 'a', 'name' => 'A']);
    $b = SalesPlatformShop::create(['sales_platform_id' => ttPlatform()->id, 'code' => 'b', 'name' => 'B']);

    $this->put("/catalog/sales-platforms/shops/{$a->id}", ['name' => 'A', 'is_active' => true, 'marketplace_token' => $token->id.':7002'])->assertSessionHasNoErrors();
    expect($a->fresh()->only(['marketplace_token_id', 'marketplace_shop_id']))->toBe(['marketplace_token_id' => $token->id, 'marketplace_shop_id' => '7002']);

    $this->put("/catalog/sales-platforms/shops/{$b->id}", ['name' => 'B', 'is_active' => true, 'marketplace_token' => $token->id.':7002'])->assertSessionHasErrors('marketplace_token');
    $this->put("/catalog/sales-platforms/shops/{$b->id}", ['name' => 'B', 'is_active' => true, 'marketplace_token' => $token->id.':9999'])->assertSessionHasErrors('marketplace_token');
    $this->put("/catalog/sales-platforms/shops/{$b->id}", ['name' => 'B', 'is_active' => true, 'marketplace_token' => (string) $token->id])->assertSessionHasErrors('marketplace_token');
    $this->put("/catalog/sales-platforms/shops/{$b->id}", ['name' => 'B', 'is_active' => true, 'marketplace_token' => $token->id.':7001'])->assertSessionHasNoErrors();
});
