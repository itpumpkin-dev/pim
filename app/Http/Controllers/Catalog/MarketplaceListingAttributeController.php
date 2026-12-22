<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaCategory;
use App\Models\MarketplaceListing;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeAttributeMapping;
use App\Models\ShopeeCategory;
use App\Models\TikTokAttribute;
use App\Models\TikTokAttributeMapping;
use App\Models\TikTokCategory;
use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailService;
use App\Services\Marketplace\Listings\ListingBindingStatus;
use App\Services\Marketplace\Listings\ListingPayloadPreview;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

/**
 * The "แอตทริบิวต์ / Payload" tab of the "จัดการ" dialog (ค้นหารายการสินค้ามาร์เกตเพลส),
 * one shape for Lazada / Shopee / TikTok:
 *
 *  - attributes: the attributes of the listing's category on the platform (PIM's synced copy),
 *    each with the PIM attribute mapped to it, its option mappings (select types) and the value
 *    PIM would send for the linked product now;
 *  - payload fields: the platform's fixed push fields (name / price / qty / weight / …) with the
 *    PIM attributes mapped to them and the value that would be sent;
 *  - the whole preview payload and what a push would still stop on (ListingPayloadPreview).
 *
 * Read here, per platform, from the same queries as the category mapping pages
 * ({Platform}AttributeMappingController::{platform}AttributesForCategory()). Saving goes to those
 * controllers' own endpoints (attributes/{platform}-mapping, …/options), with their validation,
 * permission (edit_attribute_mapping_{platform}) and audit — the mappings are the platform's,
 * shared by every category and product.
 */
class MarketplaceListingAttributeController extends Controller
{
    private const PLATFORMS = ['lazada', 'shopee', 'tiktok'];

    /** @var array<string, class-string> */
    private const CATEGORY_MODELS = ['lazada' => LazadaCategory::class, 'shopee' => ShopeeCategory::class, 'tiktok' => TikTokCategory::class];

    /** @var array<string, class-string> */
    private const MAPPING_MODELS = ['lazada' => LazadaAttributeMapping::class, 'shopee' => ShopeeAttributeMapping::class, 'tiktok' => TikTokAttributeMapping::class];

    /** the fixed push fields each platform takes from a mapped PIM attribute, and where they sit in its payload */
    private const PAYLOAD_FIELDS = [
        'lazada' => [
            'name' => 'attributes.name',
            'price' => 'skus.0.price',
            'qty' => 'skus.0.quantity',
            'weight' => 'skus.0.package_weight',
            'length' => 'skus.0.package_length',
            'width' => 'skus.0.package_width',
            'height' => 'skus.0.package_height',
            'video' => 'attributes.video',
        ],
        'shopee' => [
            'name' => 'item_name',
            'description' => 'description',
            'price' => 'original_price',
            'qty' => 'seller_stock.0.stock',
            'weight' => 'weight',
            'length' => 'dimension.package_length',
            'width' => 'dimension.package_width',
            'height' => 'dimension.package_height',
            'video' => 'video_upload_id.0',
        ],
        'tiktok' => [
            'name' => 'title',
            'description' => 'description',
            'price' => 'skus.0.price.amount',
            'qty' => 'skus.0.inventory.0.quantity',
            'weight' => 'package_weight.value',
            'length' => 'package_dimensions.length',
            'width' => 'package_dimensions.width',
            'height' => 'package_dimensions.height',
            'video' => 'video.id',
        ],
    ];

    private const FIELD_LABELS = [
        'name' => 'ชื่อสินค้า',
        'description' => 'คำอธิบาย',
        'price' => 'ราคา',
        'qty' => 'สต็อก',
        'weight' => 'น้ำหนัก (กก.)',
        'length' => 'ความยาว (ซม.)',
        'width' => 'ความกว้าง (ซม.)',
        'height' => 'ความสูง (ซม.)',
        'video' => 'วิดีโอ',
    ];

    public function __construct(
        private readonly MarketplaceListingDetailService $details,
        private readonly ListingPayloadPreview $preview,
    ) {}

    public function show(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $listing->loadMissing('shop.platform');
        if (! $listing->shop || ! $request->user()?->canAccessShop($listing->shop)) {
            abort(403);
        }
        $platform = MarketplaceListingFetcherResolver::platformKey($listing->shop) ?? (string) $listing->platform;
        if (! in_array($platform, self::PLATFORMS, true)) {
            return response()->json(['platform' => $platform, 'supported' => false]);
        }

        $detail = $this->details->fetch($listing->shop, (string) $listing->item_id);
        $categoryId = $detail?->category_id && ctype_digit((string) $detail->category_id) ? (int) $detail->category_id : null;
        $category = $categoryId ? (self::CATEGORY_MODELS[$platform])::find($categoryId) : null;

        // what would be sent now (needs the listing linked to one PIM product)
        $preview = null;
        $previewError = null;
        if ($listing->product) {
            try {
                $preview = $this->preview->preview($listing);
            } catch (Throwable $e) {
                report($e);
                $previewError = 'สร้าง Payload ไม่สำเร็จ: '.$e->getMessage();
            }
        } elseif ($listing->components()->exists()) {
            // a push sends one PIM product; a bundle is several
            $previewError = 'รายการนี้ผูกเป็นชุดรวมหลายสินค้า — ไม่มีค่าที่จะส่งของสินค้าเดียวให้ดู';
        } else {
            $previewError = 'รายการนี้ยังไม่ได้ผูกกับสินค้าใน PIM — ผูกที่แท็บทั่วไปก่อน จึงจะเห็นค่าที่จะส่ง';
        }
        $payload = $preview['payload'] ?? null;

        $attributes = $category ? $this->categoryAttributes($platform, (int) $category->getKey(), $payload) : [];

        return response()->json([
            'platform' => $platform,
            'supported' => true,
            'can_edit' => (bool) $request->user()?->hasPermission("marketplace_{$platform}", "edit_attribute_mapping_{$platform}"),
            // null: the item's category is unknown or not in PIM's copy of the platform's tree
            'category' => $category ? ['id' => (string) $category->getKey(), 'name' => $category->name_th ?? $category->name] : null,
            'listing_category_id' => $categoryId ? (string) $categoryId : null,
            'attributes' => $attributes,
            'payload_fields' => $this->payloadFields($platform, $payload),
            // the PIM options of every select-type PIM attribute mapped here, for the option mappings
            // every PIM attribute already mapped on this platform => where: one PIM attribute has one
            // mapping, so choosing it elsewhere moves it
            'taken' => $this->taken($platform),
            'pim_options' => $this->pimOptions(collect($attributes)->filter(fn ($a) => $a['select'] && $a['mapped'])->pluck('mapped.id')->unique()->values()->all()),
            'preview' => $preview ? [
                'product' => $preview['product'],
                'category_source' => $preview['category_source'],
                'problems' => $preview['problems'],
                'payload' => $payload,
            ] : null,
            'preview_error' => $previewError,
        ]);
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return list<array<string, mixed>>
     */
    private function categoryAttributes(string $platform, int $categoryId, ?array $payload): array
    {
        $rows = match ($platform) {
            'lazada' => app(LazadaAttributeMappingController::class)->lazadaAttributesForCategory($categoryId),
            'shopee' => app(ShopeeAttributeMappingController::class)->shopeeAttributesForCategory($categoryId),
            'tiktok' => app(TikTokAttributeMappingController::class)->tiktokAttributesForCategory($categoryId),
        };
        $rows = $rows->getData(true)['data'] ?? [];
        $mappedTypes = Attribute::whereIn('id', collect($rows)->pluck('mapped.id')->filter()->unique())->pluck('type', 'id');

        $out = collect($rows)->map(function (array $row) use ($platform, $payload, $mappedTypes) {
            $key = $platform === 'lazada' ? (string) $row['name'] : (string) $row['id'];
            $options = collect($row['options'] ?? [])->map(fn ($o) => ['value' => (string) $o['value'], 'label' => (string) $o['label']])->values();
            [$select, $multi, $pimTypes, $typeLabel] = $this->kind($platform, $row);

            return [
                'key' => $key,
                'label' => (string) ($platform === 'lazada' ? ($row['label'] ?: $row['name']) : $row['name']),
                // Lazada's own field name, shown under the label
                'code' => $platform === 'lazada' ? (string) $row['name'] : $key,
                'type' => $typeLabel,
                'mandatory' => (bool) $row['mandatory'],
                // false: a type the platform's mapping endpoint refuses (Lazada: e.g. a package field)
                'mappable' => $platform !== 'lazada' || in_array((string) $row['input_type'], ListingBindingStatus::LAZADA_MAPPABLE, true),
                // filled by a push from its fixed fields (payload fields), not from an attribute mapping
                'fixed' => in_array($key, ListingBindingStatus::FIXED_ATTRIBUTES[$platform], true),
                'select' => $select,
                'multi' => $multi,
                // the PIM attribute types the platform's mapping endpoint accepts here (null: any)
                'pim_types' => $pimTypes,
                'options' => $options->all(),
                'mapped' => $row['mapped'] ? $row['mapped'] + ['type' => $mappedTypes[$row['mapped']['id']] ?? null] : null,
                'mapping_id' => $row["{$platform}_attribute_mapping_id"] ?? null,
                'option_mappings' => collect($row['option_mappings'] ?? [])->map(fn ($m) => [
                    'attribute_option_id' => (int) $m['attribute_option_id'],
                    'value' => (string) $m["{$platform}_option_value"],
                ])->values()->all(),
                // what PIM would send for this attribute now (null: nothing / no preview)
                'value' => $payload === null ? null : $this->attributeValue($platform, $key, $payload, $options->pluck('label', 'value')->all()),
            ];
        });

        // mandatory first, then by label — the order the platform's own form shows them in
        return $out->sortBy(fn ($a) => [$a['mandatory'] ? 0 : 1, mb_strtolower($a['label'])])->values()->all();
    }

    /**
     * @return array{0: bool, 1: bool, 2: list<string>|null, 3: string}
     */
    private function kind(string $platform, array $row): array
    {
        if ($platform === 'lazada') {
            $type = (string) $row['input_type'];
            $multi = in_array($type, ['multiSelect', 'multiEnumInput'], true);
            $select = $multi || in_array($type, ['singleSelect', 'enumInput'], true);

            return [$select, $multi, $type === 'img' ? ['image', 'file'] : ($select ? [$multi ? 'multiselect' : 'select'] : null), $type];
        }
        if ($platform === 'shopee') {
            $type = (int) $row['input_type'];
            $multi = in_array($type, [4, 5], true);
            $select = $multi || in_array($type, [1, 2], true);
            $labels = [1 => 'ตัวเลือกเดียว', 2 => 'ตัวเลือกเดียว / พิมพ์เอง', 3 => 'ข้อความ', 4 => 'หลายตัวเลือก', 5 => 'หลายตัวเลือก / พิมพ์เอง'];

            return [$select, $multi, $select ? [$multi ? 'multiselect' : 'select'] : null, $labels[$type] ?? (string) $type];
        }
        $select = ! ($row['is_customizable'] ?? true);
        $multi = (bool) ($row['is_multiple_selection'] ?? false);

        return [$select, $select && $multi, $select ? [$multi ? 'multiselect' : 'select'] : null, $select ? ($multi ? 'หลายตัวเลือก' : 'ตัวเลือกเดียว') : ($multi ? 'ข้อความ (หลายค่า)' : 'ข้อความ')];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  array<string, string>  $optionLabels  option value => label
     */
    private function attributeValue(string $platform, string $key, array $payload, array $optionLabels): ?string
    {
        $label = fn ($v) => $optionLabels[(string) $v] ?? (string) $v;

        if ($platform === 'lazada') {
            $value = $payload['attributes'][$key] ?? $payload['skus'][0][$key] ?? null;

            return $value === null ? null : (is_array($value) ? implode(', ', array_map($label, $value)) : $label($value));
        }
        if ($platform === 'shopee') {
            foreach ($payload['attribute_list'] ?? [] as $entry) {
                if ((string) ($entry['attribute_id'] ?? '') === $key) {
                    return implode(', ', array_map(fn ($v) => isset($v['value_id']) && $v['value_id'] ? $label($v['value_id']) : (string) ($v['original_value_name'] ?? ''), $entry['attribute_value_list'] ?? []));
                }
            }

            return null;
        }
        foreach ($payload['product_attributes'] ?? [] as $entry) {
            if ((string) ($entry['id'] ?? '') === $key) {
                return implode(', ', array_map(fn ($v) => isset($v['id']) ? $label($v['id']) : (string) ($v['name'] ?? ''), $entry['values'] ?? []));
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     * @return list<array<string, mixed>>
     */
    private function payloadFields(string $platform, ?array $payload): array
    {
        $paths = self::PAYLOAD_FIELDS[$platform];
        $mapped = (self::MAPPING_MODELS[$platform])::query()
            ->whereIn('target_field', array_keys($paths))
            ->with('attribute:id,name,type')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('target_field');

        return collect($paths)->map(function (string $path, string $field) use ($mapped, $payload) {
            $value = $payload === null ? null : data_get($payload, $path);

            return [
                'field' => $field,
                'label' => self::FIELD_LABELS[$field] ?? $field,
                // in order: the first one with a value is sent
                'mapped' => ($mapped->get($field) ?? collect())->filter(fn ($m) => $m->attribute)
                    ->map(fn ($m) => ['id' => $m->attribute->id, 'name' => $m->attribute->name, 'type' => $m->attribute->type])->values()->all(),
                // the video is uploaded by a real push: the preview carries PIM's own URL
                'value' => $value === null || $value === '' ? null : (is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE)),
            ];
        })->values()->all();
    }

    /**
     * @return array<int, string> PIM attribute id => what it is mapped to now
     */
    private function taken(string $platform): array
    {
        $mappings = (self::MAPPING_MODELS[$platform])::query()->get();
        $column = ['lazada' => 'lazada_attribute_name', 'shopee' => 'shopee_attribute_id', 'tiktok' => 'tiktok_attribute_id'][$platform];
        $targets = $mappings->pluck($column)->filter()->unique()->values();
        $names = match ($platform) {
            'lazada' => LazadaAttribute::whereIn('name', $targets)->get(['name', 'label'])->mapWithKeys(fn ($a) => [$a->name => $a->label ?: $a->name]),
            'shopee' => ShopeeAttribute::whereIn('id', $targets)->pluck('name', 'id'),
            'tiktok' => TikTokAttribute::whereIn('id', $targets)->pluck('name', 'id'),
        };

        return $mappings->mapWithKeys(function ($m) use ($column, $names) {
            $where = $m->target_field === "{$this->platformOf($m)}_attribute"
                ? 'แอตทริบิวต์ '.($names[$m->{$column}] ?? $m->{$column})
                : 'Payload '.(self::FIELD_LABELS[$m->target_field] ?? $m->target_field);

            return [$m->attribute_id => $where];
        })->all();
    }

    private function platformOf(object $mapping): string
    {
        return array_search($mapping::class, self::MAPPING_MODELS, true) ?: '';
    }

    /**
     * @param  list<int>  $attributeIds
     * @return array<int, list<array{id: int, label: string}>>
     */
    private function pimOptions(array $attributeIds): array
    {
        if ($attributeIds === []) {
            return [];
        }

        return AttributeOption::query()
            ->whereIn('attribute_id', $attributeIds)
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->groupBy('attribute_id')
            ->map(fn ($options) => $options->map(fn (AttributeOption $o) => ['id' => $o->id, 'label' => (string) ($o->admin_label ?: $o->code)])->values()->all())
            ->all();
    }
}
