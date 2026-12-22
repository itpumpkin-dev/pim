<?php

namespace App\Services\Marketplace\Listings;

use App\Models\Brand;
use App\Models\Category;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaBrand;
use App\Models\LazadaCategoryAttribute;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingComponent;
use App\Models\MarketplaceListingDetail;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeAttributeMapping;
use App\Models\ShopeeBrand;
use App\Models\ShopeeCategoryAttribute;
use App\Models\TikTokAttribute;
use App\Models\TikTokAttributeMapping;
use App\Models\TikTokBrand;
use App\Models\TikTokCategoryAttribute;

/**
 * Whether what the "จัดการ" dialog binds is all in place for a marketplace listing (ค้นหารายการ
 * สินค้ามาร์เกตเพลส' status column, the E-Commerce work grid's rows): three things only — the PIM
 * product it is linked to (รหัสสินค้า), a PIM category bound to its marketplace category and a PIM
 * brand bound to its marketplace brand. Attributes don't count: the listing's own values are
 * edited on its online product page (OnlineProductController).
 *
 * WooCommerce binds categories / brands per site on its own pages: only the product
 * link counts there. Without the item's detail (never fetched) its category / brand are unknown.
 * All rows at once, a few queries per platform.
 */
class ListingBindingStatus
{
    public const COMPLETE = 'complete';

    public const INCOMPLETE = 'incomplete';

    /** the item's detail was never fetched: category / brand unknown */
    public const UNKNOWN = 'unknown';

    /**
     * Mandatory category attributes a push fills from its fixed fields (name, price, brand, the
     * package fields, …), not from an attribute mapping.
     */
    public const FIXED_ATTRIBUTES = [
        'lazada' => [
            // not `description`: Lazada's comes from an attribute mapping like any other attribute
            'name', 'short_description', 'brand', 'SellerSku', 'price', 'special_price', 'quantity',
            'package_weight', 'package_length', 'package_width', 'package_height', '__images__', 'images', 'video',
        ],
        'shopee' => [],
        'tiktok' => [],
    ];

    /** LazadaAttributeMappingController::MAPPABLE_INPUT_TYPES — a Lazada attribute of another type cannot be mapped */
    public const LAZADA_MAPPABLE = ['text', 'numeric', 'richText', 'date', 'img', 'singleSelect', 'multiSelect', 'enumInput', 'multiEnumInput'];

    private const BRAND_MODELS = ['lazada' => LazadaBrand::class, 'shopee' => ShopeeBrand::class, 'tiktok' => TikTokBrand::class];

    /**
     * @param  list<array{listing: MarketplaceListing, platform: string, detail: ?MarketplaceListingDetail}>  $entries
     * @return array<int, array{state: string, missing: list<string>}> by listing id
     */
    public function forListings(array $entries): array
    {
        $bundled = MarketplaceListingComponent::whereIn('marketplace_listing_id', array_map(fn ($e) => $e['listing']->id, $entries) ?: [0])
            ->distinct()
            ->pluck('marketplace_listing_id')
            ->flip();

        $byPlatform = [];
        foreach ($entries as $entry) {
            if (isset(self::BRAND_MODELS[$entry['platform']]) && $entry['detail']) {
                $byPlatform[$entry['platform']][] = $entry['detail'];
            }
        }
        $lookups = [];
        foreach ($byPlatform as $platform => $details) {
            $lookups[$platform] = $this->lookups($platform, $details);
        }

        $out = [];
        foreach ($entries as ['listing' => $listing, 'platform' => $platform, 'detail' => $detail]) {
            $missing = [];
            if (! $listing->product_id && ! isset($bundled[$listing->id])) {
                $missing[] = 'สินค้า PIM';
            }
            if (! isset(self::BRAND_MODELS[$platform])) {
                $out[$listing->id] = ['state' => $missing ? self::INCOMPLETE : self::COMPLETE, 'missing' => $missing];

                continue;
            }
            if (! $detail) {
                $out[$listing->id] = ['state' => $missing ? self::INCOMPLETE : self::UNKNOWN, 'missing' => array_merge($missing, ['ยังไม่ได้ดึงรายละเอียดจากแพลตฟอร์ม'])];

                continue;
            }
            $missing = array_merge($missing, $this->missing($lookups[$platform], $detail));
            $out[$listing->id] = ['state' => $missing ? self::INCOMPLETE : self::COMPLETE, 'missing' => $missing];
        }

        return $out;
    }

    /**
     * @param  array<string, mixed>  $lookup
     * @return list<string>
     */
    private function missing(array $lookup, MarketplaceListingDetail $detail): array
    {
        $missing = [];
        $categoryId = $this->categoryId($detail);
        if ($categoryId === null) {
            $missing[] = 'หมวดหมู่ (ไม่รู้หมวดหมู่บนแพลตฟอร์ม)';
        } elseif (! isset($lookup['bound_categories'][$categoryId])) {
            $missing[] = 'หมวดหมู่';
        }

        if (! $this->noBrand($detail)) {
            $brandId = $this->brandId($lookup, $detail);
            if ($brandId === null) {
                $missing[] = 'แบรนด์ (ยังไม่มีในระบบ)';
            } elseif (! isset($lookup['bound_brands'][$brandId])) {
                $missing[] = 'แบรนด์';
            }
        }

        return $missing;
    }

    /**
     * @param  list<MarketplaceListingDetail>  $details
     * @return array<string, mixed>
     */
    private function lookups(string $platform, array $details): array
    {
        $categoryIds = array_values(array_unique(array_filter(array_map(fn ($d) => $this->categoryId($d), $details), fn ($id) => $id !== null)));

        // ---- brands: by id, else (Lazada reports the name only) by exact name ----
        $model = self::BRAND_MODELS[$platform];
        $ids = array_values(array_unique(array_filter(array_map(fn ($d) => (string) $d->brand_id, $details), fn ($id) => ctype_digit($id) && $id !== '0')));
        $names = array_values(array_unique(array_filter(array_map(fn ($d) => mb_strtolower(trim((string) $d->brand_name)), $details))));
        $brandsById = $ids ? $model::whereIn('id', $ids)->pluck('id')->mapWithKeys(fn ($id) => [(string) $id => (string) $id])->all() : [];
        $brandsByName = [];
        if ($names) {
            foreach ($model::query()->whereRaw('lower(name) in ('.implode(',', array_fill(0, count($names), '?')).')', $names)->orderBy('id')->get(['id', 'name']) as $brand) {
                $brandsByName[mb_strtolower($brand->name)] ??= (string) $brand->id;
            }
        }
        $resolved = array_values(array_unique(array_merge(array_values($brandsById), array_values($brandsByName))));

        return [
            'bound_categories' => $categoryIds
                ? Category::whereIn("{$platform}_category_id", $categoryIds)->distinct()->pluck("{$platform}_category_id")->mapWithKeys(fn ($id) => [(int) $id => true])->all()
                : [],
            'brands_by_id' => $brandsById,
            'brands_by_name' => $brandsByName,
            'bound_brands' => $resolved
                ? Brand::whereIn("{$platform}_brand_id", $resolved)->distinct()->pluck("{$platform}_brand_id")->mapWithKeys(fn ($id) => [(string) $id => true])->all()
                : [],
        ];
    }

    /**
     * The mandatory attributes of each category (without the ones a push fills from its fixed
     * fields, and on Lazada the ones that can't be mapped), the PIM attribute mapped to each, and
     * their labels. Also for the E-Commerce work grid (WorkGridListings).
     *
     * @param  list<int>  $categoryIds
     * @return array{mandatory: array<int, list<string>>, synced: array<int, true>, mapped: array<string, int>, labels: array<string, string>}
     */
    public function mandatoryAttributes(string $platform, array $categoryIds): array
    {
        if ($categoryIds === []) {
            return ['mandatory' => [], 'synced' => [], 'mapped' => [], 'labels' => []];
        }
        [$model, $column, $mappingModel] = match ($platform) {
            'lazada' => [LazadaCategoryAttribute::class, 'lazada_attribute_name', LazadaAttributeMapping::class],
            'shopee' => [ShopeeCategoryAttribute::class, 'shopee_attribute_id', ShopeeAttributeMapping::class],
            'tiktok' => [TikTokCategoryAttribute::class, 'tiktok_attribute_id', TikTokAttributeMapping::class],
        };
        $rows = $model::whereIn('category_id', $categoryIds)->get(['category_id', $column, 'mandatory']);

        $synced = $rows->pluck('category_id')->mapWithKeys(fn ($id) => [(int) $id => true])->all();
        $fixed = self::FIXED_ATTRIBUTES[$platform];
        $required = $rows->filter(fn ($r) => $r->mandatory && ! in_array((string) $r->{$column}, $fixed, true));
        if ($platform === 'lazada') {
            $mappable = LazadaAttribute::whereIn('name', $required->pluck($column)->unique()->values())
                ->whereIn('input_type', self::LAZADA_MAPPABLE)
                ->pluck('name')
                ->flip();
            $required = $required->filter(fn ($r) => isset($mappable[$r->{$column}]));
        }

        $mandatory = [];
        foreach ($required as $r) {
            $mandatory[(int) $r->category_id][] = (string) $r->{$column};
        }
        $keys = $required->pluck($column)->unique()->values();
        $mapped = $keys->isEmpty() ? [] : $mappingModel::where('target_field', "{$platform}_attribute")
            ->whereIn($column, $keys)
            ->get([$column, 'attribute_id'])
            ->mapWithKeys(fn ($m) => [(string) $m->{$column} => (int) $m->attribute_id])
            ->all();
        $labels = match ($platform) {
            'lazada' => LazadaAttribute::whereIn('name', $keys)->get(['name', 'label'])->mapWithKeys(fn ($a) => [$a->name => $a->label ?: $a->name])->all(),
            'shopee' => ShopeeAttribute::whereIn('id', $keys)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
            'tiktok' => TikTokAttribute::whereIn('id', $keys)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
        };

        return ['mandatory' => $mandatory, 'synced' => $synced, 'mapped' => $mapped, 'labels' => $labels];
    }

    private function categoryId(MarketplaceListingDetail $detail): ?int
    {
        $id = (string) $detail->category_id;

        return ctype_digit($id) && $id !== '0' ? (int) $id : null;
    }

    /** the platform's "no brand" placeholder (Shopee: "NoBrand", id 0), or none at all: nothing to bind */
    private function noBrand(MarketplaceListingDetail $detail): bool
    {
        $name = trim((string) $detail->brand_name);
        $id = (string) $detail->brand_id;

        return ($name === '' && ($id === '' || $id === '0')) || preg_match('/^no[\s_-]*brand$/i', $name) === 1;
    }

    /** @param  array<string, mixed>  $lookup */
    private function brandId(array $lookup, MarketplaceListingDetail $detail): ?string
    {
        $id = (string) $detail->brand_id;

        return $lookup['brands_by_id'][$id] ?? $lookup['brands_by_name'][mb_strtolower(trim((string) $detail->brand_name))] ?? null;
    }
}
