<?php

namespace App\Http\Controllers\Catalog\Concerns;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingSyncRun;
use App\Models\SalesPlatformShop;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * The marketplace shops a user may see on the Product Matching / listing sync / sync history
 * pages (a shop whose platform has a listing fetcher, and that the user can access), with their
 * listing counts and last sync run.
 */
trait ListsMarketplaceListingShops
{
    protected const PLATFORM_ORDER = ['lazada', 'shopee', 'tiktok', 'woocommerce'];

    protected const PLATFORM_LABEL = ['lazada' => 'Lazada', 'shopee' => 'Shopee', 'tiktok' => 'TikTok', 'woocommerce' => 'WooCommerce'];

    /**
     * @return Collection<int, SalesPlatformShop>
     */
    protected function accessibleShops(Request $request): Collection
    {
        $user = $request->user();

        return SalesPlatformShop::with('platform:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'sales_platform_id', 'lazada_seller_account_id', 'shopee_seller_account_id', 'tiktok_seller_account_id', 'marketplace_token_id', 'marketplace_shop_id'])
            ->filter(fn (SalesPlatformShop $shop) => MarketplaceListingFetcherResolver::platformKey($shop) !== null
                && $user?->canAccessShop($shop))
            ->sortBy(fn (SalesPlatformShop $shop) => [
                array_search(MarketplaceListingFetcherResolver::platformKey($shop), self::PLATFORM_ORDER, true),
                mb_strtolower((string) $shop->name),
            ])
            ->values();
    }

    /**
     * One row per shop: platform, listing counts, last sync (time and run).
     *
     * @param  Collection<int, SalesPlatformShop>  $shops
     * @return Collection<int, array<string, mixed>>
     */
    protected function shopRows(Collection $shops): Collection
    {
        $ids = $shops->pluck('id');

        $stats = MarketplaceListing::query()
            ->whereIn('sales_platform_shop_id', $ids)
            ->groupBy('sales_platform_shop_id')
            ->selectRaw('sales_platform_shop_id,
                count(*) as listing_count,
                sum(case when product_id is not null or exists (select 1 from marketplace_listing_components c where c.marketplace_listing_id = marketplace_listings.id) then 1 else 0 end) as matched_count,
                sum(case when ignored_at is not null then 1 else 0 end) as ignored_count,
                sum(case when is_active then 1 else 0 end) as active_count,
                max(last_synced_at) as last_synced_at')
            ->get()
            ->keyBy('sales_platform_shop_id');

        $lastRuns = MarketplaceListingSyncRun::query()
            ->whereIn('id', MarketplaceListingSyncRun::query()
                ->whereIn('sales_platform_shop_id', $ids)
                ->groupBy('sales_platform_shop_id')
                ->selectRaw('max(id)'))
            ->get()
            ->keyBy('sales_platform_shop_id');

        return $shops->map(function (SalesPlatformShop $shop) use ($stats, $lastRuns) {
            $s = $stats->get($shop->id);
            $run = $lastRuns->get($shop->id);
            $platform = MarketplaceListingFetcherResolver::platformKey($shop);

            return [
                'id' => $shop->id,
                'name' => $shop->name,
                'platform' => $platform,
                'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
                'listing_count' => (int) ($s->listing_count ?? 0),
                'matched_count' => (int) ($s->matched_count ?? 0),
                'ignored_count' => (int) ($s->ignored_count ?? 0),
                'active_count' => (int) ($s->active_count ?? 0),
                'last_synced_at' => $s?->last_synced_at,
                'last_run' => $run ? $this->runPayload($run) : null,
            ];
        })->values();
    }

    /** the platforms that have at least one of these shops, in PLATFORM_ORDER */
    protected function platformOptions(Collection $shopRows): array
    {
        return collect(self::PLATFORM_ORDER)
            ->filter(fn (string $platform) => $shopRows->contains('platform', $platform))
            ->map(fn (string $platform) => ['value' => $platform, 'label' => self::PLATFORM_LABEL[$platform]])
            ->values()
            ->all();
    }

    protected function runPayload(MarketplaceListingSyncRun $run): array
    {
        return [
            'id' => $run->id,
            'trigger' => $run->trigger,
            'status' => $run->status,
            'started_at' => $run->started_at,
            'finished_at' => $run->finished_at,
            'duration_ms' => $run->duration_ms,
            'stats' => $run->stats,
            'error' => $run->error,
        ];
    }
}
