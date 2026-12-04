<?php

namespace App\Services\Marketplace;

use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\TikTok\TikTokAccountResolver;
use App\Services\TikTok\TikTokCredentials;
use Illuminate\Support\Collection;

/**
 * What a shop calls its marketplace with — this app's own token ('pim'),
 * n8n's account ('n8n') or nothing — and, when a linked own token isn't
 * used, why. Same rule the *AccountResolver::forShop() methods apply; shown
 * on the Sales Platforms / connection settings tables and the token health
 * page (frontend: components/catalog/shop-token-source.tsx).
 */
class ShopTokenSource
{
    /**
     * @param  Collection<int, MarketplaceToken>  $tokens  every token, keyed by id (with 'app')
     * @return array{source: 'pim'|'n8n'|null, n8n_id: int|string|null, token: ?array, problem: ?string}
     */
    public static function resolve(SalesPlatformShop $shop, Collection $tokens): array
    {
        $n8nId = $shop->lazada_seller_account_id ?: ($shop->shopee_seller_account_id ?: $shop->tiktok_seller_account_id);
        $token = $shop->marketplace_token_id ? $tokens->get($shop->marketplace_token_id) : null;

        $usable = false;
        $problem = null;
        $label = null;
        if ($token?->platform === 'tiktok') {
            $tiktokShop = TikTokCredentials::shopOf($token, $shop->marketplace_shop_id);
            $usable = TikTokAccountResolver::usable($token) && ! empty($tiktokShop['cipher']);
            $problem = $usable ? null : TikTokAccountResolver::problem($token, $shop->marketplace_shop_id);
            $label = $tiktokShop ? ($tiktokShop['name'] ?? null).($tiktokShop['code'] ?? null ? ' ('.$tiktokShop['code'].')' : '') : null;
        } elseif ($token) {
            $usable = $token->platform === 'shopee' ? ShopeeAccountResolver::usable($token) : LazadaAccountResolver::usable($token);
            if (! $usable) {
                $problem = $token->status !== MarketplaceToken::STATUS_ACTIVE
                    ? $token->status
                    : ($token->access_token_expires_at?->isPast() ? MarketplaceToken::STATUS_EXPIRED : 'unusable');
            }
        }

        return [
            'source' => $usable ? 'pim' : ($n8nId ? 'n8n' : null),
            'n8n_id' => $n8nId ?: null,
            'token' => $token ? [
                'id' => $token->id,
                'shop_name' => $label ?: $token->shop_name,
                // TikTok's seller open_id is long and meaningless to people
                'shop_id' => $token->platform === 'tiktok' ? null : $token->shop_id,
                'region' => $token->region,
            ] : null,
            'problem' => $problem,
        ];
    }
}
