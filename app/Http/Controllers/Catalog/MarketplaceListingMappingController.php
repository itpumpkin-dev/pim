<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LazadaBrand;
use App\Models\LazadaCategory;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\ShopeeBrand;
use App\Models\ShopeeCategory;
use App\Models\TikTokBrand;
use App\Models\TikTokCategory;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailService;
use App\Services\Marketplace\Listings\ListingLinker;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * "จัดการ" on ค้นหารายการสินค้ามาร์เกตเพลส: the listing's product codes, marketplace category and
 * brand (left) and the PIM product / categories / brands bound to them (right). The product is
 * the listing's own link (as on the จับคู่สินค้า page, ListingLinker, products.edit_products);
 * category and brand are — the same bindings the per-platform
 * category / brand mapping pages edit (categories.{platform}_category_id,
 * brands.{platform}_brand_id), with the same permissions and audit events. One marketplace
 * category / brand may have several PIM ones bound; saving sends the whole set.
 *
 * Lazada / Shopee / TikTok. WooCommerce keeps its bindings per site (WooCommerceSiteMappings)
 * and is edited on its own mapping page — shown read-only here.
 */
class MarketplaceListingMappingController extends Controller
{
    private const EDITABLE = ['lazada', 'shopee', 'tiktok'];

    /** @var array<string, class-string<Model>> */
    private const CATEGORY_MODELS = ['lazada' => LazadaCategory::class, 'shopee' => ShopeeCategory::class, 'tiktok' => TikTokCategory::class];

    /** @var array<string, class-string<Model>> */
    private const BRAND_MODELS = ['lazada' => LazadaBrand::class, 'shopee' => ShopeeBrand::class, 'tiktok' => TikTokBrand::class];

    private const MAX_PACK = 9999;

    public function __construct(
        private readonly MarketplaceListingDetailService $details,
        private readonly ListingLinker $linker,
    ) {}

    public function show(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $platform = $this->authorizeShop($request, $listing);

        // the item's category / brand come from its detail — fetched now if it never was (read-only)
        $detail = $this->details->fetch($listing->shop, (string) $listing->item_id);

        return response()->json($this->payload($request, $listing, $platform, $detail));
    }

    /**
     * The PIM product the listing is linked to: one product (optionally a pack of N), or none
     * (product_id null = unlink). A bundle is replaced by the one product.
     */
    public function updateProduct(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $platform = $this->authorizeShop($request, $listing);
        if (! $request->user()?->hasPermission('products', 'edit_products')) {
            abort(403);
        }
        $validated = $request->validate([
            'product_id' => ['present', 'nullable', 'integer', Rule::exists('products', 'id')],
            'pack_quantity' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PACK],
        ]);

        if ($validated['product_id'] === null) {
            if ($listing->isLinked()) {
                $this->linker->unlink($listing);
            }
        } else {
            // a pack of 1 is just the product
            $pack = isset($validated['pack_quantity']) && (int) $validated['pack_quantity'] > 1 ? (int) $validated['pack_quantity'] : null;
            $this->linker->linkSingle($listing, (int) $validated['product_id'], $pack, MarketplaceListing::MATCH_MANUAL, $request->user()?->id);
        }

        return response()->json($this->payload($request, $listing->fresh(), $platform, $this->detailOf($listing)));
    }

    public function updateCategory(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $platform = $this->authorizeShop($request, $listing);
        $this->authorizeEdit($request, $platform, 'category');
        $validated = $request->validate([
            'category_ids' => ['present', 'array'],
            'category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')],
        ]);

        $marketplaceCategory = $this->marketplaceCategory($platform, $this->detailOf($listing));
        if (! $marketplaceCategory) {
            return response()->json(['message' => 'หมวดหมู่นี้ยังไม่มีในระบบ — ซิงค์หมวดหมู่ของแพลตฟอร์มก่อน'], 422);
        }
        if (! $marketplaceCategory->is_leaf) {
            return response()->json(['message' => 'ผูกได้เฉพาะหมวดหมู่ย่อยสุด (leaf) ของแพลตฟอร์ม'], 422);
        }

        $column = "{$platform}_category_id";
        $wanted = collect($validated['category_ids'])->map(fn ($id) => (int) $id);
        $moved = [];
        $changed = 0;

        DB::transaction(function () use ($column, $wanted, $marketplaceCategory, $platform, &$moved, &$changed) {
            $categories = Category::query()->without('translations')
                ->where(fn ($q) => $q->whereIn('id', $wanted->all() ?: [0])->orWhere($column, $marketplaceCategory->id))
                ->lockForUpdate()
                ->get();

            foreach ($categories as $category) {
                $old = $category->{$column} !== null ? (int) $category->{$column} : null;
                $new = $wanted->contains($category->id) ? (int) $marketplaceCategory->id : null;
                if ($old === $new) {
                    continue;
                }
                if ($old !== null && $new !== null) {
                    // was bound to another marketplace category: it moves here
                    $moved[] = ['id' => $category->id, 'name' => $category->name, 'from' => $old];
                }
                $category->update([$column => $new]);
                AuditLog::record("{$platform}_category_mapped", $category, [$column => $old], [$column => $new]);
                $changed++;
            }
        });

        if ($changed > 0) {
            // the category tree's cached mapped_platforms chips (see CategoryController::bulkMapMarketplaceCategory)
            Category::bumpTreeCacheVersion();
        }

        return response()->json(['changed' => $changed, 'moved' => $moved] + $this->payload($request, $listing, $platform, $this->detailOf($listing)));
    }

    public function updateBrand(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $platform = $this->authorizeShop($request, $listing);
        $this->authorizeEdit($request, $platform, 'brand');
        $validated = $request->validate([
            'brand_ids' => ['present', 'array'],
            'brand_ids.*' => ['integer', 'distinct', Rule::exists('brands', 'id')],
        ]);

        $marketplaceBrand = $this->marketplaceBrand($platform, $this->detailOf($listing));
        if (! $marketplaceBrand) {
            return response()->json(['message' => 'แบรนด์นี้ยังไม่มีในระบบ — ซิงค์แบรนด์ของแพลตฟอร์มก่อน'], 422);
        }

        $column = "{$platform}_brand_id";
        $wanted = collect($validated['brand_ids'])->map(fn ($id) => (int) $id);
        $attribute = Attribute::where('code', 'pbrand')->first();
        $moved = [];
        $changed = 0;

        DB::transaction(function () use ($column, $wanted, $marketplaceBrand, $platform, $attribute, &$moved, &$changed) {
            $brands = Brand::query()
                ->where(fn ($q) => $q->whereIn('id', $wanted->all() ?: [0])->orWhere($column, $marketplaceBrand->id))
                ->lockForUpdate()
                ->get();

            foreach ($brands as $brand) {
                $old = $brand->{$column} !== null ? (int) $brand->{$column} : null;
                $new = $wanted->contains($brand->id) ? (int) $marketplaceBrand->id : null;
                if ($old === $new) {
                    continue;
                }
                if ($old !== null && $new !== null) {
                    $moved[] = ['id' => $brand->id, 'name' => $brand->name, 'from' => $old];
                }
                $brand->update([$column => $new]);
                // same event / shape as BrandController::bulkMapMarketplaceBrand()
                AuditLog::record("brand_{$platform}_mapped", $attribute, ["brand#{$brand->id}.{$column}" => $old], ["brand#{$brand->id}.{$column}" => $new]);
                $changed++;
            }
        });

        return response()->json(['changed' => $changed, 'moved' => $moved] + $this->payload($request, $listing, $platform, $this->detailOf($listing)));
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request, MarketplaceListing $listing, string $platform, ?MarketplaceListingDetail $detail): array
    {
        $editable = in_array($platform, self::EDITABLE, true);
        $category = $editable ? $this->marketplaceCategory($platform, $detail) : null;
        $brand = $editable ? $this->marketplaceBrand($platform, $detail) : null;

        return [
            'platform' => $platform,
            'editable' => $editable,
            'product' => $this->productPart($request, $listing),
            'fetch_error' => $detail?->hasData() ? null : $detail?->fetch_error,
            'category' => [
                // as the platform reports it on the item
                'id' => $detail?->category_id ? (string) $detail->category_id : null,
                'name' => $detail?->category_name,
                // the same node in PIM's copy of the platform's tree (null: not synced)
                'synced' => $category ? [
                    'id' => (string) $category->getKey(),
                    'name' => $category->name_th ?? $category->name,
                    'path' => $this->marketplacePath($category),
                    'is_leaf' => (bool) $category->is_leaf,
                ] : null,
                'bound' => $category ? $this->boundCategories($platform, (int) $category->getKey()) : [],
                'can_edit' => $editable && $this->canEdit($request, $platform, 'category'),
            ],
            'brand' => [
                'id' => $detail?->brand_id !== null && $detail?->brand_id !== '' ? (string) $detail->brand_id : null,
                'name' => $detail?->brand_name,
                'synced' => $brand ? ['id' => (string) $brand->getKey(), 'name' => $brand->name] : null,
                'bound' => $brand
                    ? Brand::where("{$platform}_brand_id", $brand->getKey())->orderBy('name')->get(['id', 'name'])
                        ->map(fn (Brand $b) => ['id' => $b->id, 'name' => $b->name])->values()->all()
                    : [],
                'can_edit' => $editable && $this->canEdit($request, $platform, 'brand'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function productPart(Request $request, MarketplaceListing $listing): array
    {
        $listing->loadMissing(['product:id,sku', 'components.product:id,sku']);
        $products = $listing->product
            ? collect([['product' => $listing->product, 'quantity' => null]])
            : $listing->components->filter(fn ($c) => $c->product)->map(fn ($c) => ['product' => $c->product, 'quantity' => (int) $c->quantity]);
        $names = ProductNameLookup::names($products->pluck('product.id'));

        return [
            'seller_sku' => $listing->seller_sku,
            'item_id' => (string) $listing->item_id,
            'variant_id' => (string) $listing->variant_id,
            // null: not linked
            'link' => $products->isEmpty() ? null : [
                'type' => $listing->product ? 'single' : 'bundle',
                'pack_quantity' => $listing->product ? $listing->pack_quantity : null,
                'match_method' => $listing->match_method,
                'products' => $products->map(fn (array $p) => [
                    'id' => $p['product']->id,
                    'sku' => $p['product']->sku,
                    'name' => $names[$p['product']->id] ?? null,
                    'quantity' => $p['quantity'],
                ])->values()->all(),
            ],
            'can_edit' => (bool) $request->user()?->hasPermission('products', 'edit_products'),
        ];
    }

    private function detailOf(MarketplaceListing $listing): ?MarketplaceListingDetail
    {
        return $this->details->find($listing->shop, (string) $listing->item_id);
    }

    private function marketplaceCategory(string $platform, ?MarketplaceListingDetail $detail): ?Model
    {
        $id = $detail?->category_id;

        return $id && ctype_digit((string) $id) ? (self::CATEGORY_MODELS[$platform])::find((int) $id) : null;
    }

    /** by the item's brand id, else (Lazada reports the name only) by its exact name */
    private function marketplaceBrand(string $platform, ?MarketplaceListingDetail $detail): ?Model
    {
        $model = self::BRAND_MODELS[$platform];
        $id = (string) ($detail?->brand_id ?? '');
        if (ctype_digit($id) && $id !== '0' && ($found = $model::find((int) $id))) {
            return $found;
        }
        $name = trim((string) $detail?->brand_name);

        return $name !== '' ? $model::whereRaw('lower(name) = ?', [mb_strtolower($name)])->orderBy('id')->first() : null;
    }

    private function marketplacePath(Model $category): string
    {
        $names = [];
        $seen = [];
        for ($node = $category; $node && ! isset($seen[$node->getKey()]); $node = $node->parent_id ? $node::find($node->parent_id) : null) {
            $seen[$node->getKey()] = true;
            array_unshift($names, $node->name_th ?? $node->name);
        }

        return implode(' > ', $names);
    }

    /**
     * @return list<array{id: int, name: string, path: string}>
     */
    private function boundCategories(string $platform, int $marketplaceCategoryId): array
    {
        $bound = Category::query()->without('translations')
            ->where("{$platform}_category_id", $marketplaceCategoryId)
            ->orderBy('name')
            ->get(['id', 'parent_id', 'name']);
        if ($bound->isEmpty()) {
            return [];
        }
        $all = Category::query()->without('translations')->get(['id', 'parent_id', 'name'])->keyBy('id');

        return $bound->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name, 'path' => $this->pimPath($all, $c->id)])->values()->all();
    }

    /** @param  Collection<int, Category>  $all */
    private function pimPath(Collection $all, int $id): string
    {
        $names = [];
        $seen = [];
        for ($node = $all->get($id); $node && ! isset($seen[$node->id]); $node = $node->parent_id ? $all->get($node->parent_id) : null) {
            $seen[$node->id] = true;
            array_unshift($names, $node->name);
        }

        return implode(' > ', $names);
    }

    private function authorizeShop(Request $request, MarketplaceListing $listing): string
    {
        $listing->loadMissing('shop.platform');
        if (! $listing->shop || ! $request->user()?->canAccessShop($listing->shop)) {
            abort(403);
        }

        return MarketplaceListingFetcherResolver::platformKey($listing->shop) ?? (string) $listing->platform;
    }

    private function canEdit(Request $request, string $platform, string $what): bool
    {
        return (bool) $request->user()?->hasPermission("marketplace_{$platform}", "edit_{$what}_mapping_{$platform}");
    }

    private function authorizeEdit(Request $request, string $platform, string $what): void
    {
        if (! in_array($platform, self::EDITABLE, true)) {
            abort(response()->json(['message' => 'ผูกของ WooCommerce ที่หน้าจับคู่หมวดหมู่ / แบรนด์ WooCommerce'], 422));
        }
        if (! $this->canEdit($request, $platform, $what)) {
            abort(403);
        }
    }
}
