<?php

namespace App\Services\Marketplace\Listings;

use App\Http\Controllers\Catalog\LazadaAttributeMappingController;
use App\Http\Controllers\Catalog\ShopeeAttributeMappingController;
use App\Http\Controllers\Catalog\TikTokAttributeMappingController;
use App\Models\Brand;
use App\Models\Category;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaBrand;
use App\Models\LazadaCategory;
use App\Models\LazadaCategoryAttribute;
use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeAttributeMapping;
use App\Models\ShopeeBrand;
use App\Models\ShopeeCategory;
use App\Models\ShopeeCategoryAttribute;
use App\Models\TikTokAttribute;
use App\Models\TikTokAttributeMapping;
use App\Models\TikTokBrand;
use App\Models\TikTokCategory;
use App\Models\TikTokCategoryAttribute;
use App\Models\WooCommerceAttributeMapping;
use App\Models\WooCommerceBrand;
use App\Models\WooCommerceCategory;
use App\Services\Lazada\LazadaProductSyncService;
use App\Services\Marketplace\ResolvesProductAttributeValues;
use App\Services\Shopee\ShopeeProductSyncService;
use App\Services\TikTok\TikTokProductSyncService;
use App\Services\WooCommerce\WooCommerceSiteMappings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * สร้างสินค้าใหม่บนหน้าร้าน (OnlineProductCreateController): what a product not on a shop yet needs
 * before it can be made there —
 *  - the PIM categories / brands bound to the shop's platform (WooCommerce: to the shop's site),
 *    and the platform's category / brand one of them is bound to;
 *  - the platform category's attributes, with their options (the {platform}_category_attributes
 *    the attribute-mapping pages sync; a category never synced is synced from the platform here,
 *    a read). WooCommerce categories have none;
 *  - the draft's first values, from the PIM product as a push would read them (the attribute
 *    mappings): name, description, price, size, images and, where the platform's push can say,
 *    the category's attributes. A value PIM has none for stays empty.
 */
class NewOnlineProduct
{
    use ResolvesProductAttributeValues;

    public const PLATFORMS = ['lazada', 'shopee', 'tiktok', 'woocommerce'];

    /**
     * Lazada attributes the page has its own fields for (ListingBindingStatus::FIXED_ATTRIBUTES, and
     * the description), and the image / video ones it doesn't edit
     */
    private const LAZADA_OWN_FIELDS = [
        'name', 'short_description', 'description', 'brand', 'SellerSku', 'price', 'special_price', 'quantity',
        'package_weight', 'package_length', 'package_width', 'package_height', '__images__', 'images', 'video',
        'special_from_date', 'special_to_date', 'color_thumbnail',
    ];

    private const LAZADA_TYPES = [
        'text' => ['text', false], 'numeric' => ['number', false], 'richText' => ['html', false], 'date' => ['date', false],
        'singleSelect' => ['select', false], 'multiSelect' => ['multiselect', false],
        'enumInput' => ['select', true], 'multiEnumInput' => ['multiselect', true],
    ];

    /** Shopee's input_type: 1 SINGLE_DROP_DOWN, 2 SINGLE_COMBO_BOX, 3 FREE_TEXT_FILED, 4 MULTI_DROP_DOWN, 5 MULTI_COMBO_BOX */
    private const SHOPEE_TYPES = [1 => ['select', false], 2 => ['select', true], 3 => ['text', false], 4 => ['multiselect', false], 5 => ['multiselect', true]];

    private const MAPPING_MODELS = [
        'lazada' => LazadaAttributeMapping::class,
        'shopee' => ShopeeAttributeMapping::class,
        'tiktok' => TikTokAttributeMapping::class,
        'woocommerce' => WooCommerceAttributeMapping::class,
    ];

    public function __construct(private readonly WooCommerceSiteMappings $woo) {}

    public static function platformOf(SalesPlatformShop $shop): ?string
    {
        // as everywhere else: by the platform's name (MarketplaceListingFetcherResolver)
        $key = MarketplaceListingFetcherResolver::platformKey($shop);

        return in_array($key, self::PLATFORMS, true) ? $key : null;
    }

    // ---- categories / brands bound to the shop's platform ----

    /** the PIM categories bound to the shop's platform: a query to search in */
    public function boundCategories(SalesPlatformShop $shop, string $platform): Builder
    {
        if ($platform === 'woocommerce') {
            return Category::query()->whereIn('id', $shop->woocommerce_site_id ? $this->woo->categoryMap($shop->woocommerce_site_id)->keys()->all() : []);
        }

        return Category::query()->whereNotNull("{$platform}_category_id");
    }

    public function boundBrands(SalesPlatformShop $shop, string $platform): Builder
    {
        if ($platform === 'woocommerce') {
            return Brand::query()->whereIn('id', $shop->woocommerce_site_id ? $this->woo->brandMap($shop->woocommerce_site_id)->keys()->all() : []);
        }

        return Brand::query()->whereNotNull("{$platform}_brand_id");
    }

    /**
     * Every PIM category and brand bound to the shop's platform, with the platform's own one beside it
     * (the create dialog's "which are bound" info).
     *
     * @return array{categories: list<array{code: string, name: string, platform: string}>, brands: list<array{code: string, name: string, platform: string}>}
     */
    public function boundList(SalesPlatformShop $shop, string $platform): array
    {
        $out = [];
        foreach (['categories' => [Category::class, 'category'], 'brands' => [Brand::class, 'brand']] as $key => [$model, $kind]) {
            $map = $platform === 'woocommerce'
                ? ($shop->woocommerce_site_id ? ($kind === 'category' ? $this->woo->categoryMap($shop->woocommerce_site_id) : $this->woo->brandMap($shop->woocommerce_site_id))->all() : [])
                : $model::query()->whereNotNull("{$platform}_{$kind}_id")->pluck("{$platform}_{$kind}_id", 'id')->all();
            $platformModel = match ([$platform, $kind]) {
                ['lazada', 'category'] => LazadaCategory::class, ['shopee', 'category'] => ShopeeCategory::class,
                ['tiktok', 'category'] => TikTokCategory::class, ['woocommerce', 'category'] => WooCommerceCategory::class,
                ['lazada', 'brand'] => LazadaBrand::class, ['shopee', 'brand'] => ShopeeBrand::class,
                ['tiktok', 'brand'] => TikTokBrand::class, ['woocommerce', 'brand'] => WooCommerceBrand::class,
            };
            $names = $map === [] ? collect() : $platformModel::query()->withoutGlobalScopes()
                ->whereIn('id', array_values(array_unique(array_map('strval', $map))))
                ->get()->mapWithKeys(fn ($r) => [(string) $r->id => (($r->name_th ?? null) ?: $r->name)]);
            $out[$key] = $model::query()->whereIn('id', array_keys($map))->orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn ($r) => [
                    'code' => (string) $r->code,
                    'name' => (string) $r->name,
                    'platform' => (string) ($names[(string) $map[$r->id]] ?? $map[$r->id]),
                ])->values()->all();
        }

        return $out;
    }

    public function platformCategoryId(SalesPlatformShop $shop, string $platform, Category $category): ?string
    {
        $id = $platform === 'woocommerce'
            ? ($shop->woocommerce_site_id ? $this->woo->categoryMap($shop->woocommerce_site_id, [$category->id])->get($category->id) : null)
            : $category->{"{$platform}_category_id"};

        return $id ? (string) $id : null;
    }

    public function platformBrandId(SalesPlatformShop $shop, string $platform, Brand $brand): ?string
    {
        $id = $platform === 'woocommerce'
            ? ($shop->woocommerce_site_id ? $this->woo->brandMap($shop->woocommerce_site_id, [$brand->id])->get($brand->id) : null)
            : $brand->{"{$platform}_brand_id"};

        return $id ? (string) $id : null;
    }

    /** the platform's own name of a category: with its parents ("Tools > Power Tools > Drills") where the tree has them */
    public function platformCategoryName(string $platform, string $id): ?string
    {
        $model = match ($platform) {
            'lazada' => LazadaCategory::class,
            'shopee' => ShopeeCategory::class,
            'tiktok' => TikTokCategory::class,
            'woocommerce' => WooCommerceCategory::class,
        };
        $names = [];
        for ($i = 0, $next = $id; $next && $i < 8; $i++) {
            $row = $model::query()->withoutGlobalScopes()->find($next);
            if (! $row) {
                break;
            }
            array_unshift($names, ($row->name_th ?? null) ?: $row->name);
            $next = $row->parent_id ?: null;
        }

        return $names ? implode(' > ', $names) : null;
    }

    public function platformBrandName(string $platform, ?string $id): ?string
    {
        if (! $id) {
            return null;
        }
        $model = match ($platform) {
            'lazada' => LazadaBrand::class,
            'shopee' => ShopeeBrand::class,
            'tiktok' => TikTokBrand::class,
            'woocommerce' => WooCommerceBrand::class,
        };

        return $model::query()->withoutGlobalScopes()->find($id)?->name;
    }

    /** the first of the product's categories bound to the shop's platform, and its brand (pbrand) if bound */
    public function suggestions(Product $product, SalesPlatformShop $shop, string $platform): array
    {
        $category = $this->boundCategories($shop, $platform)
            ->whereIn('id', $product->categories()->pluck('categories.id'))
            ->orderBy('id')
            ->first(['id', 'code', 'name']);
        $code = $this->attributeValue($product, 'pbrand', null);
        $brand = $code ? $this->boundBrands($shop, $platform)->where('code', $code)->first(['id', 'code', 'name']) : null;

        return [
            'category' => $category ? ['id' => $category->id, 'code' => $category->code, 'name' => $category->name] : null,
            'brand' => $brand ? ['id' => $brand->id, 'code' => $brand->code, 'name' => $brand->name] : null,
        ];
    }

    // ---- the platform category's attributes ----

    /**
     * @return list<array{key: string, id: string, name: string, mandatory: bool, type: string, custom: bool, options: list<array{value: string, label: string}>}>
     */
    public function attributes(string $platform, string $categoryId): array
    {
        $list = match ($platform) {
            'shopee' => $this->shopeeAttributes((int) $categoryId),
            'lazada' => $this->lazadaAttributes((int) $categoryId),
            'tiktok' => $this->tiktokAttributes((int) $categoryId),
            default => [],
        };
        // the ones that must be filled first
        usort($list, fn ($a, $b) => [$b['mandatory'], $a['name']] <=> [$a['mandatory'], $b['name']]);

        return $list;
    }

    /** the category's attributes were synced from the platform (some row for it) */
    public function attributesSynced(string $platform, string $categoryId): bool
    {
        return match ($platform) {
            'shopee' => ShopeeCategoryAttribute::where('category_id', (int) $categoryId)->exists(),
            'lazada' => LazadaCategoryAttribute::where('category_id', (int) $categoryId)->exists(),
            'tiktok' => TikTokCategoryAttribute::where('category_id', (int) $categoryId)->exists(),
            default => true,
        };
    }

    /**
     * Syncs the category's attributes from the platform (a read) — what the attribute-mapping
     * pages' "sync attributes" does.
     *
     * @throws RuntimeException the platform said no
     */
    public function syncAttributes(string $platform, string $categoryId): void
    {
        [$controller, $method, $param] = match ($platform) {
            'shopee' => [ShopeeAttributeMappingController::class, 'syncShopeeAttributesForCategory', 'shopee_category_id'],
            'lazada' => [LazadaAttributeMappingController::class, 'syncLazadaAttributesForCategory', 'lazada_category_id'],
            'tiktok' => [TikTokAttributeMappingController::class, 'syncTikTokAttributesForCategory', 'tiktok_category_id'],
            default => [null, null, null],
        };
        if (! $controller) {
            return;
        }
        $response = app($controller)->{$method}(Request::create('/', 'POST', [$param => (int) $categoryId]));
        if ($response instanceof JsonResponse && $response->getStatusCode() >= 400) {
            throw new RuntimeException((string) ($response->getData(true)['message'] ?? 'ดึงแอตทริบิวต์ของหมวดหมู่ไม่สำเร็จ'));
        }
    }

    private function shopeeAttributes(int $categoryId): array
    {
        $rows = ShopeeCategoryAttribute::where('category_id', $categoryId)->get(['shopee_attribute_id', 'mandatory']);
        $attributes = ShopeeAttribute::whereIn('id', $rows->pluck('shopee_attribute_id'))->get()->keyBy('id');
        $out = [];
        foreach ($rows as $row) {
            $a = $attributes->get($row->shopee_attribute_id);
            if (! $a) {
                continue;
            }
            [$type, $custom] = self::SHOPEE_TYPES[(int) $a->input_type] ?? ['text', false];
            $options = collect($this->list($a->options))->map(function ($o) {
                $th = collect($o['multi_lang'] ?? [])->first(fn ($l) => is_array($l) && ($l['language'] ?? '') === 'th')['value'] ?? null;

                return ['value' => (string) ($o['value_id'] ?? ''), 'label' => (string) ($th ?: ($o['original_value_name'] ?? $o['name'] ?? $o['value_id'] ?? ''))];
            })->filter(fn ($o) => $o['value'] !== '')->values()->all();
            $out[] = $this->attribute((string) $a->id, (string) $a->name, (bool) $row->mandatory, $options ? $type : 'text', $custom || ! $options, $options);
        }

        return $out;
    }

    private function lazadaAttributes(int $categoryId): array
    {
        $rows = LazadaCategoryAttribute::where('category_id', $categoryId)
            ->whereNotIn('lazada_attribute_name', self::LAZADA_OWN_FIELDS)
            ->get(['lazada_attribute_name', 'mandatory']);
        $attributes = LazadaAttribute::whereIn('name', $rows->pluck('lazada_attribute_name'))->get()->keyBy('name');
        $out = [];
        foreach ($rows as $row) {
            $a = $attributes->get($row->lazada_attribute_name);
            if (! $a || ! isset(self::LAZADA_TYPES[$a->input_type])) {
                continue; // an image attribute, or a type the page can't edit
            }
            [$type, $custom] = self::LAZADA_TYPES[$a->input_type];
            // Lazada takes an option by its name
            $options = collect($this->list($a->options))
                ->map(fn ($o) => ['value' => (string) ($o['name'] ?? ''), 'label' => (string) ($o['name'] ?? '')])
                ->filter(fn ($o) => $o['value'] !== '')->unique('value')->values()->all();
            $selects = in_array($type, ['select', 'multiselect'], true);
            $out[] = $this->attribute((string) $a->name, (string) ($a->label_th ?: $a->label ?: $a->name), (bool) $row->mandatory, $selects && ! $options ? 'text' : $type, $custom || ($selects && ! $options), $options);
        }

        return $out;
    }

    private function tiktokAttributes(int $categoryId): array
    {
        $rows = TikTokCategoryAttribute::where('category_id', $categoryId)->get(['tiktok_attribute_id', 'mandatory']);
        $attributes = TikTokAttribute::whereIn('id', $rows->pluck('tiktok_attribute_id')->map(fn ($id) => (string) $id))->get()->keyBy('id');
        $out = [];
        foreach ($rows as $row) {
            $a = $attributes->get((string) $row->tiktok_attribute_id);
            if (! $a) {
                continue;
            }
            $options = collect($this->list($a->options))
                ->map(fn ($o) => ['value' => (string) ($o['id'] ?? ''), 'label' => (string) ($o['name'] ?? $o['id'] ?? '')])
                ->filter(fn ($o) => $o['value'] !== '')->values()->all();
            $type = $options ? ($a->is_multiple_selection ? 'multiselect' : 'select') : 'text';
            $out[] = $this->attribute((string) $a->id, (string) $a->name, (bool) $row->mandatory, $type, (bool) $a->is_customizable || ! $options, $options);
        }

        return $out;
    }

    /** a value the page keeps for the attribute is one it takes: an option of a select (several: a JSON list), unless it takes its own */
    public function isValueOf(array $attribute, string $value): bool
    {
        if (! in_array($attribute['type'], ['select', 'multiselect'], true) || $attribute['custom']) {
            return true;
        }
        $values = $attribute['type'] === 'multiselect' ? json_decode($value, true) : [$value];
        if (! is_array($values) || ! array_is_list($values)) {
            return false;
        }
        $options = array_column($attribute['options'], 'value');

        return collect($values)->every(fn ($v) => is_scalar($v) && in_array((string) $v, $options, true));
    }

    private function attribute(string $id, string $name, bool $mandatory, string $type, bool $custom, array $options): array
    {
        return ['key' => 'attr:'.$id, 'id' => $id, 'name' => $name, 'mandatory' => $mandatory, 'type' => $type, 'custom' => $custom, 'options' => $options];
    }

    /** @return list<array<string, mixed>> */
    private function list(mixed $value): array
    {
        if (is_string($value)) {
            $value = json_decode($value, true);
        }

        return is_array($value) ? array_values(array_filter($value, 'is_array')) : [];
    }

    // ---- the draft's first values, from PIM ----

    /**
     * @param  list<array{key: string, id: string, type: string, custom: bool, options: list<array{value: string, label: string}>}>  $attributes  the category's
     * @return array<string, string>
     */
    public function prefill(Product $product, SalesPlatformShop $shop, string $platform, string $categoryId, array $attributes): array
    {
        $values = [];
        try {
            $mappings = self::MAPPING_MODELS[$platform]::with('attribute')->orderBy('sort_order')->get();
            $channelId = $shop->channel_id;
            foreach (['name', 'description'] as $field) {
                $values[$field] = $this->resolveMappedField($mappings, $field, $product, $channelId, 'th');
            }
            foreach (['price', 'weight', 'length', 'width', 'height'] as $field) {
                $values[$field] = $this->number($this->resolveMappedField($mappings, $field, $product, $channelId));
            }
            $images = array_slice($this->resolveProductImageUrls($product, $channelId), 0, OnlineProductFields::MAX_IMAGES[$platform] ?? 9);
            $values['images'] = $images ? OnlineProductFields::encodeImages($images) : null;
        } catch (\Throwable $e) {
            Log::warning('New online product: reading PIM values failed', ['product' => $product->id, 'error' => $e->getMessage()]);
        }

        try {
            $values += $this->prefillAttributes($product, $shop, $platform, $categoryId, $attributes, $values);
        } catch (\Throwable $e) {
            Log::warning('New online product: reading PIM attribute values failed', ['product' => $product->id, 'error' => $e->getMessage()]);
        }
        if ($platform === 'shopee') {
            $values += ['condition' => 'NEW', 'pre_order' => '0'];
        }

        return array_filter($values, fn ($v) => $v !== null && $v !== '');
    }

    /** what the platform's push would send for the category's attributes, as the page keys them */
    private function prefillAttributes(Product $product, SalesPlatformShop $shop, string $platform, string $categoryId, array $attributes, array &$values): array
    {
        if ($attributes === [] || $platform === 'woocommerce') {
            return [];
        }
        $byId = collect($attributes)->keyBy('id');
        $out = [];
        if ($platform === 'lazada') {
            $pim = LazadaProductSyncService::forShop($shop)->bulkEditValues($product, $shop);
            if (empty($values['description']) && is_string($pim['attributes']['description']['wire_value'] ?? null)) {
                $values['description'] = $pim['attributes']['description']['wire_value'];
            }
            foreach ($pim['attributes'] ?? [] as $name => $result) {
                if ($byId->has((string) $name)) {
                    $out['attr:'.$name] = $this->asPageValue($byId->get((string) $name), $result['wire_value'] ?? null, byLabel: false);
                }
            }
        } elseif ($platform === 'tiktok') {
            $pim = TikTokProductSyncService::forShop($shop)->bulkEditValues($product, $shop);
            foreach ($pim['attributes'] ?? [] as $id => $names) {
                if ($byId->has((string) $id)) {
                    $out['attr:'.$id] = $this->asPageValue($byId->get((string) $id), $names, byLabel: true);
                }
            }
        } elseif ($platform === 'shopee') {
            // the push's own attribute list for this category (set on the product in memory only, as
            // ListingPayloadPreview does) — reads the category's attribute tree from Shopee
            $product = clone $product;
            $product->shopee_category_id = (int) $categoryId;
            $payload = ShopeeProductSyncService::forShop($shop)->previewPayload($product, $shop)['payload'];
            foreach ($payload['attribute_list'] ?? [] as $a) {
                $id = (string) ($a['attribute_id'] ?? '');
                if (! $byId->has($id)) {
                    continue;
                }
                $picked = collect($a['attribute_value_list'] ?? [])
                    ->map(fn ($v) => ! empty($v['value_id']) ? (string) $v['value_id'] : (string) ($v['original_value_name'] ?? ''))
                    ->filter(fn ($v) => $v !== '')->values()->all();
                $out['attr:'.$id] = $this->asPageValue($byId->get($id), $picked, byLabel: false);
            }
        }

        return array_filter($out, fn ($v) => $v !== null && $v !== '');
    }

    /**
     * A value as the page keeps it: text as is; an option by its value (a label, when $byLabel, is
     * looked up); several options as a JSON list. One that isn't an option stays only where the
     * attribute takes values of its own.
     */
    private function asPageValue(array $attribute, mixed $value, bool $byLabel): ?string
    {
        if (is_string($value) && $attribute['type'] === 'multiselect' && str_contains($value, ',')) {
            $value = explode(',', $value);
        }
        $items = collect(is_array($value) ? $value : (is_scalar($value) && (string) $value !== '' ? [$value] : []))
            ->filter(fn ($v) => is_scalar($v) && trim((string) $v) !== '')->map(fn ($v) => trim((string) $v));
        if ($items->isEmpty()) {
            return null;
        }
        if (! in_array($attribute['type'], ['select', 'multiselect'], true)) {
            return $items->implode(', ');
        }
        $options = collect($attribute['options']);
        $picked = $items->map(function ($v) use ($options, $byLabel, $attribute) {
            $found = $options->first(fn ($o) => $byLabel ? mb_strtolower($o['label']) === mb_strtolower($v) : $o['value'] === $v)
                ?? $options->first(fn ($o) => mb_strtolower($o['label']) === mb_strtolower($v));

            return $found['value'] ?? ($attribute['custom'] ? $v : null);
        })->filter()->unique()->values();
        if ($picked->isEmpty()) {
            return null;
        }

        return $attribute['type'] === 'multiselect' ? json_encode($picked->all(), JSON_UNESCAPED_UNICODE) : $picked->first();
    }

    private function number(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $clean = str_replace([',', ' '], '', $value);

        return is_numeric($clean) ? $clean : null;
    }
}
