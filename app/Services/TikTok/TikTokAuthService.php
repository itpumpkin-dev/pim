<?php

namespace App\Services\TikTok;

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * TikTok Shop Partner seller authorisation ("TikTok Access Token") for this
 * app's own MarketplaceApp (app_key → partner_id, app_secret → partner_key,
 * service_id → meta.service_id), instead of n8n:
 *
 *  1. authUrl() — the seller opens services.tiktokshop.com/open/authorize,
 *     logs in and authorises; TikTok redirects to the app's Redirect URL
 *     (set in Partner Center) with ?code=&state=
 *  2. exchangeCode() — GET auth.tiktok-shops.com/api/v2/token/get
 *     (app_key + app_secret in the query, no signature).
 *  3. refresh() — GET /api/v2/token/refresh; save the refresh_token that
 *     comes back. Expiry fields are absolute unix timestamps, not seconds.
 *  4. fetchShops() — /authorization/202309/shops (signed like TikTokClient,
 *     x-tts-access-token header): every shop this seller authorised, each
 *     with the shop_cipher later API calls need.
 *
 * One token covers all of the seller's shops, so one MarketplaceToken row
 * per seller (shop_id = open_id) with the shops in meta.shops.
 */
class TikTokAuthService
{
    private const SHOPS_PATH = '/authorization/202309/shops';

    public function authUrl(MarketplaceApp $app, string $state): string
    {
        $serviceId = (string) ($app->meta['service_id'] ?? '');
        if ($serviceId === '') {
            throw new RuntimeException('TikTok Service ID is not set.');
        }

        return rtrim((string) config('services.tiktok.services_host'), '/').'/open/authorize?'.http_build_query([
            'service_id' => $serviceId,
            'state' => $state,
        ]);
    }

    /**
     * @return array<string, mixed> token columns + open_id / seller_name / seller_base_region
     */
    public function exchangeCode(MarketplaceApp $app, string $code): array
    {
        return $this->tokenCall('/api/v2/token/get', [
            'app_key' => $app->partner_id,
            'app_secret' => $app->partner_key,
            'auth_code' => $code,
            'grant_type' => 'authorized_code',
        ]);
    }

    public function refresh(MarketplaceToken $token): MarketplaceToken
    {
        $app = $token->app;
        $data = $this->tokenCall('/api/v2/token/refresh', [
            'app_key' => $app->partner_id,
            'app_secret' => $app->partner_key,
            'refresh_token' => $token->refresh_token,
            'grant_type' => 'refresh_token',
        ]);

        $token->fill(array_merge(self::tokenColumns($data), [
            'status' => MarketplaceToken::STATUS_ACTIVE,
            'last_refreshed_at' => now(),
            'last_error' => null,
        ]))->save();

        return $token;
    }

    /**
     * access / refresh token + expiry columns from a token response. The
     * refresh token's end is when the seller has to authorise again, so
     * authorization_expires_at follows it (14-day bell reminder).
     */
    public static function tokenColumns(array $data): array
    {
        $at = fn (string $key) => ! empty($data[$key]) ? now()->setTimestamp((int) $data[$key]) : null;

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => (string) $data['refresh_token'],
            'access_token_expires_at' => $at('access_token_expire_in'),
            'refresh_token_expires_at' => $at('refresh_token_expire_in'),
            'authorization_expires_at' => $at('refresh_token_expire_in'),
        ];
    }

    /** @return list<array{id: string, name: ?string, region: ?string, code: ?string, cipher: ?string}> */
    public function fetchShops(MarketplaceToken $token): array
    {
        $app = $token->app;
        $params = ['app_key' => $app->partner_id, 'timestamp' => now()->getTimestamp()];
        $params['sign'] = $this->sign($app, self::SHOPS_PATH, $params);

        $data = Http::timeout(20)->acceptJson()
            ->withHeaders(['x-tts-access-token' => $token->access_token])
            ->get(rtrim((string) config('services.tiktok.base_url'), '/').self::SHOPS_PATH, $params)
            ->json() ?? [];
        $this->throwOnError($data);

        return array_map(fn (array $shop) => [
            'id' => (string) ($shop['id'] ?? ''),
            'name' => $shop['name'] ?? null,
            'region' => $shop['region'] ?? null,
            'code' => $shop['code'] ?? null,
            'cipher' => $shop['cipher'] ?? null,
        ], $data['data']['shops'] ?? []);
    }

    /** Same signing as TikTokClient::sign() (GET, no body). */
    public function sign(MarketplaceApp $app, string $path, array $params): string
    {
        unset($params['sign'], $params['access_token']);
        ksort($params);
        $base = $path;
        foreach ($params as $key => $value) {
            $base .= $key.$value;
        }

        return hash_hmac('sha256', $app->partner_key.$base.$app->partner_key, $app->partner_key);
    }

    private function tokenCall(string $path, array $query): array
    {
        $response = Http::timeout(20)->acceptJson()
            ->get(rtrim((string) config('services.tiktok.auth_host'), '/').$path, $query);

        $body = $response->json() ?? [];
        $this->throwOnError($body, $response->status());
        $data = $body['data'] ?? [];
        if (empty($data['access_token']) || empty($data['refresh_token'])) {
            throw new RuntimeException('TikTok returned no token (HTTP '.$response->status().').');
        }

        return $data;
    }

    private function throwOnError(array $body, ?int $status = null): void
    {
        if (isset($body['code']) && (int) $body['code'] !== 0) {
            throw new RuntimeException(trim($body['code'].': '.($body['message'] ?? ''), ': ').($status ? " (HTTP {$status})" : ''));
        }
    }
}
