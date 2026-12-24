<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\ListsMarketplaceListingShops;
use App\Http\Controllers\Concerns\ResolvesMarketplaceMasterCategory;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\LazadaCategory;
use App\Models\Product;
use App\Models\ShopeeCategory;
use App\Models\TikTokCategory;
use App\Models\WooCommerceCategory;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Marketplace\Listings\ProductMatchStatus;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "สินค้า (Product Mapping)" of every platform in one table: one row per top-level PIM product and
 * platform, with the platform, the shops the product is matched on there, its category mapping
 * and matching state — filtered by platform / shop (a shop = the products matched on it). The
 * mapping itself is still done on the platform's own object page
 * (/catalog/marketplace/{platform}/products?open=), which each row opens.
 */
class MarketplaceProductMappingController extends Controller
{
    use ListsMarketplaceListingShops;
    use ResolvesMarketplaceMasterCategory;

    private const PER_PAGE = [25, 50, 100];

    /** platform => [column on products / categories, category model] */
    private const CATEGORY = [
        'lazada' => ['lazada_category_id', LazadaCategory::class],
        'shopee' => ['shopee_category_id', ShopeeCategory::class],
        'tiktok' => ['tiktok_category_id', TikTokCategory::class],
        'woocommerce' => ['woocommerce_category_id', WooCommerceCategory::class],
    ];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $shopRows = $this->shopRows($this->accessibleShops($request));

        $platform = (string) $request->input('platform', '');
        if (! in_array($platform, self::PLATFORM_ORDER, true)) {
            $platform = '';
        }
        $shopId = (int) $request->input('shop_id', 0);
        $shop = $shopRows->firstWhere('id', $shopId);
        if (! $shop || ($platform !== '' && $shop['platform'] !== $platform)) {
            $shop = null;
            $shopId = 0;
        }
        $platforms = $shop ? [$shop['platform']] : ($platform !== '' ? [$platform] : self::PLATFORM_ORDER);

        $search = trim((string) $request->input('search', ''));
        $mapping = in_array($request->input('mapping'), ['mapped', 'unmapped'], true) ? $request->input('mapping') : 'all';
        $matching = in_array($request->input('matching'), ['matched', 'unmatched'], true) ? $request->input('matching') : 'all';
        $perPage = (int) $request->input('per_page', 25);
        if (! in_array($perPage, self::PER_PAGE, true)) {
            $perPage = 25;
        }
        // ?ids= — PIM products picked on the Marketplace Product Master page: only those
        $ids = collect(explode(',', (string) $request->input('ids', '')))->map(fn ($v) => (int) trim($v))->filter()->unique()->take(500)->values()->all();

        // the column header filters and sort: read here, applied to each platform's SELECT below like
        // the FilterBar's (product = SKU / name, platform_category = mapped / not, shop = matched on it)
        $table = TableQuery::make($request, [
            'product' => TableColumn::text(),
            'platform' => TableColumn::option(),
            'shop' => TableColumn::option()->sortBy(false),
            'matching' => TableColumn::option()->sortBy(false),
            'platform_category' => TableColumn::option()->sortBy(false),
        ]);
        $header = $table->filters;
        $headerShop = isset($header['shop']) ? $shopRows->firstWhere('id', (int) $header['shop']) : null;
        $headerPlatforms = array_values(array_filter([$header['platform'] ?? null, $headerShop['platform'] ?? null]));
        // keep a platform only if every header platform (the platform's, the shop's) is it
        $platforms = array_values(array_filter($platforms, fn (string $p) => array_diff($headerPlatforms, [$p]) === []));
        // a header filter nothing can match (an unknown shop, two platforms): no rows, still one SELECT
        $noRows = (isset($header['shop']) && ! $headerShop) || $platforms === [];
        if ($platforms === []) {
            $platforms = [self::PLATFORM_ORDER[0]];
        }
        $matchingFilters = array_values(array_filter([
            $matching !== 'all' ? $matching : null,
            in_array($header['matching'] ?? null, ['matched', 'unmatched'], true) ? $header['matching'] : null,
        ]));

        $productSearch = trim((string) ($header['product'] ?? ''));
        // every product has a SKU: "(not empty)" keeps them all, "(empty)" none
        if ($productSearch === TableColumn::EMPTY) {
            $noRows = true;
        }
        if (in_array($productSearch, [TableColumn::EMPTY, TableColumn::FILLED], true)) {
            $productSearch = '';
        }
        $nameAttrId = $search !== '' || $productSearch !== '' ? Attribute::idForCode('pname') : null;
        $shopIdsByPlatform = $shopRows->groupBy('platform')->map(fn (Collection $shops) => $shops->pluck('id')->all());

        // one SELECT per platform (its own category / matching filters), UNION ALL'd, paginated together
        $union = null;
        foreach ($platforms as $p) {
            $q = Product::query()
                ->whereNull('products.parent_id')
                ->select('products.id', 'products.sku as sort_sku')
                ->selectRaw('? as platform, ? as platform_order', [$p, array_search($p, self::PLATFORM_ORDER, true)]);
            $this->applySearch($q, $search, $nameAttrId);
            $this->applySearch($q, $productSearch, $nameAttrId);
            if ($noRows) {
                $q->whereRaw('false');
            }
            if ($headerShop) {
                $q->whereIn('products.id', ProductMatchStatus::matchedParentIdsQuery([$headerShop['id']]));
            }
            if (in_array($header['platform_category'] ?? null, [TableColumn::EMPTY, TableColumn::FILLED], true)) {
                $this->applyMappingFilter($q, self::CATEGORY[$p][0], $header['platform_category'] === TableColumn::FILLED);
            }
            if ($ids !== []) {
                $q->whereIn('products.id', $ids);
            }
            if ($mapping !== 'all') {
                $this->applyMappingFilter($q, self::CATEGORY[$p][0], $mapping === 'mapped');
            }
            if ($shop) {
                $q->whereIn('products.id', ProductMatchStatus::matchedParentIdsQuery([$shop['id']]));
            }
            foreach ($matchingFilters as $wanted) {
                $shopIds = $shopIdsByPlatform->get($p, []) ?: [0];
                $wanted === 'matched'
                    ? $q->whereIn('products.id', ProductMatchStatus::matchedParentIdsQuery($shopIds))
                    : $q->whereNotIn('products.id', ProductMatchStatus::matchedParentIdsQuery($shopIds));
            }
            $union = $union ? $union->unionAll($q) : $q;
        }

        $paginated = DB::query()->fromSub($union->toBase(), 'pm')
            ->when($table->sort === 'product', fn ($q) => $q->orderByRaw('pm.sort_sku '.$table->dir.' nulls last'))
            ->when($table->sort === 'platform', fn ($q) => $q->orderBy('pm.platform_order', $table->dir))
            ->orderByDesc('pm.id')
            ->orderBy('pm.platform_order')
            ->paginate($perPage)
            ->withQueryString();

        $pageRows = collect($paginated->items());
        $products = Product::with(['categories', 'variants:id,parent_id'])
            ->whereIn('id', $pageRows->pluck('id')->unique())
            ->get()
            ->keyBy('id');
        $names = ProductNameLookup::names($products->keys());

        $allPimCategories = Category::query()
            ->get(['id', 'parent_id', 'name', 'lazada_category_id', 'shopee_category_id', 'tiktok_category_id', 'woocommerce_category_id'])
            ->keyBy('id');
        $pathOf = function (Collection $nodes, ?int $id): string {
            $names = [];
            $node = $id ? $nodes->get($id) : null;
            for ($guard = 0; $node && $guard < 20; $guard++) {
                array_unshift($names, $node->name);
                $node = $node->parent_id ? $nodes->get($node->parent_id) : null;
            }

            return implode(' > ', $names);
        };

        $pagePlatforms = $pageRows->pluck('platform')->unique()->values();
        $platformCategories = $pagePlatforms->mapWithKeys(fn (string $p) => [
            $p => self::CATEGORY[$p][1]::query()->get(['id', 'parent_id', 'name'])->keyBy('id'),
        ]);
        $matchedByPlatform = $pagePlatforms->mapWithKeys(fn (string $p) => [
            $p => ProductMatchStatus::matchedListingsByProduct(
                $pageRows->where('platform', $p)->map(fn ($row) => $products->get($row->id))->filter()->values(),
                $p,
                $user,
            ),
        ]);

        $rows = $pageRows->map(function ($row) use ($products, $names, $allPimCategories, $pathOf, $platformCategories, $matchedByPlatform) {
            $product = $products->get($row->id);
            $p = $row->platform;
            $column = self::CATEGORY[$p][0];
            $masterCat = $product ? $this->resolveMasterCategory($product, $allPimCategories, $column) : null;
            $mappedCategory = $product ? ($this->resolveMappedCategory($product, $allPimCategories, $column) ?? $masterCat) : null;
            $platformCatId = $product?->{$column} ?? $mappedCategory?->{$column};
            $platformCat = $platformCatId ? $platformCategories[$p]->get($platformCatId) : null;
            $listings = $matchedByPlatform[$p][$row->id] ?? [];

            return [
                'key' => $p.':'.$row->id,
                'id' => (int) $row->id,
                'platform' => $p,
                'platform_label' => self::PLATFORM_LABEL[$p],
                'sku' => $product?->sku,
                'name' => $names[$row->id] ?? $product?->sku,
                'variants_count' => $product?->variants->count() ?? 0,
                'master_category' => $masterCat ? ['id' => $masterCat->id, 'path' => $pathOf($allPimCategories, $masterCat->id)] : null,
                'platform_category' => $platformCatId ? [
                    'id' => $platformCatId,
                    'path' => $platformCat ? $pathOf($platformCategories[$p], $platformCatId) : null,
                ] : null,
                'category_mapped' => (bool) $platformCatId,
                'matching' => [
                    'matched' => $listings !== [],
                    'shops' => ProductMatchStatus::shopNames($listings),
                    'listings' => $listings,
                ],
            ];
        });
        $paginated->setCollection($rows);

        return Inertia::render('catalog/marketplace/product-mapping', [
            'rows' => $paginated,
            'shops' => $shopRows->map(fn (array $s) => [
                'id' => $s['id'],
                'name' => $s['name'],
                'platform' => $s['platform'],
                'platform_label' => $s['platform_label'],
            ])->all(),
            'platforms' => collect(self::PLATFORM_ORDER)->map(fn (string $p) => ['value' => $p, 'label' => self::PLATFORM_LABEL[$p]])->all(),
            'filters' => [
                'platform' => $shop ? $shop['platform'] : $platform,
                'shop_id' => $shopId ?: null,
                'search' => $search,
                'mapping' => $mapping,
                'matching' => $matching,
                'per_page' => $perPage,
                'ids' => $ids,
                ...$table->props(),
            ],
        ]);
    }

    private function applySearch(Builder $q, string $search, ?int $nameAttrId): void
    {
        if ($search === '') {
            return;
        }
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
    }

    /** mapped = the product, or one of its categories, has the platform's category (as the per-platform pages decide) */
    private function applyMappingFilter(Builder $q, string $column, bool $mapped): void
    {
        $hasMapping = fn ($w) => $w->whereNotNull("products.{$column}")
            ->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('product_category')
                ->join('categories', 'categories.id', '=', 'product_category.category_id')
                ->whereColumn('product_category.product_id', 'products.id')
                ->whereNotNull("categories.{$column}"));

        $mapped ? $q->where($hasMapping) : $q->whereNot($hasMapping);
    }
}
