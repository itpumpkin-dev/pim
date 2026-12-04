<?php

namespace App\Services\Lazada;

use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Lazada Open Platform seller authorisation ("Lazada Access Token") for this
 * app's own MarketplaceApp (app_key → partner_id, app_secret → partner_key),
 * instead of n8n:
 *
 *  1. authUrl() — the seller opens auth.lazada.com/oauth/authorize, logs in
 *     and authorises; Lazada redirects to the app's registered Callback URL
 *     with ?code=
 *  2. exchangeCode() — /auth/token/create → access_token + refresh_token,
 *     plus country_user_info (one seller_id per country the account sells in).
 *  3. refresh() — /auth/token/refresh; save whatever refresh_token comes back.
 *     Once refresh_expires_in runs out the seller has to authorise again.
 *  4. fetchSellerInfo() — /seller/get on the seller's country host for the
 *     shop name.
 *
 * Signing (same as LazadaClient): sort params by key, concatenate
 * "{key}{value}…", prefix the API path, HMAC-SHA256 with app_secret, upper hex.
 */
class LazadaAuthService
{
    private const AUTHORIZE_PATH = '/oauth/authorize';

    private const TOKEN_PATH = '/auth/token/create';

    private const REFRESH_PATH = '/auth/token/refresh';

    private const SELLER_PATH = '/seller/get';

    public function authUrl(MarketplaceApp $app, string $redirectUrl, ?string $state = null): string
    {
        return rtrim((string) config('services.lazada.auth_host'), '/').self::AUTHORIZE_PATH.'?'.http_build_query(array_filter([
            'response_type' => 'code',
            'force_auth' => 'true',
            'redirect_uri' => $redirectUrl,
            'client_id' => $app->partner_id,
            'state' => $state,
        ]));
    }

    /**
     * @return array{access_token: string, refresh_token: string, expires_in: int, refresh_expires_in: int, account: ?string, sellers: list<array{seller_id: string, country: ?string}>}
     */
    public function exchangeCode(MarketplaceApp $app, string $code): array
    {
        $data = $this->tokenCall($app, self::TOKEN_PATH, ['code' => $code]);

        $sellers = [];
        foreach ($data['country_user_info'] ?? [] as $info) {
            $sellerId = (string) ($info['seller_id'] ?? $info['user_id'] ?? '');
            if ($sellerId !== '') {
                $sellers[] = ['seller_id' => $sellerId, 'country' => isset($info['country']) ? strtoupper((string) $info['country']) : null];
            }
        }
        if ($sellers === []) {
            throw new RuntimeException('Lazada returned no seller in country_user_info.');
        }

        return [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => (string) $data['refresh_token'],
            'expires_in' => (int) ($data['expires_in'] ?? 0),
            'refresh_expires_in' => (int) ($data['refresh_expires_in'] ?? 0),
            'account' => $data['account'] ?? null,
            'sellers' => $sellers,
        ];
    }

    /** New access (+ refresh) token for one seller; saves them on $token. */
    public function refresh(MarketplaceToken $token): MarketplaceToken
    {
        $data = $this->tokenCall($token->app, self::REFRESH_PATH, ['refresh_token' => $token->refresh_token]);

        $token->fill(array_merge(self::expiries($data), [
            'access_token' => (string) $data['access_token'],
            'refresh_token' => (string) $data['refresh_token'],
            'status' => MarketplaceToken::STATUS_ACTIVE,
            'last_refreshed_at' => now(),
            'last_error' => null,
        ]))->save();

        return $token;
    }

    /**
     * Expiry columns from a token response. Lazada's refresh token is the
     * authorisation itself (it does not slide), so authorization_expires_at
     * follows it — the 14-day reminder then fires before it runs out.
     */
    public static function expiries(array $data): array
    {
        $refreshAt = ! empty($data['refresh_expires_in']) ? now()->addSeconds((int) $data['refresh_expires_in']) : null;

        return [
            'access_token_expires_at' => ! empty($data['expires_in']) ? now()->addSeconds((int) $data['expires_in']) : null,
            'refresh_token_expires_at' => $refreshAt,
            'authorization_expires_at' => $refreshAt,
        ];
    }

    /** @return array{shop_name: ?string} */
    public function fetchSellerInfo(MarketplaceToken $token): array
    {
        $params = $this->commonParams($token->app) + ['access_token' => $token->access_token];
        $params['sign'] = $this->sign($token->app, self::SELLER_PATH, $params);

        $data = Http::timeout(20)->acceptJson()->get(self::apiHost($token->region).self::SELLER_PATH, $params)->json() ?? [];
        $this->throwOnError($data);

        return ['shop_name' => $data['data']['name'] ?? null];
    }

    public static function apiHost(?string $country): string
    {
        $hosts = (array) config('services.lazada.api_hosts');

        return rtrim((string) ($hosts[strtolower((string) $country)] ?? config('services.lazada.base_url')), '/');
    }

    public function sign(MarketplaceApp $app, string $apiPath, array $params): string
    {
        ksort($params);
        $base = $apiPath;
        foreach ($params as $key => $value) {
            $base .= $key.$value;
        }

        return strtoupper(hash_hmac('sha256', $base, $app->partner_key));
    }

    private function commonParams(MarketplaceApp $app): array
    {
        return [
            'app_key' => $app->partner_id,
            'timestamp' => (string) (now()->getTimestamp() * 1000),
            'sign_method' => 'sha256',
        ];
    }

    private function tokenCall(MarketplaceApp $app, string $path, array $params): array
    {
        $params = $this->commonParams($app) + $params;
        $params['sign'] = $this->sign($app, $path, $params);

        $response = Http::timeout(20)->acceptJson()->asForm()
            ->post(rtrim((string) config('services.lazada.auth_host'), '/').'/rest'.$path, $params);

        $data = $response->json() ?? [];
        $this->throwOnError($data, $response->status());
        if (empty($data['access_token']) || empty($data['refresh_token'])) {
            throw new RuntimeException('Lazada returned no token (HTTP '.$response->status().').');
        }

        return $data;
    }

    private function throwOnError(array $data, ?int $status = null): void
    {
        if (isset($data['code']) && (string) $data['code'] !== '0') {
            throw new RuntimeException(trim($data['code'].': '.($data['message'] ?? ''), ': ').($status ? " (HTTP {$status})" : ''));
        }
    }
}
