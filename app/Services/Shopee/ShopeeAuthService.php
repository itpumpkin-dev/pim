<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Shopee Open Platform v2 shop authorisation ("Auto Access Token") for this
 * app's own MarketplaceApp, instead of n8n:
 *
 *  1. authUrl() — the seller opens /api/v2/shop/auth_partner, logs in and
 *     authorises; Shopee redirects back with ?code=&shop_id=
 *     (or main_account_id= for a merchant account).
 *  2. exchangeCode() — POST /api/v2/auth/token/get → access_token (4 h) +
 *     refresh_token (30 days).
 *  3. refresh() — POST /api/v2/auth/access_token/get; the refresh token
 *     rotates, so the new one must always be saved.
 *  4. fetchShopInfo() — /api/v2/shop/get_shop_info for the shop's name,
 *     region and authorisation expiry (expire_time, 365 days).
 *
 * Public calls sign HMAC-SHA256(partner_key, partner_id + path + timestamp);
 * shop calls append access_token + shop_id to that base string.
 */
class ShopeeAuthService
{
    private const AUTH_PATH = '/api/v2/shop/auth_partner';

    private const TOKEN_PATH = '/api/v2/auth/token/get';

    private const REFRESH_PATH = '/api/v2/auth/access_token/get';

    private const SHOP_INFO_PATH = '/api/v2/shop/get_shop_info';

    /** Shopee: a refresh token is valid for 30 days from when it was issued. */
    public const REFRESH_TOKEN_DAYS = 30;

    public static function host(MarketplaceApp $app): string
    {
        return rtrim((string) config("services.shopee.hosts.{$app->environment}"), '/');
    }

    public function authUrl(MarketplaceApp $app, string $redirectUrl): string
    {
        $timestamp = time();

        return self::host($app).self::AUTH_PATH.'?'.http_build_query([
            'partner_id' => (int) $app->partner_id,
            'timestamp' => $timestamp,
            'sign' => $this->sign($app, self::AUTH_PATH, $timestamp),
            'redirect' => $redirectUrl,
        ]);
    }

    /**
     * Code from the redirect → tokens. A merchant (main) account authorises
     * several shops at once; Shopee then returns their ids in shop_id_list
     * and the same tokens work for each.
     *
     * @return array{access_token: string, refresh_token: string, expire_in: int, shop_ids: list<string>}
     */
    public function exchangeCode(MarketplaceApp $app, string $code, ?string $shopId, ?string $mainAccountId = null): array
    {
        $body = ['code' => $code, 'partner_id' => (int) $app->partner_id];
        if ($shopId !== null && $shopId !== '') {
            $body['shop_id'] = (int) $shopId;
        } elseif ($mainAccountId !== null && $mainAccountId !== '') {
            $body['main_account_id'] = (int) $mainAccountId;
        } else {
            throw new RuntimeException('Shopee did not return a shop_id or main_account_id.');
        }

        $data = $this->post($app, self::TOKEN_PATH, $body);

        $shopIds = isset($body['shop_id'])
            ? [(string) $body['shop_id']]
            : array_map('strval', $data['shop_id_list'] ?? []);

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => (string) $data['refresh_token'],
            'expire_in' => (int) ($data['expire_in'] ?? 14400),
            'shop_ids' => $shopIds,
        ];
    }

    /** New access + refresh token for one shop; saves them on $token. */
    public function refresh(MarketplaceToken $token): MarketplaceToken
    {
        $app = $token->app;
        $data = $this->post($app, self::REFRESH_PATH, [
            'refresh_token' => $token->refresh_token,
            'partner_id' => (int) $app->partner_id,
            'shop_id' => (int) $token->shop_id,
        ]);

        $token->fill([
            'access_token' => (string) $data['access_token'],
            'refresh_token' => (string) $data['refresh_token'],
            'access_token_expires_at' => now()->addSeconds((int) ($data['expire_in'] ?? 14400)),
            'refresh_token_expires_at' => now()->addDays(self::REFRESH_TOKEN_DAYS),
            'status' => MarketplaceToken::STATUS_ACTIVE,
            'last_refreshed_at' => now(),
            'last_error' => null,
        ])->save();

        return $token;
    }

    /**
     * @return array{shop_name: ?string, region: ?string, authorization_expires_at: ?\Illuminate\Support\Carbon}
     */
    public function fetchShopInfo(MarketplaceToken $token): array
    {
        $app = $token->app;
        $timestamp = time();
        $base = $app->partner_id.self::SHOP_INFO_PATH.$timestamp.$token->access_token.$token->shop_id;

        $data = Http::timeout(20)->acceptJson()->get(self::host($app).self::SHOP_INFO_PATH, [
            'partner_id' => (int) $app->partner_id,
            'timestamp' => $timestamp,
            'access_token' => $token->access_token,
            'shop_id' => (int) $token->shop_id,
            'sign' => hash_hmac('sha256', $base, $app->partner_key),
        ])->json() ?? [];

        $this->throwOnError($data);

        return [
            'shop_name' => $data['shop_name'] ?? null,
            'region' => $data['region'] ?? null,
            'authorization_expires_at' => isset($data['expire_time']) ? now()->setTimestamp((int) $data['expire_time']) : null,
        ];
    }

    public function sign(MarketplaceApp $app, string $path, int $timestamp): string
    {
        return hash_hmac('sha256', $app->partner_id.$path.$timestamp, $app->partner_key);
    }

    private function post(MarketplaceApp $app, string $path, array $body): array
    {
        $timestamp = time();
        $response = Http::timeout(20)->acceptJson()->asJson()->post(self::host($app).$path.'?'.http_build_query([
            'partner_id' => (int) $app->partner_id,
            'timestamp' => $timestamp,
            'sign' => $this->sign($app, $path, $timestamp),
        ]), $body);

        $data = $response->json() ?? [];
        $this->throwOnError($data, $response->status());
        if (empty($data['access_token']) || empty($data['refresh_token'])) {
            throw new RuntimeException('Shopee returned no token (HTTP '.$response->status().').');
        }

        return $data;
    }

    private function throwOnError(array $data, ?int $status = null): void
    {
        if (! empty($data['error'])) {
            throw new RuntimeException(trim(($data['error'] ?? '').': '.($data['message'] ?? ''), ': ').($status ? " (HTTP {$status})" : ''));
        }
    }
}
