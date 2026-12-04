<?php

namespace App\Services\Lazada;

use App\Models\LazadaSellerAccount;
use App\Models\MarketplaceToken;

/**
 * What LazadaClient needs to sign one seller's calls — from either source:
 *
 *  - 'pim': this app's own MarketplaceToken (Lazada Access Token page; the
 *    app_key / app_secret are its MarketplaceApp's partner_id / partner_key,
 *    the API host follows the seller's country).
 *  - 'n8n': n8n's lazada_tokens row (LazadaSellerAccount), the old source,
 *    kept as the fallback until n8n is switched off.
 *
 * LazadaAccountResolver decides which one a shop / call gets.
 */
final class LazadaCredentials
{
    public const SOURCE_PIM = 'pim';

    public const SOURCE_N8N = 'n8n';

    public function __construct(
        public readonly string $appKey,
        public readonly string $appSecret,
        public readonly ?string $accessToken,
        public readonly string $baseUrl,
        public readonly string $source,
        /** MarketplaceToken id / LazadaSellerAccount id — for logs */
        public readonly int|string|null $sourceId = null,
    ) {}

    public static function fromSellerAccount(LazadaSellerAccount $account): self
    {
        return new self(
            appKey: (string) $account->app_key,
            appSecret: (string) $account->app_secret,
            accessToken: $account->access_token,
            baseUrl: (string) config('services.lazada.base_url'),
            source: self::SOURCE_N8N,
            sourceId: $account->id,
        );
    }

    public static function fromToken(MarketplaceToken $token): self
    {
        $app = $token->app;
        $hosts = (array) config('services.lazada.api_hosts');

        return new self(
            appKey: (string) $app?->partner_id,
            appSecret: (string) $app?->partner_key,
            accessToken: $token->access_token,
            baseUrl: (string) ($hosts[strtolower((string) $token->region)] ?? config('services.lazada.base_url')),
            source: self::SOURCE_PIM,
            sourceId: $token->id,
        );
    }
}
