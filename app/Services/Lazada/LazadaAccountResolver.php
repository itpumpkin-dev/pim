<?php

namespace App\Services\Lazada;

use App\Models\LazadaSellerAccount;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Picks the Lazada credentials for a call — this app's own token (Lazada
 * Access Token page) first, n8n's lazada_tokens as the fallback while both
 * run side by side:
 *
 *  - forShop(): the shop's linked MarketplaceToken
 *    (sales_platform_shops.marketplace_token_id) while it is usable, else the
 *    shop's n8n account (lazada_seller_account_id).
 *  - any(): calls that aren't about one shop (category tree, brands,
 *    attributes, category suggestion) — any usable own token, else the first
 *    active n8n account.
 *  - linkShops(): links Lazada shops to own tokens by seller_id.
 */
class LazadaAccountResolver
{
    public const PLATFORM_CODE = 'lazada';

    public static function forShop(SalesPlatformShop $shop): ?LazadaCredentials
    {
        $token = $shop->marketplace_token_id
            ? MarketplaceToken::with('app')->where('platform', 'lazada')->find($shop->marketplace_token_id)
            : null;

        if ($token && self::usable($token)) {
            return LazadaCredentials::fromToken($token);
        }

        if ($shop->lazada_seller_account_id) {
            try {
                $account = LazadaSellerAccount::find($shop->lazada_seller_account_id);
                if ($account) {
                    return LazadaCredentials::fromSellerAccount($account);
                }
            } catch (\Throwable $e) {
                // n8n unreachable: report the own token's problem instead, if there is one
                if (! $token) {
                    throw $e;
                }
                Log::warning('Lazada n8n fallback unavailable', ['shop_id' => $shop->id, 'error' => $e->getMessage()]);
            }
        }

        if ($token) {
            throw new RuntimeException("The Lazada token of shop '{$shop->name}' can't be used ({$token->status}"
                .($token->access_token_expires_at?->isPast() ? ', access token expired' : '')
                .') — refresh it or connect the shop again on the Lazada Access Token page.');
        }

        return null;
    }

    public static function any(): ?LazadaCredentials
    {
        $token = self::usableTokens()
            ->orderByRaw("CASE WHEN UPPER(region) = 'TH' THEN 0 ELSE 1 END")
            ->orderBy('id')
            ->first();
        if ($token) {
            return LazadaCredentials::fromToken($token);
        }

        try {
            $account = LazadaSellerAccount::active()->first();
        } catch (\Throwable $e) {
            Log::warning('Lazada n8n fallback unavailable', ['error' => $e->getMessage()]);

            return null;
        }

        return $account ? LazadaCredentials::fromSellerAccount($account) : null;
    }

    /** @return Builder<MarketplaceToken> */
    public static function usableTokens(): Builder
    {
        return MarketplaceToken::with('app')
            ->where('platform', 'lazada')
            ->where('status', MarketplaceToken::STATUS_ACTIVE)
            ->where(fn ($q) => $q->whereNull('access_token_expires_at')->orWhere('access_token_expires_at', '>', now()))
            ->whereHas('app');
    }

    public static function usable(MarketplaceToken $token): bool
    {
        return $token->platform === 'lazada'
            && $token->status === MarketplaceToken::STATUS_ACTIVE
            && ($token->access_token_expires_at === null || $token->access_token_expires_at->isFuture())
            && $token->app !== null
            && (string) $token->access_token !== '';
    }

    /** "Dura Gears" / "duragears" → "duragears" */
    private static function nameKey(?string $name): string
    {
        return mb_strtolower((string) preg_replace('/\s+/u', '', (string) $name));
    }

    /** Shops on the Lazada platform (whatever they are linked to). */
    public static function lazadaShops(): Builder
    {
        return SalesPlatformShop::query()->whereHas('platform', fn ($q) => $q->where('code', self::PLATFORM_CODE));
    }

    /**
     * Links every Lazada shop that has no own token yet to the token with the
     * same seller_id — matched by the shop code "seller_{seller_id}" (what
     * "Sync shops" gives a shop), by the seller_id of the shop's n8n
     * account, or else by shop name when exactly one token and one shop
     * share it. Returns token id => shop id for what was linked.
     *
     * @return array<int, int>
     */
    public static function linkShops(): array
    {
        $tokens = MarketplaceToken::where('platform', 'lazada')->get(['id', 'shop_id', 'shop_name'])->keyBy(fn ($t) => (string) $t->shop_id);
        if ($tokens->isEmpty()) {
            return [];
        }

        $shops = self::lazadaShops()->whereNull('marketplace_token_id')->get();
        if ($shops->isEmpty()) {
            return [];
        }

        $n8nSellerIds = [];
        $n8nIds = $shops->pluck('lazada_seller_account_id')->filter()->unique()->values()->all();
        if ($n8nIds !== []) {
            try {
                $n8nSellerIds = LazadaSellerAccount::whereIn('id', $n8nIds)->pluck('seller_id', 'id')->all();
            } catch (\Throwable $e) {
                Log::warning('Lazada shop linking: n8n unreachable, matching by shop code only', ['error' => $e->getMessage()]);
            }
        }

        // last resort: the same shop name (case / spaces ignored) on exactly one token and one shop
        $tokensByName = $tokens->groupBy(fn ($t) => self::nameKey($t->shop_name));
        $shopsByName = $shops->groupBy(fn ($s) => self::nameKey($s->name));

        $taken = SalesPlatformShop::whereNotNull('marketplace_token_id')->pluck('marketplace_token_id')->flip()->all();
        $linked = [];
        foreach ($shops as $shop) {
            $sellerId = str_starts_with((string) $shop->code, 'seller_') ? substr((string) $shop->code, 7) : null;
            $nameKey = self::nameKey($shop->name);
            $token = ($sellerId !== null ? $tokens->get($sellerId) : null)
                ?? (isset($n8nSellerIds[$shop->lazada_seller_account_id]) ? $tokens->get((string) $n8nSellerIds[$shop->lazada_seller_account_id]) : null)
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
}
