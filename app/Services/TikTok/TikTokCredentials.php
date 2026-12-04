<?php

namespace App\Services\TikTok;

use App\Models\MarketplaceToken;
use App\Models\TikTokSellerAccount;
use RuntimeException;

/**
 * What TikTokClient needs to sign one shop's calls — from either source:
 *
 *  - 'pim': this app's own MarketplaceToken (TikTok Access Token page). The
 *    app_key / app_secret are its MarketplaceApp's partner_id / partner_key;
 *    the shop_cipher is the chosen shop's entry in the token's meta.shops.
 *  - 'n8n': n8n's tiktok_tokens row (TikTokSellerAccount) with the app_key /
 *    app_secret from .env — the old source, kept as the fallback.
 *
 * TikTokAccountResolver decides which one a shop / call gets.
 */
final class TikTokCredentials
{
    public const SOURCE_PIM = 'pim';

    public const SOURCE_N8N = 'n8n';

    public function __construct(
        public readonly string $appKey,
        public readonly string $appSecret,
        public readonly ?string $accessToken,
        public readonly ?string $shopCipher,
        public readonly string $baseUrl,
        public readonly string $source,
        /** MarketplaceToken id / TikTokSellerAccount id — for logs */
        public readonly int|string|null $sourceId = null,
    ) {}

    public static function fromSellerAccount(TikTokSellerAccount $account): self
    {
        // Fails here with a clear, actionable message instead of further down
        // as a cryptic "Cannot assign null to property ... of type string".
        $appKey = config('services.tiktok.app_key')
            ?: throw new RuntimeException('TIKTOK_APP_KEY is not set in .env — get it from TikTok Shop Partner Center and add it before syncing TikTok categories/products.');
        $appSecret = config('services.tiktok.app_secret')
            ?: throw new RuntimeException('TIKTOK_APP_SECRET is not set in .env — get it from TikTok Shop Partner Center and add it before syncing TikTok categories/products.');

        return new self(
            appKey: (string) $appKey,
            appSecret: (string) $appSecret,
            accessToken: $account->access_token,
            shopCipher: $account->shops_cipher,
            baseUrl: (string) config('services.tiktok.base_url'),
            source: self::SOURCE_N8N,
            sourceId: $account->id,
        );
    }

    /** $shopId: which of the token's shops (meta.shops[].id); null = its first shop. */
    public static function fromToken(MarketplaceToken $token, ?string $shopId = null): self
    {
        $app = $token->app;

        return new self(
            appKey: (string) $app?->partner_id,
            appSecret: (string) $app?->partner_key,
            accessToken: $token->access_token,
            shopCipher: self::shopOf($token, $shopId)['cipher'] ?? null,
            baseUrl: (string) config('services.tiktok.base_url'),
            source: self::SOURCE_PIM,
            sourceId: $token->id,
        );
    }

    /** @return array{id?: string, name?: ?string, region?: ?string, code?: ?string, cipher?: ?string}|null */
    public static function shopOf(MarketplaceToken $token, ?string $shopId): ?array
    {
        $shops = array_values(array_filter((array) ($token->meta['shops'] ?? []), 'is_array'));
        if ($shopId === null || $shopId === '') {
            return $shops[0] ?? null;
        }

        foreach ($shops as $shop) {
            if ((string) ($shop['id'] ?? '') === $shopId) {
                return $shop;
            }
        }

        return null;
    }
}
