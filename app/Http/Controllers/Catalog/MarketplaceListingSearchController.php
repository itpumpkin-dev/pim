<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\ListsMarketplaceListingShops;
use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Services\Marketplace\Listings\ListingBindingStatus;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ค้นหารายการสินค้ามาร์เกตเพลส": one product number → every listing of it on every marketplace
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

    public function __construct(private readonly ListingBindingStatus $bindingStatus) {}

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('q', ''));
        $shops = $this->accessibleShops($request);

        return Inertia::render('catalog/marketplace/listing-search', [
            'q' => $search,
            'hasShops' => $shops->isNotEmpty(),
            // null: nothing searched yet
            'results' => $search === '' ? null : $this->results($search, $shops->pluck('id')->all()),
        ]);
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
        $listings = $listings->take(self::LIMIT);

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

        $rows = collect($entries)
            ->map(function (array $entry) use ($binding) {
                ['listing' => $l, 'platform' => $platform, 'detail' => $detail] = $entry;

                return [
                    'id' => $l->id,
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
}
