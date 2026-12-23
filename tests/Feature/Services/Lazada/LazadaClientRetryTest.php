<?php

use App\Models\LazadaSellerAccount;
use App\Services\Lazada\LazadaClient;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

/**
 * LazadaClient::request(): a call Lazada's flow control rejected, or a read its own service failed
 * to serve (E506), is sent again after a wait (2, 5, 10 s); a write (POST) never is.
 */
function lcrClient(): LazadaClient
{
    $account = new LazadaSellerAccount;
    $account->app_key = 'appkey123';
    $account->app_secret = 'appsecret123';
    $account->access_token = 'token123';

    return new LazadaClient($account);
}

function lcrE506(): array
{
    return ['code' => '506', 'type' => 'ISP', 'message' => 'E506: Get product failed', 'request_id' => 'r1'];
}

beforeEach(fn () => Sleep::fake());

test('a read Lazada failed to serve (E506) is read again, and goes through', function () {
    Http::fake(['*/products/get*' => Http::sequence()
        ->push(lcrE506())
        ->push(lcrE506())
        ->push(['code' => '0', 'data' => ['total_products' => 1, 'products' => [['item_id' => 7]]]])]);

    $response = lcrClient()->getAllProducts(0, 50);

    expect($response['data']['products'][0]['item_id'])->toBe(7);
    Http::assertSentCount(3);
    Sleep::assertSequence([Sleep::for(2)->seconds(), Sleep::for(5)->seconds()]);
});

test('E506 every time: three retries, then the error', function () {
    Http::fake(['*/products/get*' => Http::response(lcrE506())]);

    expect(fn () => lcrClient()->getAllProducts(0, 50))->toThrow(RuntimeException::class, 'E506');
    Http::assertSentCount(4);
});

test('a write (POST) is never sent again on E506', function () {
    Http::fake(['*/product/deactivate*' => Http::response(['code' => '506', 'type' => 'ISP', 'message' => 'E506: failed'])]);

    expect(fn () => lcrClient()->deactivateProduct(['item_id' => '123', 'sku_id' => '456', 'seller_sku' => 'SKU-1']))->toThrow(RuntimeException::class);
    Http::assertSentCount(1);
    Sleep::assertNeverSlept();
});

test('a throttled call is still retried', function () {
    Http::fake(['*/products/get*' => Http::sequence()
        ->push(['code' => 'ApiCallLimit', 'message' => 'too many'])
        ->push(['code' => '0', 'data' => ['total_products' => 0, 'products' => []]])]);

    expect(lcrClient()->getAllProducts(0, 50)['code'])->toBe('0');
    Http::assertSentCount(2);
});
