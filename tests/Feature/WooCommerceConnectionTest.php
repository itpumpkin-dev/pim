<?php

use App\Models\MarketplaceApp;
use App\Models\MarketplaceListing;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceCredentials;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/**
 * WooCommerce Connection page — REST API key / WP media login kept in the
 * database (WooCommerceCredentials, .env fallback), WooCommerce's own key
 * generation (/wc-auth/v1/authorize → api callback) and the connection test.
 */
function wooManager(): User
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

beforeEach(function () {
    config(['services.woocommerce' => [
        'url' => 'https://env-shop.example', 'consumer_key' => 'ck_env', 'consumer_secret' => 'cs_env',
        'wp_username' => 'envuser', 'wp_app_password' => 'env pass',
    ]]);
});

it('falls back to .env until the page has a complete key, then uses the database', function () {
    expect(WooCommerceCredentials::current()['source'])->toBe('env');

    wooManager();
    $this->put('/catalog/marketplace-connections/woocommerce/app', ['url' => 'https://shop.example/'])->assertRedirect();
    // URL alone is not a usable connection yet
    expect(WooCommerceCredentials::current()['source'])->toBe('env');

    $this->put('/catalog/marketplace-connections/woocommerce/app', [
        'url' => 'https://shop.example/', 'consumer_key' => 'ck_abc123', 'consumer_secret' => 'cs_def456',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $c = WooCommerceCredentials::current();
    expect($c['source'])->toBe('database')
        ->and($c['url'])->toBe('https://shop.example')
        ->and($c['consumer_key'])->toBe('ck_abc123')
        ->and($c['consumer_secret'])->toBe('cs_def456')
        // media login not set on the page yet → .env
        ->and($c['wp_username'])->toBe('envuser')
        ->and(DB::table('marketplace_apps')->value('partner_key'))->not->toContain('cs_def456');

    $this->put('/catalog/marketplace-connections/woocommerce/app', [
        'url' => 'https://shop.example', 'wp_username' => 'pim', 'wp_app_password' => 'abcd efgh',
    ])->assertSessionHasNoErrors();
    $c = WooCommerceCredentials::current();
    expect($c['consumer_secret'])->toBe('cs_def456') // blank = kept
        ->and($c['wp_username'])->toBe('pim')
        ->and($c['wp_app_password'])->toBe('abcd efgh')
        ->and(json_encode(MarketplaceApp::first()->meta))->not->toContain('abcd efgh');

    // WooCommerceClient picks it up
    Http::fake(['shop.example/wp-json/wc/v3/products/categories*' => Http::response([])]);
    (new WooCommerceClient)->getCategories();
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://shop.example/wp-json/wc/v3/products/categories')
        && $r->header('Authorization')[0] === 'Basic '.base64_encode('ck_abc123:cs_def456'));
});

it('requires key and secret together', function () {
    wooManager();
    $this->put('/catalog/marketplace-connections/woocommerce/app', ['url' => 'https://shop.example', 'consumer_key' => 'ck_abc'])
        ->assertSessionHasErrors('consumer_secret');
});

it('generates a key through WooCommerce: authorise link, callback, return', function () {
    wooManager();
    $this->put('/catalog/marketplace-connections/woocommerce/app', ['url' => 'https://shop.example']);

    $location = $this->get('/catalog/marketplace-connections/woocommerce/connect')->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $q);
    expect($location)->toStartWith('https://shop.example/wc-auth/v1/authorize?')
        ->and($q['scope'])->toBe('read_write')
        ->and($q['callback_url'])->toBe(route('api.woocommerce.authCallback'))
        ->and($q['return_url'])->toBe(route('catalog.marketplaceConnections.woocommerce.returned'));
    $nonce = $q['user_id'];

    // an unknown nonce is refused and changes nothing
    $this->postJson('/api/woocommerce/auth-callback', ['user_id' => 'forged', 'consumer_key' => 'ck_evil', 'consumer_secret' => 'cs_evil'])->assertForbidden();

    // WooCommerce's server-to-server POST (no session)
    $this->postJson('/api/woocommerce/auth-callback', [
        'key_id' => 7, 'user_id' => $nonce, 'consumer_key' => 'ck_new111', 'consumer_secret' => 'cs_new222', 'key_permissions' => 'read_write',
    ])->assertOk();
    expect(WooCommerceCredentials::current()['consumer_key'])->toBe('ck_new111')
        ->and(MarketplaceApp::first()->meta['key_permissions'])->toBe('read_write');

    // the nonce is single-use
    $this->postJson('/api/woocommerce/auth-callback', ['user_id' => $nonce, 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x'])->assertForbidden();
    expect(Cache::has('woocommerce_auth:'.$nonce))->toBeFalse();

    $this->get('/catalog/marketplace-connections/woocommerce/returned?success=1&user_id='.$nonce)
        ->assertRedirect('/catalog/marketplace-connections/woocommerce')->assertSessionHas('success');
});

it('says so when WooCommerce approved but the key never arrived', function () {
    wooManager();
    $this->put('/catalog/marketplace-connections/woocommerce/app', ['url' => 'https://shop.example']);
    $this->get('/catalog/marketplace-connections/woocommerce/connect');

    $this->get('/catalog/marketplace-connections/woocommerce/returned?success=1&user_id=x')->assertSessionHas('error');
});

it('tests the connection and remembers the result', function () {
    wooManager();
    $this->put('/catalog/marketplace-connections/woocommerce/app', [
        'url' => 'https://shop.example', 'consumer_key' => 'ck_abc12345', 'consumer_secret' => 'cs_def', 'wp_username' => 'pim', 'wp_app_password' => 'pw',
    ]);
    Http::fake([
        'shop.example/wp-json/wc/v3/products*' => Http::response([]),
        'shop.example/wp-json/wp/v2/users/me*' => Http::response(['code' => 'incorrect_password', 'message' => 'Wrong password'], 401),
    ]);

    $this->post('/catalog/marketplace-connections/woocommerce/test')->assertSessionHas('error');
    $last = MarketplaceApp::first()->meta['last_test'];
    expect($last['api_ok'])->toBeTrue()->and($last['wp_ok'])->toBeFalse()->and($last['wp_message'])->toBe('Wrong password');

    $this->get('/catalog/marketplace-connections/woocommerce')->assertOk()
        ->assertInertia(fn ($page) => $page->component('catalog/marketplace-connections/woocommerce')
            ->where('active.source', 'database')
            ->where('app.consumer_key_masked', 'ck_…2345')
            ->where('lastTest.api_ok', true));
});

it('lists the WooCommerce shops of PIM with their listing counts', function () {
    $woo = SalesPlatform::firstOrCreate(['code' => 'woocommerce'], ['name' => 'WooCommerce']);
    $other = SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()]);
    $b = SalesPlatformShop::create(['sales_platform_id' => $woo->id, 'code' => 'woo_b', 'name' => 'B shop', 'is_active' => false]);
    $a = SalesPlatformShop::create(['sales_platform_id' => $woo->id, 'code' => 'woo_a', 'name' => 'A shop', 'is_active' => true]);
    SalesPlatformShop::create(['sales_platform_id' => $other->id, 'code' => 'sp_x', 'name' => 'Not woo']);
    foreach ([[true, '2026-12-01 10:00:00'], [false, '2026-12-02 10:00:00'], [true, null]] as $i => [$active, $synced]) {
        MarketplaceListing::create(['sales_platform_shop_id' => $a->id, 'platform' => 'woocommerce', 'item_id' => (string) (100 + $i), 'variant_id' => '0', 'is_active' => $active, 'last_synced_at' => $synced]);
    }

    wooManager();
    $this->get('/catalog/marketplace-connections/woocommerce')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('shops', 2)
        ->where('shops.0.name', 'A shop')
        ->where('shops.0.code', 'woo_a')
        ->where('shops.0.is_active', true)
        ->where('shops.0.listings_total', 3)
        ->where('shops.0.listings_active', 2)
        ->where('shops.0.last_synced_at', fn ($v) => str_starts_with((string) $v, '2026-12-02T10:00:00'))
        ->where('shops.1.name', 'B shop')
        ->where('shops.1.listings_total', 0)
        ->where('shops.1.last_synced_at', null));
});
