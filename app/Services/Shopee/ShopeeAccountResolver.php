<?php

namespace App\Services\Shopee;

use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeSellerAccount;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Picks the Shopee credentials for a call — this app's own token (Shopee
 * Access Token page) first, n8n's shopee_tokens as the fallback while both
 * run side by side (same idea as LazadaAccountResolver):
 *
 *  - forShop(): the shop's linked MarketplaceToken while it is usable, else
 *    the shop's n8n account (shopee_seller_account_id = Shopee shop_id).
 *  - any(): calls that aren't about one shop (categories, brands,
 *    attributes, category recommendation) — any usable live own token, else
 *    the first n8n account.
 *  - linkShops(): links Shopee shops to live own tokens by shop_id.
 *
 * Only tokens of the "live" environment are picked automatically; a test
 * (sandbox) token is used only when chosen for a shop by hand.
 */
class ShopeeAccountResolver
{
    public const PLATFORM_CODE = 'shopee';

    public const LIVE = 'live';

    public static function forShop(SalesPlatformShop $shop): ?ShopeeCredentials
    {
        $token = $shop->marketplace_token_id
            ? MarketplaceToken::with('app')->where('platform', 'shopee')->find($shop->marketplace_token_id)
            : null;

        if ($token && self::usable($token)) {
            return ShopeeCredentials::fromToken($token);
        }

        if ($shop->shopee_seller_account_id) {
            try {
                $account = ShopeeSellerAccount::find($shop->shopee_seller_account_id);
                if ($account) {
                    return ShopeeCredentials::fromSellerAccount($account);
                }
            } catch (\Throwable $e) {
                if (! $token) {
                    throw $e;
                }
                Log::warning('Shopee n8n fallback unavailable', ['shop_id' => $shop->id, 'error' => $e->getMessage()]);
            }
        }

        if ($token) {
            throw new RuntimeException("The Shopee token of shop '{$shop->name}' can't be used ({$token->status}"
                .($token->access_token_expires_at?->isPast() ? ', access token expired' : '')
                .') — refresh it or connect the shop again on the Shopee Access Token page.');
        }

        return null;
    }

    public static function any(): ?ShopeeCredentials
    {
        $token = self::usableTokens()
            ->whereHas('app', fn ($q) => $q->where('environment', self::LIVE))
            ->orderBy('id')
            ->first();
        if ($token) {
            return ShopeeCredentials::fromToken($token);
        }

        try {
            $account = ShopeeSellerAccount::first();
        } catch (\Throwable $e) {
            Log::warning('Shopee n8n fallback unavailable', ['error' => $e->getMessage()]);

            return null;
        }

        return $account ? ShopeeCredentials::fromSellerAccount($account) : null;
    }

    /** @return Builder<MarketplaceToken> */
    public static function usableTokens(): Builder
    {
        return MarketplaceToken::with('app')
            ->where('platform', 'shopee')
            ->where('status', MarketplaceToken::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('access_token_expires_at')->orWhere('access_token_expires_at', '>', now()))
            ->whereHas('app');
    }

    public static function usable(MarketplaceToken $token): bool
    {
        return $token->platform === 'shopee'
            && $token->status === MarketplaceToken::STATUS_ACTIVE
            && ($token->access_token_expires_at === null || $token->access_token_expires_at->isFuture())
            && $token->app !== null
            && (string) $token->access_token !== '';
    }

    /** Shops on the Shopee platform. */
    public static function shopeeShops(): Builder
    {
        return SalesPlatformShop::query()->whereHas('platform', fn ($q) => $q->where('code', self::PLATFORM_CODE));
    }

    /** @return Collection<int, MarketplaceToken> */
    public static function liveTokens()
    {
        return MarketplaceToken::where('platform', 'shopee')
            ->whereHas('app', fn ($q) => $q->where('environment', self::LIVE))
            ->orderBy('id')
            ->get(['id', 'shop_id', 'shop_name', 'marketplace_app_id']);
    }

    /**
     * Links every Shopee shop without an own token to the live token of the
     * same Shopee shop — matched by the n8n account id (which is the Shopee
     * shop_id), by the shop code "shop_{shop_id}" ("Sync from Shopee"), or
     * else by shop name when exactly one token and one shop share it.
     * Returns token id => our shop id.
     *
     * @return array<int, int>
     */
    public static function linkShops(): array
    {
        $tokens = self::liveTokens()->keyBy(fn ($t) => (string) $t->shop_id);
        if ($tokens->isEmpty()) {
            return [];
        }

        $shops = self::shopeeShops()->whereNull('marketplace_token_id')->get();
        if ($shops->isEmpty()) {
            return [];
        }

        $tokensByName = $tokens->groupBy(fn ($t) => self::nameKey($t->shop_name));
        $shopsByName = $shops->groupBy(fn ($s) => self::nameKey($s->name));
        $taken = SalesPlatformShop::whereNotNull('marketplace_token_id')->pluck('marketplace_token_id')->flip()->all();

        $linked = [];
        foreach ($shops as $shop) {
            $codeShopId = str_starts_with((string) $shop->code, 'shop_') ? substr((string) $shop->code, 5) : null;
            $nameKey = self::nameKey($shop->name);
            $token = ($shop->shopee_seller_account_id ? $tokens->get((string) $shop->shopee_seller_account_id) : null)
                ?? ($codeShopId !== null ? $tokens->get($codeShopId) : null)
                ?? ($nameKey !== '' && ($tokensByName[$nameKey] ?? collect())->count() === 1 && $shopsByName[$nameKey]->count() === 1
                    ? $tokensByName[$nameKey]->first()
                    : null);

            if ($token && ! isset($taken[$token->id])) {
                $shop->marketplace_token_id = $token->id;
                $shop->save();
                $taken[$token->id] = true;
                $linked[$token->id] = $shop->id;
            }
        }

        return $linked;
    }

    /** "Pumpkin Tools" / "pumpkintools" → "pumpkintools" */
    private static function nameKey(?string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', (string) $name));
    }
}
