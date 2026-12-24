<?php

namespace App\Services\Catalog;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WorkGridView;
use App\Services\Marketplace\Listings\ListingBindingStatus;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * The rows of an E-Commerce work grid (WorkGridView::is_ecommerce): the marketplace listings, on
 * the shops the user can access, whose binding to PIM is complete — the ✓ of ค้นหารายการสินค้า
 * มาร์เกตเพลส (ListingBindingStatus): linked to a PIM product, its category and brand bound. One
 * row per listing.
 *
 * Work status per listing (work_grid_listing_statuses): set by hand, else done — every row's
 * binding is complete (the three checks above), which is what the grid's work is.
 */
class WorkGridListings
{
    /** @var array<int, list<int>> by user id (0: every shop) */
    private array $completeCache = [];

    /**
     * The listings with a complete binding, on the shops the user can access (null: every shop —
     * WorkGridCompletions' record, the same for everyone).
     *
     * @return list<int>
     */
    public function completeListingIds(?User $user): array
    {
        $key = $user?->id ?? 0;
        if (isset($this->completeCache[$key])) {
            return $this->completeCache[$key];
        }

        $shops = SalesPlatformShop::with('platform:id,name')
            ->get(['id', 'name', 'sales_platform_id', 'lazada_seller_account_id', 'shopee_seller_account_id', 'tiktok_seller_account_id', 'marketplace_token_id', 'marketplace_shop_id'])
            ->filter(fn (SalesPlatformShop $shop) => MarketplaceListingFetcherResolver::platformKey($shop) !== null && ($user === null || $user->canAccessShop($shop)))
            ->keyBy('id');
        if ($shops->isEmpty()) {
            return $this->completeCache[$key] = [];
        }

        // only what can be complete: linked to PIM, and with the item's detail (its category /
        // brand) unless WooCommerce, where the product link is all that counts
        $listings = MarketplaceListing::query()
            ->whereIn('sales_platform_shop_id', $shops->keys())
            ->where(fn ($q) => $q->whereNotNull('product_id')->orWhereHas('components'))
            ->where(fn ($q) => $q->where('platform', 'woocommerce')
                ->orWhereExists(fn ($e) => $e->from('marketplace_listing_details as d')
                    ->whereColumn('d.sales_platform_shop_id', 'marketplace_listings.sales_platform_shop_id')
                    ->whereColumn('d.item_id', 'marketplace_listings.item_id')))
            ->get(['id', 'sales_platform_shop_id', 'platform', 'item_id', 'product_id']);

        $details = MarketplaceListingDetail::query()
            ->whereIn('sales_platform_shop_id', $listings->pluck('sales_platform_shop_id')->unique()->values())
            ->whereIn('item_id', $listings->pluck('item_id')->unique()->values())
            ->get(['sales_platform_shop_id', 'item_id', 'brand_id', 'brand_name', 'category_id'])
            ->keyBy(fn (MarketplaceListingDetail $d) => $d->sales_platform_shop_id.':'.$d->item_id);

        $entries = $listings->map(fn (MarketplaceListing $l) => [
            'listing' => $l,
            'platform' => MarketplaceListingFetcherResolver::platformKey($shops->get($l->sales_platform_shop_id)) ?? (string) $l->platform,
            'detail' => $details->get($l->sales_platform_shop_id.':'.$l->item_id),
        ])->values()->all();

        $status = app(ListingBindingStatus::class)->forListings($entries);

        return $this->completeCache[$key] = array_values(array_map('intval', array_keys(array_filter(
            $status,
            fn (array $s) => $s['state'] === ListingBindingStatus::COMPLETE,
        ))));
    }

    /**
     * What each of the grid's listings has of what a push needs (EcommerceReadiness, for the
     * "ส่งอัปเดต" reasons), for all of them at once; the worked-out status is done for every one
     * (the rows are the listings whose binding is complete).
     *
     * @param  list<int>  $listingIds
     * @return array<int, array<string, mixed>> by listing id
     */
    public function readiness(WorkGridView $view, array $listingIds): array
    {
        $listings = DB::table('marketplace_listings')->whereIn('id', $listingIds === [] ? [0] : $listingIds)
            ->get(['id', 'product_id', 'platform', 'sales_platform_shop_id', 'item_id']);

        return array_map(
            fn (array $ready) => ['status' => 'done'] + $ready,
            app(EcommerceReadiness::class)->forListings($listings, $view->columnIds()),
        );
    }

    /**
     * The grid's listings (the keys of $readiness) with their PIM product and `work_status` — set
     * by hand, else done (readiness()) — narrowed by $search (PIM SKU, seller SKU,
     * item / model id, listing name or PIM product name), $platform and $shopId.
     *
     * @param  array<int, array{status: string}>  $readiness  by listing id
     * @param  string|null  $platform  lazada / shopee / tiktok / woocommerce; null: all
     * @param  int|null  $shopId  a sales_platform_shops.id; null: all
     * @param  \Closure|null  $narrow  the column header filters (WorkGridColumnQuery) — on `marketplace_listings as l` / `products as p`
     */
    public function rows(WorkGridView $view, array $readiness, string $search = '', ?string $platform = null, ?int $shopId = null, ?\Closure $narrow = null): Builder
    {
        $ids = array_keys($readiness);
        // the worked-out statuses, joined in as a two-column list
        $auto = DB::query()->selectRaw('unnest(?::bigint[]) as id, unnest(?::text[]) as status', [
            '{'.implode(',', $ids ?: [0]).'}',
            '{'.implode(',', array_map(fn ($r) => $r['status'], $readiness) ?: ['not_started']).'}',
        ]);

        $query = DB::table('marketplace_listings as l')
            ->joinSub($auto, 'a', 'a.id', '=', 'l.id')
            ->leftJoin('products as p', 'p.id', '=', 'l.product_id')
            // the item's category / brand on the platform (fetched with its details; one row per shop + item)
            ->leftJoin('marketplace_listing_details as d', fn ($j) => $j->on('d.sales_platform_shop_id', '=', 'l.sales_platform_shop_id')->on('d.item_id', '=', 'l.item_id'))
            ->leftJoin('work_grid_listing_statuses as wls', fn ($j) => $j->on('wls.marketplace_listing_id', '=', 'l.id')->where('wls.work_grid_view_id', $view->id))
            ->when($platform !== null, fn ($q) => $q->where('l.platform', $platform))
            ->when($shopId !== null, fn ($q) => $q->where('l.sales_platform_shop_id', $shopId))
            ->where(fn ($q) => $q->whereNull('p.id')->orWhere('p.status', '!=', 'delete'))
            ->select('l.id', 'l.product_id', 'l.sales_platform_shop_id', 'l.platform', 'l.item_id', 'l.variant_id', 'l.seller_sku', 'l.name as listing_name', 'l.image_url', 'l.status as listing_status', 'l.is_active')
            ->selectRaw('p.sku as sku')
            ->selectRaw('d.category_name as category_name, d.brand_name as brand_name')
            ->selectRaw('wls.status as manual_status')
            ->selectRaw('coalesce(wls.status, a.status) as work_status');

        $search = trim($search);
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('p.sku', 'ilike', $like)
                ->orWhere('l.seller_sku', 'ilike', $like)
                ->orWhere('l.item_id', 'ilike', $like)
                ->orWhere('l.variant_id', 'ilike', $like)
                ->orWhere('l.name', 'ilike', $like)
                ->orWhereExists(fn ($e) => $e->from('marketplace_listing_components as c')
                    ->join('products as cp', 'cp.id', '=', 'c.product_id')
                    ->whereColumn('c.marketplace_listing_id', 'l.id')
                    ->where('cp.sku', 'ilike', $like))
                ->orWhereExists(fn ($e) => $e->from('product_values as pv')
                    ->join('attributes as a', 'a.id', '=', 'pv.attribute_id')
                    ->whereColumn('pv.product_id', 'l.product_id')
                    ->where('a.code', 'pname')
                    ->where('pv.value', 'ilike', $like)));
        }
        if ($narrow) {
            $narrow($query);
        }

        return $query;
    }

    /**
     * @param  array<int, array{status: string}>  $readiness  by listing id
     * @return array{all: int, not_started: int, in_progress: int, done: int}
     */
    public function counts(WorkGridView $view, array $readiness, string $search = '', ?string $platform = null, ?int $shopId = null, ?\Closure $narrow = null): array
    {
        $byStatus = DB::query()->fromSub($this->rows($view, $readiness, $search, $platform, $shopId, $narrow), 'r')
            ->select('work_status', DB::raw('count(*) as n'))
            ->groupBy('work_status')
            ->pluck('n', 'work_status');

        $counts = ['all' => (int) $byStatus->sum()];
        foreach (WorkGridView::STATUSES as $status) {
            $counts[$status] = (int) ($byStatus[$status] ?? 0);
        }

        return $counts;
    }

    /**
     * How many of the grid's rows (searched, any status) are on each platform, for the platform filter.
     *
     * @param  array<int, array{status: string}>  $readiness  by listing id
     * @return array<string, int>
     */
    public function platformCounts(WorkGridView $view, array $readiness, string $search = '', ?\Closure $narrow = null): array
    {
        return DB::query()->fromSub($this->rows($view, $readiness, $search, null, null, $narrow), 'r')
            ->select('platform', DB::raw('count(*) as n'))
            ->groupBy('platform')
            ->pluck('n', 'platform')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * How many of the grid's rows (searched, any status, on $platform) are on each shop, for the shop filter.
     *
     * @param  array<int, array{status: string}>  $readiness  by listing id
     * @return array<int, int> shop id => rows
     */
    public function shopCounts(WorkGridView $view, array $readiness, string $search = '', ?string $platform = null, ?\Closure $narrow = null): array
    {
        return DB::query()->fromSub($this->rows($view, $readiness, $search, $platform, null, $narrow), 'r')
            ->select('sales_platform_shop_id', DB::raw('count(*) as n'))
            ->groupBy('sales_platform_shop_id')
            ->pluck('n', 'sales_platform_shop_id')
            ->map(fn ($n) => (int) $n)
            ->all();
    }

    /**
     * The SKUs of each bundle listing's PIM products ("A × 2, B"), for the SKU column.
     *
     * @param  list<int>  $listingIds
     * @return array<int, string>
     */
    public function bundleSkus(array $listingIds): array
    {
        return DB::table('marketplace_listing_components as c')
            ->join('products as p', 'p.id', '=', 'c.product_id')
            ->whereIn('c.marketplace_listing_id', $listingIds === [] ? [0] : $listingIds)
            ->orderBy('c.marketplace_listing_id')
            ->orderBy('c.id')
            ->get(['c.marketplace_listing_id', 'p.sku', 'c.quantity'])
            ->groupBy('marketplace_listing_id')
            ->map(fn ($rows) => $rows->map(fn ($r) => $r->sku.((int) $r->quantity > 1 ? ' × '.$r->quantity : ''))->implode(', '))
            ->all();
    }
}
