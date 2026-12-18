<?php

use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WooCommerceSite;
use App\Services\Marketplace\Listings\WooCommerceListingFetcher;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceCredentials;
use App\Services\WooCommerce\WooCommerceProductSyncService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;

/**
 * WooCommerce Connection page with several WooCommerce sites (woocommerce_sites): add / edit /
 * remove a site, the primary site, WooCommerce's own key generation (/wc-auth/v1/authorize → api
 * callback) per site, the connection test, and which site each shop calls — a shop never calls
 * another shop's site, and products are pushed only to shops on the primary site.
 */
const WOO_BASE = '/catalog/marketplace-connections/woocommerce';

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

function wooSite(array $attrs = []): WooCommerceSite
{
    return WooCommerceSite::create(array_merge([
        'name' => 'Site '.uniqid(), 'url' => 'https://'.uniqid().'.example', 'consumer_key' => 'ck_'.uniqid(), 'consumer_secret' => 'cs_'.uniqid(),
    ], $attrs));
}

function wooShop(?WooCommerceSite $site, string $name = 'Woo shop'): SalesPlatformShop
{
    $woo = SalesPlatform::firstOrCreate(['code' => 'woocommerce'], ['name' => 'WooCommerce']);

    return SalesPlatformShop::create(['sales_platform_id' => $woo->id, 'code' => 'woo_'.uniqid(), 'name' => $name, 'is_active' => true, 'woocommerce_site_id' => $site?->id]);
}

beforeEach(function () {
    // the testing database was migrated with .env present, which moved a site in
    WooCommerceSite::query()->delete();
    config(['services.woocommerce' => [
        'url' => 'https://env-shop.example', 'consumer_key' => 'ck_env', 'consumer_secret' => 'cs_env',
        'wp_username' => 'envuser', 'wp_app_password' => 'env pass',
    ]]);
});

it('falls back to .env only while no site exists; the first site added becomes the primary', function () {
    expect(WooCommerceCredentials::current()['source'])->toBe('env');

    wooManager();
    $this->post(WOO_BASE.'/sites', [
        'name' => 'Shop', 'url' => 'https://shop.example/', 'consumer_key' => 'ck_abc123', 'consumer_secret' => 'cs_def456',
        'wp_username' => 'pim', 'wp_app_password' => 'abcd efgh',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $site = WooCommerceSite::sole();
    $c = WooCommerceCredentials::current();
    expect($site->is_primary)->toBeTrue()
        ->and($site->url)->toBe('https://shop.example')
        ->and($c['source'])->toBe('database')
        ->and($c['consumer_secret'])->toBe('cs_def456')
        // no .env fallback for the media login any more
        ->and($c['wp_username'])->toBe('pim')
        ->and(DB::table('woocommerce_sites')->value('consumer_secret'))->not->toContain('cs_def456')
        ->and(DB::table('woocommerce_sites')->value('wp_app_password'))->not->toContain('abcd efgh');

    // blank key + secret keep the stored ones
    $this->put(WOO_BASE.'/sites/'.$site->id, ['name' => 'Shop', 'url' => 'https://shop.example'])->assertSessionHasNoErrors();
    expect($site->fresh()->consumer_secret)->toBe('cs_def456')->and($site->fresh()->wp_username)->toBeNull();

    // the masters' client calls the primary site
    Http::fake(['shop.example/wp-json/wc/v3/products/categories*' => Http::response([])]);
    (new WooCommerceClient)->getCategories();
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://shop.example/wp-json/wc/v3/products/categories')
        && $r->header('Authorization')[0] === 'Basic '.base64_encode('ck_abc123:cs_def456'));
});

it('validates a new site: key and secret required, URL unique', function () {
    wooManager();
    wooSite(['url' => 'https://taken.example']);

    $this->post(WOO_BASE.'/sites', ['name' => 'X', 'url' => 'https://new.example'])->assertSessionHasErrors(['consumer_key', 'consumer_secret']);
    $this->post(WOO_BASE.'/sites', ['name' => 'X', 'url' => 'https://taken.example/', 'consumer_key' => 'ck_a', 'consumer_secret' => 'cs_b'])->assertSessionHasErrors('url');
    $this->post(WOO_BASE.'/sites', ['name' => 'X', 'url' => 'https://new.example', 'consumer_key' => 'ck_a'])->assertSessionHasErrors('consumer_secret');
});

it('calls each shop\'s own site, and nothing for a shop without one', function () {
    $a = wooSite(['url' => 'https://a.example', 'consumer_key' => 'ck_a', 'consumer_secret' => 'cs_a', 'is_primary' => true]);
    $b = wooSite(['url' => 'https://b.example', 'consumer_key' => 'ck_b', 'consumer_secret' => 'cs_b']);
    Http::fake(['*' => Http::response([])]);

    iterator_to_array((new WooCommerceListingFetcher)->fetch(wooShop($b)));
    Http::assertSent(fn (HttpRequest $r) => str_starts_with($r->url(), 'https://b.example/wp-json/wc/v3/products')
        && $r->header('Authorization')[0] === 'Basic '.base64_encode('ck_b:cs_b'));
    Http::assertNotSent(fn (HttpRequest $r) => str_contains($r->url(), 'a.example'));

    expect(fn () => iterator_to_array((new WooCommerceListingFetcher)->fetch(wooShop(null))))->toThrow(RuntimeException::class, 'has no WooCommerce site');
});

it('pushes products only to shops on the primary site', function () {
    $primary = wooSite(['is_primary' => true]);
    $other = wooSite();
    $product = Product::create(['sku' => 'WOO-PUSH-1']);
    Http::fake();

    $shop = wooShop($other);
    expect(fn () => WooCommerceProductSyncService::forShop($shop)->push($product, $shop))->toThrow(RuntimeException::class, 'not on the primary WooCommerce site');
    expect(fn () => WooCommerceProductSyncService::forShop($shop)->deactivate($product, $shop))->toThrow(RuntimeException::class, 'not on the primary WooCommerce site');
    Http::assertNothingSent();
});

it('links a shop to a site, and keeps a site that shops use or the primary one from being removed', function () {
    wooManager();
    $primary = wooSite(['is_primary' => true]);
    $other = wooSite();
    $shop = wooShop($primary);

    $this->put(WOO_BASE.'/shops/'.$shop->id.'/site', ['woocommerce_site_id' => $other->id])->assertSessionHasNoErrors();
    expect($shop->fresh()->woocommerce_site_id)->toBe($other->id);

    $this->delete(WOO_BASE.'/sites/'.$other->id)->assertSessionHas('error');
    $this->delete(WOO_BASE.'/sites/'.$primary->id)->assertSessionHas('error');
    expect(WooCommerceSite::count())->toBe(2);

    $this->put(WOO_BASE.'/shops/'.$shop->id.'/site', ['woocommerce_site_id' => null])->assertSessionHasNoErrors();
    $this->delete(WOO_BASE.'/sites/'.$other->id)->assertSessionHas('success');
    expect(WooCommerceSite::pluck('id')->all())->toBe([$primary->id]);

    // only WooCommerce shops can be linked
    $shopee = SalesPlatformShop::create(['sales_platform_id' => SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()])->id, 'code' => 'sp_'.uniqid(), 'name' => 'S']);
    $this->put(WOO_BASE.'/shops/'.$shopee->id.'/site', ['woocommerce_site_id' => $primary->id])->assertNotFound();
});

it('moves the primary flag', function () {
    wooManager();
    $a = wooSite(['is_primary' => true]);
    $b = wooSite();

    $this->post(WOO_BASE.'/sites/'.$b->id.'/primary')->assertSessionHas('success');
    expect($a->fresh()->is_primary)->toBeFalse()->and($b->fresh()->is_primary)->toBeTrue()
        ->and(WooCommerceSite::primary()->id)->toBe($b->id);
});

it('generates a key for one site through WooCommerce: authorise link, callback, return', function () {
    wooManager();
    $a = wooSite(['url' => 'https://a.example', 'is_primary' => true, 'consumer_key' => 'ck_old', 'consumer_secret' => 'cs_old']);
    $b = wooSite(['url' => 'https://b.example', 'consumer_key' => 'ck_oldb', 'consumer_secret' => 'cs_oldb']);

    $location = $this->get(WOO_BASE.'/sites/'.$b->id.'/connect')->headers->get('Location');
    parse_str(parse_url($location, PHP_URL_QUERY), $q);
    expect($location)->toStartWith('https://b.example/wc-auth/v1/authorize?')
        ->and($q['scope'])->toBe('read_write')
        ->and($q['callback_url'])->toBe(route('api.woocommerce.authCallback'))
        ->and($q['return_url'])->toBe(route('catalog.marketplaceConnections.woocommerce.returned'));
    $nonce = $q['user_id'];

    // an unknown nonce is refused and changes nothing
    $this->postJson('/api/woocommerce/auth-callback', ['user_id' => 'forged', 'consumer_key' => 'ck_evil', 'consumer_secret' => 'cs_evil'])->assertForbidden();

    // WooCommerce's server-to-server POST (no session) — lands on site b only
    $this->postJson('/api/woocommerce/auth-callback', [
        'key_id' => 7, 'user_id' => $nonce, 'consumer_key' => 'ck_new111', 'consumer_secret' => 'cs_new222', 'key_permissions' => 'read_write',
    ])->assertOk();
    expect($b->fresh()->consumer_key)->toBe('ck_new111')
        ->and($b->fresh()->key_permissions)->toBe('read_write')
        ->and($a->fresh()->consumer_key)->toBe('ck_old');

    // the nonce is single-use
    $this->postJson('/api/woocommerce/auth-callback', ['user_id' => $nonce, 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x'])->assertForbidden();
    expect(Cache::has('woocommerce_auth:'.$nonce))->toBeFalse();

    $this->get(WOO_BASE.'/returned?success=1&user_id='.$nonce)->assertRedirect(WOO_BASE)->assertSessionHas('success');
});

it('says so when WooCommerce approved but the key never arrived', function () {
    wooManager();
    $site = wooSite();
    $this->get(WOO_BASE.'/sites/'.$site->id.'/connect');

    $this->get(WOO_BASE.'/returned?success=1&user_id=x')->assertSessionHas('error');
});

it('tests one site and remembers the result, as plain text', function () {
    wooManager();
    $site = wooSite(['url' => 'https://shop.example', 'consumer_key' => 'ck_abc12345', 'consumer_secret' => 'cs_def', 'wp_username' => 'pim', 'wp_app_password' => 'pw', 'is_primary' => true]);
    Http::fake([
        'shop.example/wp-json/wc/v3/products*' => Http::response([]),
        'shop.example/wp-json/wp/v2/users/me*' => Http::response(['code' => 'invalid_username', 'message' => '<strong>Error:</strong> Unknown username.'], 401),
    ]);

    $this->post(WOO_BASE.'/sites/'.$site->id.'/test')->assertSessionHas('error');
    $last = $site->fresh()->last_test;
    expect($last['api_ok'])->toBeTrue()->and($last['wp_ok'])->toBeFalse()->and($last['wp_message'])->toBe('Error: Unknown username.');

    $this->get(WOO_BASE)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('catalog/marketplace-connections/woocommerce')
        ->has('sites', 1)
        ->where('sites.0.consumer_key_masked', 'ck_…2345')
        ->where('sites.0.is_primary', true)
        ->where('sites.0.last_test.api_ok', true)
        ->where('envFallback', null)
        ->missing('sites.0.consumer_secret'));
});

it('lists the WooCommerce shops of PIM with their site and listing counts', function () {
    $site = wooSite(['is_primary' => true]);
    wooShop(null, 'B shop');
    $a = wooShop($site, 'A shop');
    SalesPlatformShop::create(['sales_platform_id' => SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()])->id, 'code' => 'sp_x', 'name' => 'Not woo']);
    foreach ([[true, '2026-12-01 10:00:00'], [false, '2026-12-02 10:00:00'], [true, null]] as $i => [$active, $synced]) {
        MarketplaceListing::create(['sales_platform_shop_id' => $a->id, 'platform' => 'woocommerce', 'item_id' => (string) (100 + $i), 'variant_id' => '0', 'is_active' => $active, 'last_synced_at' => $synced]);
    }

    wooManager();
    $this->get(WOO_BASE)->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->has('shops', 2)
        ->where('shops.0.name', 'A shop')
        ->where('shops.0.woocommerce_site_id', $site->id)
        ->where('shops.0.listings_total', 3)
        ->where('shops.0.listings_active', 2)
        ->where('shops.0.last_synced_at', fn ($v) => str_starts_with((string) $v, '2026-12-02T10:00:00'))
        ->where('shops.1.name', 'B shop')
        ->where('shops.1.woocommerce_site_id', null)
        ->where('shops.1.listings_total', 0)
        ->where('sites.0.shops_count', 1));
});
