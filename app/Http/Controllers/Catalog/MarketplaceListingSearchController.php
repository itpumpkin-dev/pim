<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\ListsMarketplaceListingShops;
use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Services\Marketplace\Listings\ListingBindingStatus;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ค้นหารายการสินค้ามาร์เกตเพลส": first the list of every listing on the shops the user can
 * access with what is bound to it (รายการผูกข้อมูลสินค้า — paged, column header filters and sort);
 * "ค้นหารายการสินค้า" then takes one product number → every listing of it on every marketplace
 * shop the user can access. Reads what the listing sync stored (marketplace_listings) plus the
 * item's cached detail (brand / category) when it was fetched — no platform API call.
 *
 * The number matches, exactly and case-insensitively, a listing's seller SKU, item id or
 * model / SKU id, or the SKU of the PIM product it is matched to (that product's parent, or a
 * product of a bundle).
 */
class MarketplaceListingSearchController extends Controller
{
    use ListsMarketplaceListingShops;

    /** more than this is not one product any more — the page says the list was cut */
    public const LIMIT = 500;

    /** the list's rows per page */
    public const PER_PAGE = [25, 50, 100];

    public function __construct(private readonly ListingBindingStatus $bindingStatus) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('q', ''));
        // ฉบับร่างสินค้า: the new products drafted in the E-Commerce work grid, not sent yet
        $drafts = $search === '' && $request->input('view') === 'drafts';
        $shops = $this->accessibleShops($request);

        $shopIds = $shops->pluck('id')->all();
        $table = $this->listTable($request);
        $perPage = in_array($request->integer('per_page'), self::PER_PAGE, true) ? $request->integer('per_page') : self::PER_PAGE[0];

        return Inertia::render('catalog/marketplace/listing-search', [
            'q' => $search,
            'hasShops' => $shops->isNotEmpty(),
            // null: nothing searched (the list shows)
            'results' => $search === '' ? null : $this->results($search, $shopIds),
            // the list (รายการผูกข้อมูลสินค้า), when nothing is searched
            'list' => $search === '' && ! $drafts ? $this->listPage($table, $shopIds, $perPage) : null,
            'drafts' => $drafts ? app(OnlineProductCreateController::class)->draftRows($request->user()) : null,
            'shops' => $shops->map(fn ($shop) => ['value' => (string) $shop->id, 'label' => $shop->name])->values(),
            'filters' => ['per_page' => $perPage, ...$table->props()],
        ]);
    }

    /** the list's column header filters and sort */
    private function listTable(Request $request): TableQuery
    {
        $l = 'marketplace_listings';

        return TableQuery::make($request, [
            // the PIM product's SKU, else a bundle's products
            'sku' => TableColumn::text(DB::raw("coalesce(p.sku, (select string_agg(cp.sku, ' ' order by cp.sku) from marketplace_listing_components as c join products as cp on cp.id = c.product_id where c.marketplace_listing_id = {$l}.id))")),
            'name' => TableColumn::text(DB::raw("concat_ws(' ', {$l}.name, {$l}.seller_sku)"))->sortBy("{$l}.name"),
            'item_id' => TableColumn::text("{$l}.item_id"),
            'variant_id' => TableColumn::text("{$l}.variant_id"),
            'platform' => TableColumn::option("{$l}.platform")
                ->sortBy(DB::raw("array_position(array['".implode("','", self::PLATFORM_ORDER)."']::text[], {$l}.platform::text)")),
            'shop' => TableColumn::option("{$l}.sales_platform_shop_id")
                ->sortBy(DB::raw("(select s.name from sales_platform_shops as s where s.id = {$l}.sales_platform_shop_id)")),
            'category' => TableColumn::text('d.category_name'),
            'brand' => TableColumn::text('d.brand_name'),
        ]);
    }

    /**
     * Every listing of the user's shops, a page of them, rows as the search's.
     *
     * @param  list<int>  $shopIds
     */
    private function listPage(TableQuery $table, array $shopIds, int $perPage)
    {
        $l = 'marketplace_listings';
        $query = MarketplaceListing::query()
            ->select("{$l}.*")
            ->with('shop:id,name,sales_platform_id,lazada_seller_account_id,shopee_seller_account_id,tiktok_seller_account_id,marketplace_token_id,marketplace_shop_id', 'shop.platform:id,name')
            ->leftJoin('products as p', 'p.id', '=', "{$l}.product_id")
            ->leftJoin('marketplace_listing_details as d', fn ($j) => $j->on('d.sales_platform_shop_id', '=', "{$l}.sales_platform_shop_id")->on('d.item_id', '=', "{$l}.item_id"))
            ->whereIn("{$l}.sales_platform_shop_id", $shopIds ?: [0]);

        // the search's order: platform, shop name, item, model
        $table->apply($query, fn ($q) => $q
            ->orderByRaw("array_position(array['".implode("','", self::PLATFORM_ORDER)."']::text[], {$l}.platform::text)")
            ->orderByRaw("(select s.name from sales_platform_shops as s where s.id = {$l}.sales_platform_shop_id)"));
        $page = $query->orderBy("{$l}.item_id")->orderBy("{$l}.variant_id")->orderBy("{$l}.id")
            ->paginate($perPage)->withQueryString();

        return $page->setCollection(collect($this->rows($page->getCollection())));
    }

    /**
     * @param  list<int>  $shopIds
     * @return array{rows: list<array<string, mixed>>, truncated: bool}
     */
    private function results(string $search, array $shopIds): array
    {
        $needle = mb_strtolower($search);
        // `sku` unqualified: inside the parent subquery products is aliased (a self-relation), and
        // products.sku there would be the child's
        $skuMatch = fn (Builder $p) => $p->whereRaw('lower(sku) = ?', [$needle])
            ->orWhereHas('parent', fn (Builder $parent) => $parent->whereRaw('lower(sku) = ?', [$needle]));

        $listings = MarketplaceListing::query()
            ->with('shop:id,name,sales_platform_id,lazada_seller_account_id,shopee_seller_account_id,tiktok_seller_account_id,marketplace_token_id,marketplace_shop_id', 'shop.platform:id,name')
            ->whereIn('sales_platform_shop_id', $shopIds ?: [0])
            ->where(fn (Builder $q) => $q->whereRaw('lower(marketplace_listings.seller_sku) = ?', [$needle])
                ->orWhereRaw('lower(marketplace_listings.item_id) = ?', [$needle])
                ->orWhereRaw('lower(marketplace_listings.variant_id) = ?', [$needle])
                ->orWhereHas('product', $skuMatch)
                ->orWhereHas('components.product', $skuMatch))
            ->orderBy('platform')
            ->orderBy('sales_platform_shop_id')
            ->orderBy('item_id')
            ->orderBy('variant_id')
            ->limit(self::LIMIT + 1)
            ->get();

        $truncated = $listings->count() > self::LIMIT;
        $rows = collect($this->rows($listings->take(self::LIMIT)))
            // platform order of the other marketplace pages, then shop name
            ->sortBy(fn (array $r) => [
                array_search($r['platform'], self::PLATFORM_ORDER, true) === false ? 99 : array_search($r['platform'], self::PLATFORM_ORDER, true),
                mb_strtolower((string) $r['shop']),
                $r['item_id'],
                $r['variant_id'],
            ])
            ->values()
            ->all();

        return ['rows' => $rows, 'truncated' => $truncated];
    }

    /**
     * The rows of some listings: their item's category / brand (when its detail was fetched), what is
     * bound to them (ListingBindingStatus) and the PIM SKU they are linked to.
     *
     * @param  Collection<int, MarketplaceListing>  $listings
     * @return list<array<string, mixed>>
     */
    private function rows(Collection $listings): array
    {
        $listings->loadMissing(['product:id,sku', 'components.product:id,sku']);
        $details = MarketplaceListingDetail::query()
            ->whereIn('sales_platform_shop_id', $listings->pluck('sales_platform_shop_id')->unique()->values())
            ->whereIn('item_id', $listings->pluck('item_id')->unique()->values())
            ->get(['sales_platform_shop_id', 'item_id', 'brand_id', 'brand_name', 'category_id', 'category_name', 'fetched_at'])
            ->keyBy(fn (MarketplaceListingDetail $d) => $d->sales_platform_shop_id.':'.$d->item_id);

        $entries = $listings->map(fn (MarketplaceListing $l) => [
            'listing' => $l,
            'platform' => ($l->shop ? MarketplaceListingFetcherResolver::platformKey($l->shop) : null) ?? (string) $l->platform,
            'detail' => $details->get($l->sales_platform_shop_id.':'.$l->item_id),
        ])->values()->all();
        $binding = $this->bindingStatus->forListings($entries);

        return collect($entries)
            ->map(function (array $entry) use ($binding) {
                ['listing' => $l, 'platform' => $platform, 'detail' => $detail] = $entry;

                return [
                    'id' => $l->id,
                    // the PIM product it is linked to, else a bundle's products
                    'sku' => $l->product?->sku ?? ($l->components->map(fn ($c) => $c->product?->sku)->filter()->implode(', ') ?: null),
                    'image_url' => $l->image_url,
                    'name' => $l->name,
                    'seller_sku' => $l->seller_sku,
                    'item_id' => (string) $l->item_id,
                    'variant_id' => (string) $l->variant_id,
                    'platform' => $platform,
                    'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
                    'shop' => $l->shop?->name,
                    'status' => $l->status,
                    'is_active' => (bool) $l->is_active,
                    'price' => $l->price,
                    'quantity' => $l->quantity,
                    // what the "จัดการ" dialog binds: all in place, or what is still missing
                    'binding' => $binding[$l->id],
                    // null: the item's detail was never fetched, so its category / brand are not known yet
                    'detail' => $detail ? [
                        'category' => $detail->category_name,
                        'category_id' => $detail->category_id ? (string) $detail->category_id : null,
                        'brand' => $detail->brand_name,
                    ] : null,
                ];
            })
            ->values()
            ->all();
    }
}
