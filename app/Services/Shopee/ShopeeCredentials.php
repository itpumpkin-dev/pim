<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceToken;
use App\Models\ShopeeSellerAccount;

/**
 * What ShopeeClient needs to sign one shop's calls — from either source:
 *
 *  - 'pim': this app's own MarketplaceToken (Shopee Access Token page). The
 *    partner_id / partner_key are its MarketplaceApp's; the API host follows
 *    the app's environment (live / test).
 *  - 'n8n': n8n's shopee_tokens row (ShopeeSellerAccount), the old source,
 *    kept as the fallback until n8n is switched off.
 *
 * ShopeeAccountResolver decides which one a shop / call gets.
 */
final class ShopeeCredentials
{
    public const SOURCE_PIM = 'pim';

    public const SOURCE_N8N = 'n8n';

    public function __construct(
        public readonly string $partnerId,
        public readonly string $partnerKey,
        public readonly ?string $accessToken,
        public readonly string $shopId,
        public readonly string $baseUrl,
        public readonly string $source,
        /** MarketplaceToken id / n8n shop_id — for logs */
        public readonly int|string|null $sourceId = null,
    ) {}

    public static function fromSellerAccount(ShopeeSellerAccount $account): self
    {
        return new self(
            partnerId: (string) $account->partner_id,
            partnerKey: (string) $account->partner_key,
            accessToken: $account->access_token,
            shopId: (string) $account->shop_id,
            baseUrl: (string) config('services.shopee.base_url'),
            source: self::SOURCE_N8N,
            sourceId: $account->shop_id,
        );
    }

    public static function fromToken(MarketplaceToken $token): self
    {
        $app = $token->app;

        return new self(
            partnerId: (string) $app?->partner_id,
            partnerKey: (string) $app?->partner_key,
            accessToken: $token->access_token,
            shopId: (string) $token->shop_id,
            baseUrl: $app ? ShopeeAuthService::host($app) : (string) config('services.shopee.base_url'),
            source: self::SOURCE_PIM,
            sourceId: $token->id,
        );
    }
}
