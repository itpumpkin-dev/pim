<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\ListsMarketplaceListingShops;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\MarketplaceListingSyncRun;
use App\Models\Product;
use App\Services\Catalog\ProductNameColumn;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Marketplace\Listings\ListingMatchSuggester;
use App\Services\Marketplace\Listings\ListingScoreSuggester;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "จับคู่สินค้า (Product Matching)": the marketplace listings of every shop
 * the user can access (marketplace_listings, filled by
 * MarketplaceListingSyncService) in one table, narrowed by platform / shop:
 * which are linked to PIM (single product / pack / bundle), which are not
 * (with ListingMatchSuggester rule suggestions, else the stored score-based
 * ListingScoreSuggester ones), which were hidden, and which PIM products
 * aren't listed on those shops at all. The write actions live in
 * ProductMatchingActionsController; syncing and its history live in
 * MarketplaceListingSyncController.
 */
class ProductMatchingController extends Controller
{
    use ListsMarketplaceListingShops;

    private const TABS = ['matched', 'unmatched', 'suggested', 'ignored', 'not_listed'];

    /** "เฉพาะคะแนน ≥ N" filter values for score-based suggestions (0 = all) */
    private const MIN_SCORES = [0, 50, 60, 70, 80];

    public function __construct(
        private readonly ListingMatchSuggester $suggester,
    ) {}

    /** ?ids= from Marketplace Product Master's selection — every listing query is limited to these (null = no limit) */
    private ?array $onlyIds = null;

    public function index(Request $request): Response
    {
        $shopRows = $this->shopRows($this->accessibleShops($request));

        // Filters: platform narrows the shops, shop picks one of them (0 / missing = every shop)
        $platform = (string) $request->input('platform', '');
        if (! in_array($platform, self::PLATFORM_ORDER, true)) {
            $platform = '';
        }
        $scope = $platform === '' ? $shopRows : $shopRows->where('platform', $platform)->values();
        $shopId = (int) $request->input('shop_id', 0);
        if ($shopId && ! $scope->contains('id', $shopId)) {
            $shopId = 0;
        }
        if ($shopId) {
            $scope = $scope->where('id', $shopId)->values();
        }
        $shopIds = $scope->pluck('id')->all();
        $shopsById = $shopRows->keyBy('id');

        // ?ids= — listings picked on the Marketplace Product Master page: show only those (in every tab / count)
        $selection = collect(explode(',', (string) $request->input('ids', '')))->map(fn ($v) => (int) trim($v))->filter()->unique()->take(500);
        $selected = $selection->isEmpty() ? collect() : MarketplaceListing::query()
            ->whereIn('id', $selection)->whereIn('sales_platform_shop_id', $shopRows->pluck('id'))
            ->pluck('id');
        $this->onlyIds = $selected->isEmpty() ? null : $selected->all();

        $tab = in_array($request->input('tab'), self::TABS, true) ? $request->input('tab') : 'matched';
        if ($this->onlyIds && ! $request->filled('tab')) {
            $tab = MarketplaceListing::whereIn('id', $this->onlyIds)->whereIn('sales_platform_shop_id', $shopIds ?: [0])->linked()->exists() ? 'matched' : 'unmatched';
        }
        $search = trim((string) $request->input('search', ''));
        // a picked listing may be inactive — don't hide it behind the default "active only"
        $activeOnly = $request->has('active_only') ? $request->boolean('active_only') : $this->onlyIds === null;
        $minScore = (int) $request->input('min_score', 0);
        if (! in_array($minScore, self::MIN_SCORES, true)) {
            $minScore = 0;
        }
        $perPage = (int) $request->input('per_page', 25);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 25;
        }

        $filters = [
            'platform' => $platform,
            'shop_id' => $shopId ?: null,
            'tab' => $tab,
            'search' => $search,
            'active_only' => $activeOnly,
            'min_score' => $minScore,
            'per_page' => $perPage,
            'ids' => $this->onlyIds ?? [],
        ];

        // the column header filters and sort of the tab's table (TableQuery) — the tab counts stay unfiltered
        $table = $tab === 'not_listed' ? $this->notListedTable($request) : $this->listingTable($request, $shopRows);
        $filters += $table->props();

        $summary = ['matched' => 0, 'unmatched' => 0, 'suggested' => 0, 'ignored' => 0, 'not_listed' => 0];
        $rows = null;

        if ($shopIds !== []) {
            // Suggestions for the whole unmatched queue of these shops in one batched
            // pass (a few queries) — needed for the "มีคำแนะนำ" count/filter
            // anyway; the page rows below reuse it.
            $suggestions = $this->suggester->suggest(
                $this->listingQuery($shopIds, $activeOnly, '')->unlinked()->pluck('seller_sku', 'id')->all()
            );
            // rule-based suggestions take precedence; listings without one
            // get their stored score-based suggestions (phase 3A)
            $suggestions += $this->scoreSuggestions($shopIds, $activeOnly, $minScore, array_keys($suggestions));

            $summary = [
                'matched' => $this->listingQuery($shopIds, $activeOnly, '')->linked()->count(),
                'unmatched' => $this->listingQuery($shopIds, $activeOnly, '')->unlinked()->count(),
                'suggested' => count($suggestions),
                'ignored' => $this->listingQuery($shopIds, $activeOnly, '')->whereNotNull('ignored_at')->count(),
                'not_listed' => $this->notListedQuery($shopIds, '')->count(),
            ];

            $rows = $tab === 'not_listed'
                ? $this->notListedRows($shopIds, $search, $perPage, $table)
                : $this->listingRows($shopIds, $shopsById, $tab, $activeOnly, $search, $perPage, $suggestions, $table);
        }

        return Inertia::render('catalog/marketplace/product-matching', [
            'shops' => $shopRows->map(fn (array $shop) => [
                'id' => $shop['id'],
                'name' => $shop['name'],
                'platform' => $shop['platform'],
                'platform_label' => $shop['platform_label'],
                'listing_count' => $shop['listing_count'],
            ])->all(),
            'platforms' => $this->platformOptions($shopRows),
            // the KPI strip: the shops in the current platform / shop filter together
            'totals' => [
                'shops' => $scope->count(),
                'listing_count' => $scope->sum('listing_count'),
                'matched_count' => $scope->sum('matched_count'),
                'ignored_count' => $scope->sum('ignored_count'),
                'last_synced_at' => $scope->pluck('last_synced_at')->filter()->max(),
                'failed_shops' => $scope->filter(fn (array $shop) => ($shop['last_run']['status'] ?? null) === MarketplaceListingSyncRun::STATUS_FAILED)
                    ->map(fn (array $shop) => ['id' => $shop['id'], 'name' => $shop['name'], 'error' => $shop['last_run']['error']])
                    ->values()->all(),
            ],
            'filters' => $filters,
            'summary' => $summary,
            'rows' => $rows,
        ]);
    }

    /**
     * @param  list<int>  $shopIds
     */
    private function listingQuery(array $shopIds, bool $activeOnly, string $search): Builder
    {
        return MarketplaceListing::query()
            ->whereIn('marketplace_listings.sales_platform_shop_id', $shopIds)
            ->when($this->onlyIds !== null, fn ($q) => $q->whereIn('marketplace_listings.id', $this->onlyIds))
            ->when($activeOnly, fn ($q) => $q->where('marketplace_listings.is_active', true))
            ->when($search !== '', function ($q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($w) use ($like, $search) {
                    $w->where('marketplace_listings.seller_sku', 'ilike', $like)
                        ->orWhere('marketplace_listings.name', 'ilike', $like)
                        ->orWhere('marketplace_listings.item_id', $search)
                        ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('products')
                            ->whereColumn('products.id', 'marketplace_listings.product_id')
                            ->where('products.sku', 'ilike', $like));
                });
            });
    }

    /** the listing tabs' column header filters and sort: a listing's platform is its shop's */
    private function listingTable(Request $request, Collection $shopRows): TableQuery
    {
        $l = 'marketplace_listings';

        return TableQuery::make($request, [
            'platform' => TableColumn::option()
                ->filterUsing(fn (Builder $q, string $value) => $q->whereIn("{$l}.sales_platform_shop_id", $shopRows->where('platform', $value)->pluck('id')->all() ?: [0]))
                ->sortBy(false),
            'shop' => TableColumn::option("{$l}.sales_platform_shop_id")
                ->sortBy(DB::raw("(select s.name from sales_platform_shops s where s.id = {$l}.sales_platform_shop_id)")),
            'listing' => TableColumn::text(DB::raw("concat_ws(' ', {$l}.seller_sku, {$l}.name, {$l}.item_id)"))->sortBy("{$l}.seller_sku"),
            'product' => TableColumn::text(DB::raw("(select p.sku from products p where p.id = {$l}.product_id)")),
            'match' => TableColumn::option("{$l}.match_method"),
            'reason' => TableColumn::text("{$l}.ignore_reason"),
            'status' => TableColumn::text("{$l}.status"),
            'price' => TableColumn::text("{$l}.price"),
            'quantity' => TableColumn::text("{$l}.quantity"),
        ]);
    }

    /** the "not listed" tab's column header filters and sort */
    private function notListedTable(Request $request): TableQuery
    {
        return TableQuery::make($request, [
            'sku' => TableColumn::text('products.sku'),
            'name' => ProductNameColumn::make('products.id'),
        ]);
    }

    /**
     * @param  list<int>  $shopIds
     * @param  Collection<int, array<string, mixed>>  $shopsById  shop rows (shopRows()) by id
     * @param  array<int, list<array<string, mixed>>>  $suggestions  listing id => suggestions (unmatched queue only)
     */
    private function listingRows(array $shopIds, Collection $shopsById, string $tab, bool $activeOnly, string $search, int $perPage, array $suggestions, TableQuery $table)
    {
        $query = $this->listingQuery($shopIds, $activeOnly, $search)
            ->with(['product:id,sku,parent_id', 'product.parent:id,sku', 'components.product:id,sku', 'ignoredBy:id,name'])
            ->when($tab === 'matched', fn ($q) => $q->linked())
            ->when($tab === 'unmatched', fn ($q) => $q->unlinked())
            ->when($tab === 'suggested', fn ($q) => $q->unlinked()->whereIn('marketplace_listings.id', array_keys($suggestions) ?: [0]))
            ->when($tab === 'ignored', fn ($q) => $q->whereNotNull('marketplace_listings.ignored_at'))
            ->tap(fn ($q) => $table->apply($q))
            ->orderBy('marketplace_listings.seller_sku')
            ->orderBy('marketplace_listings.sales_platform_shop_id')
            ->orderBy('marketplace_listings.id');

        $paginator = $query->paginate($perPage)->withQueryString();
        $page = $paginator->getCollection();
        $productIds = $page->pluck('product_id')
            ->merge($page->flatMap(fn (MarketplaceListing $l) => $l->components->pluck('product_id')))
            ->merge($page->flatMap(fn (MarketplaceListing $l) => collect($suggestions[$l->id] ?? [])->flatMap(fn ($s) => array_column($s['items'], 'product_id'))))
            ->filter()->unique()->values();
        $names = $this->productNames($productIds);

        // the listing's real category on the platform (cached item detail, may not be fetched
        // yet) — passed by the matched tab's "ไปหน้าแมพ" link so the Product Mapping page can
        // preselect it; platform category tables are keyed by the platform's own id
        $categoryByItem = $tab === 'matched'
            ? MarketplaceListingDetail::query()
                ->whereIn('sales_platform_shop_id', $page->pluck('sales_platform_shop_id')->unique()->values())
                ->whereIn('item_id', $page->pluck('item_id')->unique()->values())
                ->whereNotNull('category_id')
                ->get(['sales_platform_shop_id', 'item_id', 'category_id'])
                ->mapWithKeys(fn (MarketplaceListingDetail $d) => [$d->sales_platform_shop_id.':'.$d->item_id => $d->category_id])
            : collect();

        return $paginator->through(fn (MarketplaceListing $l) => [
            'id' => $l->id,
            'shop_id' => $l->sales_platform_shop_id,
            'shop_name' => $shopsById[$l->sales_platform_shop_id]['name'] ?? null,
            'platform' => $shopsById[$l->sales_platform_shop_id]['platform'] ?? $l->platform,
            'platform_label' => $shopsById[$l->sales_platform_shop_id]['platform_label'] ?? $l->platform,
            'item_id' => $l->item_id,
            'variant_id' => $l->variant_id,
            'seller_sku' => $l->seller_sku,
            'name' => $l->name,
            'status' => $l->status,
            'is_active' => $l->is_active,
            'price' => $l->price,
            'quantity' => $l->quantity,
            'image_url' => $l->image_url,
            'url' => $l->url,
            'match_method' => $l->match_method,
            'matched_at' => $l->matched_at,
            'product' => $l->product ? [
                'id' => $l->product->id,
                'sku' => $l->product->sku,
                'name' => $names[$l->product->id] ?? null,
                // the top-level product (a variant's parent) — what the per-platform
                // "สินค้า (Product Mapping)" table lists; target of the matched tab's
                // "ไปหน้าแมพ" link
                'mapping_product' => [
                    'id' => $l->product->parent?->id ?? $l->product->id,
                    'sku' => $l->product->parent?->sku ?? $l->product->sku,
                ],
            ] : null,
            'pack_quantity' => $l->pack_quantity,
            'listing_category_id' => ctype_digit((string) $categoryByItem->get($l->sales_platform_shop_id.':'.$l->item_id))
                ? (int) $categoryByItem->get($l->sales_platform_shop_id.':'.$l->item_id)
                : null,
            'components' => $l->components->filter(fn ($c) => $c->product !== null)->map(fn ($c) => [
                'product_id' => $c->product_id,
                'sku' => $c->product->sku,
                'name' => $names[$c->product_id] ?? null,
                'quantity' => $c->quantity,
            ])->values()->all(),
            // only meaningful for links that claim "same SKU" — a pack /
            // accepted suggestion differs from the PIM SKU by design
            'sku_drift' => $l->product !== null && $l->product->sku !== trim((string) $l->seller_sku)
                && $l->match_method !== MarketplaceListing::MATCH_SUGGESTED && ! $l->pack_quantity,
            'suggestions' => array_map(fn (array $s) => [
                ...$s,
                'items' => array_map(fn (array $i) => $i + ['name' => $names[$i['product_id']] ?? null], $s['items']),
            ], array_slice($suggestions[$l->id] ?? [], 0, 3)),
            'ignored_at' => $l->ignored_at,
            'ignored_by' => $l->ignoredBy?->name,
            'ignore_reason' => $l->ignore_reason,
        ]);
    }

    /**
     * Stored score-based suggestions (marketplace_listing_suggestions) of the
     * shop's unlinked queue, in ListingMatchSuggester's shape (type
     * 'similar', confidence always 'low') plus score / reasons.
     *
     * @param  list<int>  $shopIds
     * @param  list<int>  $exclude  listings that already have a rule-based suggestion
     * @return array<int, list<array<string, mixed>>>
     */
    private function scoreSuggestions(array $shopIds, bool $activeOnly, int $minScore, array $exclude): array
    {
        $rows = DB::table('marketplace_listing_suggestions as s')
            ->join('products', 'products.id', '=', 's.product_id')
            ->whereIn('s.marketplace_listing_id', $this->listingQuery($shopIds, $activeOnly, '')->unlinked()->select('marketplace_listings.id'))
            ->when($exclude !== [], fn ($q) => $q->whereNotIn('s.marketplace_listing_id', $exclude))
            ->where('s.score', '>=', $minScore)
            ->orderBy('s.marketplace_listing_id')
            ->orderBy('s.rank')
            ->get(['s.marketplace_listing_id', 's.product_id', 's.score', 's.reasons', 'products.sku']);

        $out = [];
        foreach ($rows as $r) {
            $reasons = json_decode($r->reasons, true) ?: [];
            $out[(int) $r->marketplace_listing_id][] = [
                'type' => ListingScoreSuggester::TYPE,
                'confidence' => 'low',
                'items' => [['product_id' => (int) $r->product_id, 'sku' => $r->sku, 'quantity' => 1]],
                'pack_quantity' => null,
                'reason' => "คะแนน {$r->score}/100 — ".implode(' · ', $reasons),
                'score' => (int) $r->score,
                'reasons' => $reasons,
            ];
        }

        return $out;
    }

    /**
     * PIM products with no listing on any of these shops.
     *
     * @param  list<int>  $shopIds
     */
    private function notListedQuery(array $shopIds, string $search): Builder
    {
        $nameAttrId = $search !== '' ? Attribute::idForCode('pname') : null;

        return Product::query()
            ->whereNotExists(fn ($q) => $q->select(DB::raw(1))->from('marketplace_listings')
                ->whereIn('marketplace_listings.sales_platform_shop_id', $shopIds)
                ->whereColumn('marketplace_listings.product_id', 'products.id'))
            ->when($search !== '', function ($q) use ($search, $nameAttrId) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(function ($w) use ($like, $nameAttrId) {
                    $w->where('products.sku', 'ilike', $like);
                    if ($nameAttrId) {
                        $w->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('product_values')
                            ->whereColumn('product_values.product_id', 'products.id')
                            ->where('product_values.attribute_id', $nameAttrId)
                            ->where('product_values.value', 'ilike', $like));
                    }
                });
            });
    }

    /**
     * @param  list<int>  $shopIds
     */
    private function notListedRows(array $shopIds, string $search, int $perPage, TableQuery $table)
    {
        $paginator = $this->notListedQuery($shopIds, $search)
            ->tap(fn ($q) => $table->apply($q))
            ->orderBy('products.sku')
            ->paginate($perPage, ['products.id', 'products.sku'])
            ->withQueryString();

        $names = $this->productNames($paginator->getCollection()->pluck('id'));

        return $paginator->through(fn (Product $p) => [
            'id' => $p->id,
            'sku' => $p->sku,
            'name' => $names[$p->id] ?? null,
        ]);
    }

    /**
     * pname (product display name) for one page of products — the same
     * locale-aware lookup as LazadaAttributeMappingController::lazadaProducts().
     *
     * @param  Collection<int, int>  $productIds
     * @return array<int, string>
     */
    private function productNames(Collection $productIds): array
    {
        return ProductNameLookup::names($productIds);
    }
}
