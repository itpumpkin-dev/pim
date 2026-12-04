<?php

namespace App\Services\TikTok;

use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Models\TikTokSellerAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Picks the TikTok credentials for a call — this app's own token (TikTok
 * Access Token page) first, n8n's tiktok_tokens as the fallback while both
 * run side by side (same idea as LazadaAccountResolver):
 *
 *  - forShop(): the shop's linked MarketplaceToken + TikTok shop
 *    (marketplace_token_id + marketplace_shop_id → that shop's cipher) while
 *    usable, else the shop's n8n account (tiktok_seller_account_id).
 *  - any(): calls that aren't about one shop (categories, brands,
 *    attributes, recommended category) — any usable own token's first shop
 *    (TH first), else the first n8n account.
 *  - linkShops(): links TikTok shops to own token shops.
 */
class TikTokAccountResolver
{
    public const PLATFORM_CODE = 'tiktok';

    public static function forShop(SalesPlatformShop $shop): ?TikTokCredentials
    {
        $token = $shop->marketplace_token_id
            ? MarketplaceToken::with('app')->where('platform', 'tiktok')->find($shop->marketplace_token_id)
            : null;
        $tokenShopId = $shop->marketplace_shop_id ?: null;

        if ($token && self::usable($token) && (TikTokCredentials::shopOf($token, $tokenShopId)['cipher'] ?? null)) {
            return TikTokCredentials::fromToken($token, $tokenShopId);
        }

        if ($shop->tiktok_seller_account_id) {
            try {
                $account = TikTokSellerAccount::find($shop->tiktok_seller_account_id);
                if ($account) {
                    return TikTokCredentials::fromSellerAccount($account);
                }
            } catch (\Throwable $e) {
                if (! $token) {
                    throw $e;
                }
                Log::warning('TikTok n8n fallback unavailable', ['shop_id' => $shop->id, 'error' => $e->getMessage()]);
            }
        }

        if ($token) {
            throw new RuntimeException("The TikTok token of shop '{$shop->name}' can't be used (".self::problem($token, $tokenShopId)
                .') — refresh it or connect the seller again on the TikTok Access Token page.');
        }

        return null;
    }

    public static function any(): ?TikTokCredentials
    {
        $tokens = self::usableTokens()->orderBy('id')->get()
            ->filter(fn (MarketplaceToken $t) => TikTokCredentials::shopOf($t, null)['cipher'] ?? null);
        $token = $tokens->first(fn (MarketplaceToken $t) => strtoupper((string) (TikTokCredentials::shopOf($t, null)['region'] ?? $t->region)) === 'TH')
            ?? $tokens->first();
        if ($token) {
            return TikTokCredentials::fromToken($token);
        }

        try {
            $account = TikTokSellerAccount::first();
        } catch (\Throwable $e) {
            Log::warning('TikTok n8n fallback unavailable', ['error' => $e->getMessage()]);

            return null;
        }

        return $account ? TikTokCredentials::fromSellerAccount($account) : null;
    }

    /** @return Builder<MarketplaceToken> */
    public static function usableTokens(): Builder
    {
        return MarketplaceToken::with('app')
            ->where('platform', 'tiktok')
            ->where('status', MarketplaceToken::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('access_token_expires_at')->orWhere('access_token_expires_at', '>', now()))
            ->whereHas('app');
    }

    public static function usable(MarketplaceToken $token): bool
    {
        return $token->platform === 'tiktok'
            && $token->status === MarketplaceToken::STATUS_ACTIVE
            && ($token->access_token_expires_at === null || $token->access_token_expires_at->isFuture())
            && $token->app !== null
            && (string) $token->access_token !== '';
    }

    /** Why a linked token / shop can't be used: refresh_failed / expired / shop_missing / unusable. */
    public static function problem(MarketplaceToken $token, ?string $tokenShopId): string
    {
        if ($token->status !== MarketplaceToken::STATUS_ACTIVE) {
            return $token->status;
        }
        if ($token->access_token_expires_at?->isPast()) {
            return MarketplaceToken::STATUS_EXPIRED;
        }
        if (! (TikTokCredentials::shopOf($token, $tokenShopId)['cipher'] ?? null)) {
            return 'shop_missing';
        }

        return 'unusable';
    }

    /** Shops on the TikTok platform. */
    public static function tiktokShops(): Builder
    {
        return SalesPlatformShop::query()->whereHas('platform', fn ($q) => $q->where('code', self::PLATFORM_CODE));
    }

    /**
     * Every (token, TikTok shop) pair of the own tokens.
     *
     * @return list<array{token: MarketplaceToken, shop: array}>
     */
    public static function tokenShops(): array
    {
        $pairs = [];
        foreach (MarketplaceToken::where('platform', 'tiktok')->orderBy('id')->get() as $token) {
            foreach ((array) ($token->meta['shops'] ?? []) as $shop) {
                if (is_array($shop) && (string) ($shop['id'] ?? '') !== '') {
                    $pairs[] = ['token' => $token, 'shop' => $shop];
                }
            }
        }

        return $pairs;
    }

    /**
     * Links every TikTok shop without an own token to the token shop that is
     * the same shop — matched by the TikTok shop code (our code is
     * "shop_{code}", what "Sync from TikTok" gives a shop), by the shops_code
     * of the shop's n8n account, or else by shop name when exactly one token
     * shop and one of our shops share it. Returns "tokenId:shopId" => our shop id.
     *
     * @return array<string, int>
     */
    public static function linkShops(): array
    {
        $pairs = self::tokenShops();
        if ($pairs === []) {
            return [];
        }

        $shops = self::tiktokShops()->whereNull('marketplace_token_id')->get();
        if ($shops->isEmpty()) {
            return [];
        }

        $n8nCodes = [];
        $n8nIds = $shops->pluck('tiktok_seller_account_id')->filter()->unique()->values()->all();
        if ($n8nIds !== []) {
            try {
                $n8nCodes = TikTokSellerAccount::whereIn('id', $n8nIds)->pluck('shops_code', 'id')->all();
            } catch (\Throwable $e) {
                Log::warning('TikTok shop linking: n8n unreachable, matching by shop code and name only', ['error' => $e->getMessage()]);
            }
        }

        $byCode = [];
        $byName = [];
        foreach ($pairs as $pair) {
            if (! empty($pair['shop']['code'])) {
                $byCode[strtoupper((string) $pair['shop']['code'])] = $pair;
            }
            foreach (array_unique(array_filter([self::nameKey($pair['shop']['name'] ?? null), self::nameKey($pair['token']->shop_name)])) as $key) {
                $byName[$key][] = $pair;
            }
        }
        $shopsByName = $shops->groupBy(fn ($s) => self::nameKey($s->name));

        $taken = [];
        foreach (SalesPlatformShop::whereNotNull('marketplace_token_id')->get(['marketplace_token_id', 'marketplace_shop_id']) as $s) {
            $taken[$s->marketplace_token_id.':'.$s->marketplace_shop_id] = true;
        }

        $linked = [];
        foreach ($shops as $shop) {
            $code = str_starts_with((string) $shop->code, 'shop_') ? strtoupper(substr((string) $shop->code, 5)) : null;
            $n8nCode = isset($n8nCodes[$shop->tiktok_seller_account_id]) ? strtoupper((string) $n8nCodes[$shop->tiktok_seller_account_id]) : null;
            $nameKey = self::nameKey($shop->name);

            $pair = ($code !== null ? $byCode[$code] ?? null : null)
                ?? ($n8nCode ? $byCode[$n8nCode] ?? null : null)
                ?? ($nameKey !== '' && count($byName[$nameKey] ?? []) === 1 && $shopsByName[$nameKey]->count() === 1 ? $byName[$nameKey][0] : null);
            if (! $pair) {
                continue;
            }

            $key = $pair['token']->id.':'.$pair['shop']['id'];
            if (isset($taken[$key])) {
                continue;
            }

            $shop->marketplace_token_id = $pair['token']->id;
            $shop->marketplace_shop_id = (string) $pair['shop']['id'];
            $shop->save();
            $taken[$key] = true;
            $linked[$key] = $shop->id;
        }

        return $linked;
    }

    /** "Pumpkin Tools" / "pumpkintools" → "pumpkintools" */
    private static function nameKey(?string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', (string) $name));
    }
}
