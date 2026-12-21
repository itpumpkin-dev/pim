<?php

use App\Http\Controllers\Catalog\ProductMatchingDetailController;
use App\Models\AuditLog;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaCredentials;
use App\Services\Marketplace\Listings\Details\MarketplaceListingPostmanExport;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeCredentials;
use App\Services\TikTok\TikTokClient;
use App\Services\TikTok\TikTokCredentials;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * "Postman" download of the Raw JSON dialog: the clients' presigned GETs (same signature the
 * live calls use), the collection built from a real Shopee token, and the endpoint's gates —
 * Administrator only, password re-entered, shop access, audit log, never the app secret.
 */
function ppeShopeeShop(): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()]);
    $app = MarketplaceApp::firstOrCreate(['platform' => 'shopee', 'environment' => 'live'], ['partner_id' => '2001234', 'partner_key' => 'PARTNER-KEY-SECRET']);
    $token = MarketplaceToken::create([
        'marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '57198184', 'access_token' => 'ACCESS-TOKEN-1',
        'refresh_token' => 'REFRESH-TOKEN-1', 'access_token_expires_at' => now()->addHours(3), 'status' => MarketplaceToken::STATUS_ACTIVE,
    ]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'ppe_'.uniqid(), 'name' => 'PPE '.uniqid(), 'marketplace_token_id' => $token->id]);
}

function ppeListing(SalesPlatformShop $shop): MarketplaceListing
{
    return MarketplaceListing::create(['sales_platform_shop_id' => $shop->id, 'platform' => 'shopee', 'item_id' => '27763421033', 'variant_id' => '1', 'seller_sku' => '40278', 'is_active' => true]);
}

function ppeAdmin(string $password = 'right-password'): User
{
    $user = User::factory()->create(['password_hash' => Hash::make($password)]);
    $role = Role::where('label', 'Administrator')->first() ?? Role::create(['label' => 'Administrator']);
    $user->roles()->attach($role->id);

    return $user->fresh();
}

function ppeCall(User $user, MarketplaceListing $listing, ?string $password)
{
    test()->actingAs($user);
    $request = Request::create('/catalog/marketplace/product-matching/listings/'.$listing->id.'/postman', 'POST', $password === null ? [] : ['password' => $password]);
    $request->setUserResolver(fn () => $user);

    return app(ProductMatchingDetailController::class)->postman($request, $listing, app(MarketplaceListingPostmanExport::class));
}

beforeEach(fn () => Http::preventStrayRequests());

test('Shopee presignedGet carries the common params and the same HMAC the live calls use', function () {
    $client = new ShopeeClient(new ShopeeCredentials('2001234', 'KEY', 'TOK', '57198184', 'https://partner.shopeemobile.com', 'pim'));
    $r = $client->presignedGet('/api/v2/product/get_item_base_info', ['item_id_list' => '42']);
    parse_str(parse_url($r['url'], PHP_URL_QUERY), $q);

    expect($r['method'])->toBe('GET')
        ->and($r['url'])->toStartWith('https://partner.shopeemobile.com/api/v2/product/get_item_base_info?')
        ->and($q)->toMatchArray(['partner_id' => '2001234', 'access_token' => 'TOK', 'shop_id' => '57198184', 'item_id_list' => '42'])
        ->and($q['sign'])->toBe(hash_hmac('sha256', '2001234/api/v2/product/get_item_base_info'.$q['timestamp'].'TOK57198184', 'KEY'))
        ->and($r['url'])->not->toContain('KEY');
});

test('Lazada presignedGet signs every param, uppercase', function () {
    $client = new LazadaClient(new LazadaCredentials('APPKEY', 'SECRET', 'TOK', 'https://api.lazada.co.th/rest', 'pim'));
    parse_str(parse_url($client->presignedGet('/product/item/get', ['item_id' => '9'])['url'], PHP_URL_QUERY), $q);
    $sign = $q['sign'];
    unset($q['sign']);
    ksort($q);
    $base = '/product/item/get';
    foreach ($q as $k => $v) {
        $base .= $k.$v;
    }

    expect($q)->toMatchArray(['app_key' => 'APPKEY', 'access_token' => 'TOK', 'item_id' => '9', 'sign_method' => 'sha256'])
        ->and($sign)->toBe(strtoupper(hash_hmac('sha256', $base, 'SECRET')));
});

test('TikTok presignedGet sends the token as a header, not in the signed query', function () {
    $client = new TikTokClient(new TikTokCredentials('APPKEY', 'SECRET', 'TOK', 'CIPHER', 'https://open-api.tiktokglobalshop.com', 'pim'));
    $r = $client->presignedGet('/product/202309/products/123');
    parse_str(parse_url($r['url'], PHP_URL_QUERY), $q);
    $sign = $q['sign'];
    unset($q['sign']);
    ksort($q);
    $base = '/product/202309/products/123';
    foreach ($q as $k => $v) {
        $base .= $k.$v;
    }

    expect($r['headers'])->toBe(['x-tts-access-token' => 'TOK', 'content-type' => 'application/json'])
        ->and($q)->toMatchArray(['app_key' => 'APPKEY', 'shop_cipher' => 'CIPHER'])
        ->and($q)->not->toHaveKey('access_token')
        ->and($sign)->toBe(hash_hmac('sha256', 'SECRET'.$base.'SECRET', 'SECRET'));
});

test('an Administrator with the right password gets a Postman collection without the partner key, and it is audit-logged', function () {
    $listing = ppeListing(ppeShopeeShop());
    $response = ppeCall(ppeAdmin(), $listing, 'right-password');
    $body = $response->getContent();
    $json = json_decode($body, true);

    expect($response->getStatusCode())->toBe(200)
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('Content-Disposition'))->toContain('attachment')
        ->and($json['info']['schema'])->toBe('https://schema.getpostman.com/json/collection/v2.1.0/collection.json')
        ->and(collect($json['item'])->pluck('name')->all())->toBe(['get_item_base_info', 'get_model_list'])
        ->and($json['item'][0]['request']['url']['raw'])->toContain('access_token=ACCESS-TOKEN-1')
        ->and(collect($json['item'][0]['request']['url']['query'])->pluck('value', 'key')->all())->toHaveKeys(['partner_id', 'timestamp', 'sign', 'item_id_list'])
        ->and($body)->not->toContain('PARTNER-KEY-SECRET')
        ->and($body)->not->toContain('REFRESH-TOKEN-1');

    $log = AuditLog::where('event', 'postman_export')->where('auditable_id', $listing->id)->sole();
    expect($log->new_values)->toBe(['platform' => 'shopee', 'shop_id' => $listing->sales_platform_shop_id, 'item_id' => '27763421033'])
        ->and(json_encode($log->new_values))->not->toContain('ACCESS-TOKEN-1');
});

test('a wrong or missing password is a validation error and exports nothing', function () {
    $listing = ppeListing(ppeShopeeShop());
    $admin = ppeAdmin();

    expect(fn () => ppeCall($admin, $listing, 'wrong'))->toThrow(ValidationException::class);
    expect(fn () => ppeCall($admin, $listing, null))->toThrow(ValidationException::class);
    expect(AuditLog::where('event', 'postman_export')->count())->toBe(0);
});

test('a non-Administrator gets 403 even with the right password', function () {
    $listing = ppeListing(ppeShopeeShop());
    $user = User::factory()->create(['password_hash' => Hash::make('right-password')]);

    expect(fn () => ppeCall($user->fresh(), $listing, 'right-password'))->toThrow(HttpException::class);
    expect(AuditLog::where('event', 'postman_export')->count())->toBe(0);
});

test('the route is POST, needs list_marketplace and is throttled', function () {
    $route = Route::getRoutes()->getByName('catalog.marketplace.productMatching.postman');

    expect($route->methods())->toBe(['POST'])
        ->and($route->gatherMiddleware())->toContain('permission:marketplace,list_marketplace')
        ->and($route->gatherMiddleware())->toContain('throttle:5,1');
});
