<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\SalesPlatformShop;
use App\Services\Catalog\ProductNameLookup;
use App\Services\ImportExport\SpreadsheetWriter;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * "Marketplace Product Master" (the card of มาสเตอร์ > มาร์เก็ตเพลส): every listing
 * the shops of every platform actually sell (filterable by platform / shop) — marketplace_listings (written by the
 * listing sync / Product Matching "ซิงค์") plus, when it was fetched, the
 * item's cached detail (marketplace_listing_details: brand / category /
 * images / package) — with the PIM product it is matched to. Read-only: the
 * row detail reuses the Product Matching detail dialog. Only shops the user
 * can access (User::canAccessShop()).
 */
class MarketplaceProductMasterController extends Controller
{
    public const PLATFORMS = ['lazada' => 'Lazada', 'shopee' => 'Shopee', 'tiktok' => 'TikTok', 'woocommerce' => 'WooCommerce'];

    private const PER_PAGE = [10, 25, 50, 100];

    /** table column (sort key) => SQL column — the only values that reach ORDER BY */
    private const SORTS = [
        'platform' => 'marketplace_listings.platform',
        'listing' => 'marketplace_listings.name',
        'price' => 'marketplace_listings.price',
        'quantity' => 'marketplace_listings.quantity',
        'status' => 'marketplace_listings.is_active',
        'changed' => 'marketplace_listings.data_changed_at',
        'synced' => 'marketplace_listings.last_synced_at',
    ];

    /** Excel columns, each tied to the table column ('table') it belongs to */
    private const EXPORT_COLUMNS = [
        ['key' => 'platform', 'label' => 'Platform', 'table' => 'platform'],
        ['key' => 'name', 'label' => 'ชื่อสินค้า', 'table' => 'listing'],
        ['key' => 'seller_sku', 'label' => 'Seller SKU', 'table' => 'listing'],
        ['key' => 'item_id', 'label' => 'Item ID', 'table' => 'listing'],
        ['key' => 'variant_id', 'label' => 'Variant ID', 'table' => 'listing'],
        ['key' => 'shop', 'label' => 'ร้าน', 'table' => 'shop'],
        ['key' => 'brand', 'label' => 'แบรนด์', 'table' => 'info'],
        ['key' => 'category', 'label' => 'หมวดหมู่', 'table' => 'info'],
        ['key' => 'price', 'label' => 'ราคา', 'table' => 'price'],
        ['key' => 'quantity', 'label' => 'สต็อก', 'table' => 'quantity'],
        ['key' => 'status', 'label' => 'สถานะ', 'table' => 'status'],
        ['key' => 'changed', 'label' => 'เปลี่ยนแปลงล่าสุด', 'table' => 'changed'],
        ['key' => 'synced', 'label' => 'ซิงค์ล่าสุด', 'table' => 'synced'],
        ['key' => 'pim', 'label' => 'สินค้าใน PIM (SKU)', 'table' => 'pim'],
        ['key' => 'url', 'label' => 'ลิงก์', 'table' => 'actions'],
    ];

    private const EXPORT_LIMIT = 100000;

    public function index(Request $request): Response
    {
        $f = $this->listing($request);
        $perPage = in_array((int) $request->input('per_page'), self::PER_PAGE, true) ? (int) $request->input('per_page') : 25;
        $scope = $f['scope'];
        $allShops = $f['allShops'];
        $query = $f['query']->with(['shop:id,name', 'product:id,sku,parent_id', 'components.product:id,sku,parent_id']);

        $paginator = $query->paginate($perPage)->withQueryString();
        $page = $paginator->getCollection();

        $details = MarketplaceListingDetail::query()
            ->whereIn('sales_platform_shop_id', $page->pluck('sales_platform_shop_id')->unique()->values())
            ->whereIn('item_id', $page->pluck('item_id')->unique()->values())
            ->get(['sales_platform_shop_id', 'item_id', 'brand_name', 'category_name', 'images', 'package', 'fetched_at'])
            ->keyBy(fn ($d) => $d->sales_platform_shop_id.':'.$d->item_id);

        $productIds = $page->pluck('product_id')
            ->merge($page->flatMap(fn (MarketplaceListing $l) => $l->components->pluck('product_id')))
            ->filter()->unique()->values();
        $names = $this->productNames($productIds);

        $paginator->through(function (MarketplaceListing $l) use ($details, $names) {
            $detail = $details->get($l->sales_platform_shop_id.':'.$l->item_id);

            return [
                'id' => $l->id,
                'item_id' => (string) $l->item_id,
                'variant_id' => (string) $l->variant_id,
                'seller_sku' => $l->seller_sku,
                'name' => $l->name,
                'status' => $l->status,
                'is_active' => (bool) $l->is_active,
                'price' => $l->price,
                'quantity' => $l->quantity,
                'image_url' => $l->image_url,
                'url' => $l->url,
                'last_synced_at' => $l->last_synced_at?->toIso8601String(),
                'data_changed_at' => $l->data_changed_at?->toIso8601String(),
                'shop' => $l->shop?->name,
                'platform' => $l->platform,
                // PIM products (parents — what the Product Mapping table lists) for its ?ids= deep link
                'mapping_ids' => collect([$l->product])->merge($l->components->pluck('product'))->filter()
                    ->map(fn ($p) => $p->parent_id ?? $p->id)->unique()->values()->all(),
                'detail' => $detail ? [
                    'brand' => $detail->brand_name,
                    'category' => $detail->category_name,
                    'image_count' => count($detail->images ?? []),
                    'weight_kg' => $detail->package['weight_kg'] ?? null,
                    'fetched_at' => $detail->fetched_at?->toIso8601String(),
                ] : null,
                'pim' => $l->product
                    ? ['type' => 'single', 'pack_quantity' => $l->pack_quantity, 'products' => [['id' => $l->product->id, 'sku' => $l->product->sku, 'name' => $names[$l->product->id] ?? null]]]
                    : ($l->components->isNotEmpty()
                        ? ['type' => 'bundle', 'pack_quantity' => null, 'products' => $l->components->filter(fn ($c) => $c->product)->map(fn ($c) => ['id' => $c->product->id, 'sku' => $c->product->sku, 'name' => $names[$c->product_id] ?? null])->values()->all()]
                        : null),
            ];
        });

        return Inertia::render('catalog/marketplace/product-master', [
            'platforms' => collect(self::PLATFORMS)
                ->filter(fn ($label, $key) => $allShops->contains(fn (SalesPlatformShop $s) => MarketplaceListingFetcherResolver::platformKey($s) === $key))
                ->map(fn ($label, $key) => ['value' => $key, 'label' => $label])->values(),
            // every accessible shop — the FilterBar narrows the shop list by the chosen platforms itself
            'shops' => $allShops->map(fn (SalesPlatformShop $s) => ['id' => $s->id, 'name' => $s->name, 'platform' => MarketplaceListingFetcherResolver::platformKey($s)])->values(),
            'rows' => $paginator,
            'stats' => [
                'total' => $scope()->count(),
                'active' => $scope()->where('marketplace_listings.is_active', true)->count(),
                'matched' => $scope()->linked()->count(),
                'last_synced_at' => $scope()->max('marketplace_listings.last_synced_at'),
            ],
            // the Raw JSON dialog's "Postman" download (signed calls with the shop's access token)
            'canExportPostman' => $request->user()->isAdministrator(),
            'filters' => [
                'platforms' => $f['platforms'],
                'shop_ids' => $f['shop_ids'],
                'search' => $f['search'],
                'status' => $f['status'],
                'matching' => $f['matching'],
                'per_page' => $perPage,
                'sort' => $f['sort'],
                'dir' => $f['dir'],
            ],
        ]);
    }

    /**
     * The FilterBar's filters + the table's sort, shared by index() and export().
     * Every filter takes several values, comma separated —
     * ?platforms=lazada,shopee&shop_ids=3,7&status=active&matching=unmatched&sort=price&dir=desc.
     * ?platform= / ?shop_id= (single value) still work for old links.
     *
     * @return array{platforms: list<string>, shop_ids: list<int>, search: string, status: list<string>, matching: list<string>, sort: ?string, dir: string, allShops: Collection<int, SalesPlatformShop>, scope: \Closure(): Builder, query: Builder}
     */
    private function listing(Request $request): array
    {
        $platforms = array_values(array_intersect(self::listInput($request, 'platforms', 'platform'), array_keys(self::PLATFORMS)));
        $allShops = $this->shops($request);
        $shops = $platforms
            ? $allShops->filter(fn (SalesPlatformShop $s) => in_array(MarketplaceListingFetcherResolver::platformKey($s), $platforms, true))->values()
            : $allShops;
        $shopIds = $shops->pluck('id')->all();

        $chosenShopIds = array_values(array_intersect(array_map('intval', self::listInput($request, 'shop_ids', 'shop_id')), $shopIds));
        $search = trim((string) $request->input('search', ''));
        // both values (or none) of a two-value filter = no filter
        $status = array_values(array_intersect(self::listInput($request, 'status'), ['active', 'inactive']));
        $matching = array_values(array_intersect(self::listInput($request, 'matching'), ['matched', 'unmatched']));
        $statusOne = count($status) === 1 ? $status[0] : 'all';
        $matchingOne = count($matching) === 1 ? $matching[0] : 'all';
        $sort = array_key_exists((string) $request->input('sort'), self::SORTS) ? (string) $request->input('sort') : null;
        $dir = $request->input('dir') === 'desc' ? 'desc' : 'asc';

        $scope = fn () => MarketplaceListing::query()
            ->whereIn('marketplace_listings.sales_platform_shop_id', $chosenShopIds ?: ($shopIds ?: [0]))
            ->whereNull('marketplace_listings.ignored_at');

        $query = $scope()
            ->when($search !== '', function (Builder $q) use ($search) {
                $like = '%'.addcslashes($search, '%_\\').'%';
                $q->where(fn (Builder $w) => $w->where('marketplace_listings.seller_sku', 'ilike', $like)
                    ->orWhere('marketplace_listings.name', 'ilike', $like)
                    ->orWhere('marketplace_listings.item_id', $search)
                    ->orWhereHas('product', fn ($p) => $p->where('sku', 'ilike', $like)));
            })
            ->when($statusOne !== 'all', fn (Builder $q) => $q->where('marketplace_listings.is_active', $statusOne === 'active'))
            ->when($matchingOne === 'matched', fn (Builder $q) => $q->linked())
            ->when($matchingOne === 'unmatched', fn (Builder $q) => $q->unlinked());

        if ($sort) {
            // column from the SORTS whitelist only; empty values last either way
            $query->orderByRaw(self::SORTS[$sort].' '.$dir.' NULLS LAST');
        } else {
            $query->orderBy('marketplace_listings.platform')->orderBy('marketplace_listings.name');
        }
        $query->orderBy('marketplace_listings.id');

        return [
            'platforms' => $platforms,
            'shop_ids' => $chosenShopIds,
            'search' => $search,
            'status' => $status,
            'matching' => $matching,
            'sort' => $sort,
            'dir' => $dir,
            'allShops' => $allShops,
            'scope' => $scope,
            'query' => $query,
        ];
    }

    /**
     * "Export to Excel" of the table (SmartTable): every row the current filters
     * and sort give (not just this page), the columns the table shows (?columns=).
     */
    public function export(Request $request): BinaryFileResponse
    {
        $f = $this->listing($request);
        $wanted = self::listInput($request, 'columns');
        $columns = collect(self::EXPORT_COLUMNS)
            ->filter(fn ($col) => $wanted === [] || in_array($col['table'], $wanted, true))
            ->values();

        $rows = (function () use ($f, $columns) {
            $exported = 0;
            foreach ($f['query']->with(['shop:id,name', 'product:id,sku', 'components.product:id,sku'])->lazy(500)->chunk(500) as $chunk) {
                $details = MarketplaceListingDetail::query()
                    ->whereIn('sales_platform_shop_id', $chunk->pluck('sales_platform_shop_id')->unique()->values())
                    ->whereIn('item_id', $chunk->pluck('item_id')->unique()->values())
                    ->get(['sales_platform_shop_id', 'item_id', 'brand_name', 'category_name'])
                    ->keyBy(fn ($d) => $d->sales_platform_shop_id.':'.$d->item_id);

                foreach ($chunk as $l) {
                    if (++$exported > self::EXPORT_LIMIT) {
                        return;
                    }
                    $detail = $details->get($l->sales_platform_shop_id.':'.$l->item_id);
                    $pim = $l->product
                        ? $l->product->sku.($l->pack_quantity > 1 ? ' × '.$l->pack_quantity : '')
                        : $l->components->map(fn ($c) => $c->product?->sku)->filter()->implode(', ');
                    $values = [
                        'platform' => self::PLATFORMS[$l->platform] ?? $l->platform,
                        'name' => $l->name,
                        'seller_sku' => $l->seller_sku,
                        'item_id' => (string) $l->item_id,
                        'variant_id' => (string) $l->variant_id,
                        'shop' => $l->shop?->name,
                        'brand' => $detail?->brand_name,
                        'category' => $detail?->category_name,
                        'price' => $l->price,
                        'quantity' => $l->quantity,
                        'status' => $l->status ?? ($l->is_active ? 'active' : 'inactive'),
                        'pim' => $pim,
                        'changed' => $l->data_changed_at?->format('Y-m-d H:i'),
                        'synced' => $l->last_synced_at?->format('Y-m-d H:i'),
                        'url' => $l->url,
                    ];
                    yield $columns->mapWithKeys(fn ($col) => [$col['key'] => $values[$col['key']] ?? ''])->all();
                }
            }
        })();

        $path = sys_get_temp_dir().'/product_master_'.Str::uuid().'.xlsx';
        SpreadsheetWriter::write($path, 'xlsx', $columns->pluck('key')->all(), $rows, ',', $columns->pluck('label')->all());

        return response()
            ->download($path, 'marketplace_product_master_'.now()->format('Ymd_His').'.xlsx')
            ->deleteFileAfterSend(true);
    }

    /**
     * "a,b" / ["a","b"] under $key, else the single-value $legacyKey.
     *
     * @return list<string>
     */
    private static function listInput(Request $request, string $key, ?string $legacyKey = null): array
    {
        $value = $request->input($key);
        if (($value === null || $value === '') && $legacyKey) {
            $value = $request->input($legacyKey);
        }
        $items = is_array($value) ? $value : explode(',', (string) $value);

        return array_values(array_unique(array_filter(array_map(fn ($v) => trim((string) $v), $items), fn ($v) => $v !== '')));
    }

    /** @return Collection<int, SalesPlatformShop> */
    private function shops(Request $request): Collection
    {
        return SalesPlatformShop::with('platform:id,code,name')
            ->orderBy('name')
            ->get(['id', 'name', 'sales_platform_id', 'lazada_seller_account_id', 'shopee_seller_account_id', 'tiktok_seller_account_id', 'marketplace_token_id', 'marketplace_shop_id'])
            ->filter(fn (SalesPlatformShop $shop) => MarketplaceListingFetcherResolver::platformKey($shop) !== null
                && $request->user()?->canAccessShop($shop))
            ->values();
    }

    /** @return array<int, string> product id => pname (active locale first, else locale-less) */
    private function productNames(Collection $productIds): array
    {
        return ProductNameLookup::names($productIds);
    }
}
