<?php

namespace App\Services\Catalog;

use App\Http\Controllers\Catalog\MarketplaceAttributeMappingController;
use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\Locale;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\Product;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeAttributeMapping;
use App\Models\TikTokAttribute;
use App\Models\TikTokAttributeMapping;
use App\Models\WooCommerceAttribute;
use App\Models\WooCommerceAttributeMapping;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The product page opened from the E-Commerce work grid (?listing=): for each PIM attribute a push
 * of the product to the listing's platform reads, what the platform has for it now, next to the
 * PIM value — the fixed fields (name, description, price, stock, weight, size, video, images) and
 * every platform attribute mapped ({platform}_attribute / wc_attribute).
 *
 * The platform side is what the last sync stored (marketplace_listings and the item's
 * marketplace_listing_details) — no platform is asked. Each comparison: same / different;
 * no_platform (the sync stored none), no_pim (PIM has no value); info (shown, not compared: a
 * description a push rebuilds, images the platform re-hosts, a video, a pack's price / stock /
 * weight). Select values compare by their option labels.
 */
class ListingFieldComparison
{
    private const MAPPING_MODELS = [
        'lazada' => LazadaAttributeMapping::class,
        'shopee' => ShopeeAttributeMapping::class,
        'tiktok' => TikTokAttributeMapping::class,
        'woocommerce' => WooCommerceAttributeMapping::class,
    ];

    /** the platform attribute a custom mapping names */
    private const CUSTOM_KEY = [
        'lazada' => 'lazada_attribute_name',
        'shopee' => 'shopee_attribute_id',
        'tiktok' => 'tiktok_attribute_id',
        'woocommerce' => 'woocommerce_attribute_id',
    ];

    private const FIELD_LABELS = [
        'name' => 'ชื่อสินค้า',
        'description' => 'คำอธิบาย',
        'short_description' => 'คำอธิบายสั้น',
        'price' => 'ราคา',
        'qty' => 'สต็อก',
        'weight' => 'น้ำหนัก (kg)',
        'length' => 'ยาว (cm)',
        'width' => 'กว้าง (cm)',
        'height' => 'สูง (cm)',
        'video' => 'วิดีโอ',
        'image' => 'รูปหลัก',
        'images' => 'รูปสินค้า',
    ];

    private const NUMERIC = ['price', 'qty', 'weight', 'length', 'width', 'height'];

    private const PACKAGE_KEYS = ['weight' => 'weight_kg', 'length' => 'length_cm', 'width' => 'width_cm', 'height' => 'height_cm'];

    /** a pack's, not the product's */
    private const PACK_FIELDS = ['price', 'qty', 'weight'];

    /**
     * @return array{
     *     listing: array<string, mixed>,
     *     synced_at: string|null,
     *     detail_fetched: bool,
     *     fields: array<int, list<array{target: string, label: string, platform: array{text?: string, images?: list<string>}|null, state: string}>>,
     *     summary: array{same: int, different: int}
     * }
     */
    public function forListing(MarketplaceListing $listing, Product $product): array
    {
        $platform = $listing->platform;
        $detail = MarketplaceListingDetail::where('sales_platform_shop_id', $listing->sales_platform_shop_id)
            ->where('item_id', $listing->item_id)->first();
        $package = is_array($detail?->package) ? $detail->package : [];
        $variant = null;
        if ($detail?->fetched_at && (! $listing->last_synced_at || $detail->fetched_at->gt($listing->last_synced_at))) {
            $variant = collect($detail->variants ?? [])->first(fn ($v) => (string) ($v['variant_id'] ?? '') === (string) $listing->variant_id);
        }
        $platformAttributes = collect(is_array($detail?->attributes) ? $detail->attributes : [])->filter(fn ($a) => is_array($a));

        $mappings = $this->mappings($listing);
        $customField = MarketplaceAttributeMappingController::CUSTOM_TARGET_FIELD[$platform] ?? null;
        $customLabels = $this->customLabels($platform, $mappings->where('target_field', $customField)->pluck(self::CUSTOM_KEY[$platform] ?? 'id')->filter()->unique()->values());

        // [attribute_id, target, label, platform value]
        $rows = [];
        foreach ($mappings as $m) {
            $target = $m->target_field;
            if ($target === $customField) {
                $key = (string) $m->{self::CUSTOM_KEY[$platform]};
                $found = $platformAttributes->first(fn ($a) => (string) ($a['id'] ?? '') === $key || (string) ($a['name'] ?? '') === $key);
                $values = collect($found['values'] ?? [])->filter(fn ($v) => $v !== null && $v !== '')->implode(', ');
                $rows[] = [(int) $m->attribute_id, 'attribute', $customLabels[$key] ?? $key, $found ? ['text' => $values] : null];

                continue;
            }
            if (! isset(self::FIELD_LABELS[$target])) {
                continue;
            }
            $value = match ($target) {
                'name' => $detail?->name ?: $listing->name,
                'description', 'short_description' => $detail?->description_text,
                'price' => $variant['price'] ?? $listing->price,
                'qty' => $variant['quantity'] ?? $listing->quantity,
                'video' => $detail?->video_url,
                'image' => null,
                default => $package[self::PACKAGE_KEYS[$target]] ?? null,
            };
            $rows[] = [(int) $m->attribute_id, $target, self::FIELD_LABELS[$target], $target === 'image'
                ? ($detail?->images ? ['images' => array_slice($detail->images, 0, 1)] : null)
                : ($value === null || $value === '' ? null : ['text' => (string) $value])];
        }
        // the images every push sends: the gallery, else the main image
        foreach (['pgallery', 'pimage'] as $code) {
            $id = Attribute::idForCode($code);
            if ($id && ! collect($rows)->contains(fn ($r) => $r[0] === $id && $r[1] === 'image')) {
                $rows[] = [$id, 'images', self::FIELD_LABELS['images'], $detail?->images ? ['images' => array_values($detail->images)] : null];
            }
        }

        $pim = $this->pimValues($product, collect($rows)->pluck(0)->unique()->values()->all());

        $fields = [];
        $summary = ['same' => 0, 'different' => 0];
        foreach ($rows as [$attributeId, $target, $label, $theirs]) {
            $ours = $pim[$attributeId] ?? null;
            $state = match (true) {
                in_array($target, ['description', 'short_description', 'video', 'image', 'images'], true) => 'info',
                (int) $listing->pack_quantity > 1 && in_array($target, self::PACK_FIELDS, true) => 'info',
                $ours === null => 'no_pim',
                $theirs === null || ($theirs['text'] ?? '') === '' => 'no_platform',
                default => $this->matches($ours, $theirs['text'], in_array($target, self::NUMERIC, true)) ? 'same' : 'different',
            };
            if (isset($summary[$state])) {
                $summary[$state]++;
            }
            $fields[$attributeId][] = [
                'target' => $target,
                'label' => $label,
                'platform' => $theirs === null ? null : (isset($theirs['text']) ? ['text' => mb_strimwidth($theirs['text'], 0, 600, '…')] : $theirs),
                'state' => $state,
            ];
        }

        $syncedAt = $detail?->fetched_at ?? $listing->last_synced_at;

        return [
            'listing' => [
                'id' => $listing->id,
                'platform' => $platform,
                'platform_label' => $listing->shop?->platform?->name ?? $platform,
                'shop' => $listing->shop?->name,
                'item_id' => (string) $listing->item_id,
                'variant_id' => (string) $listing->variant_id,
                'seller_sku' => $listing->seller_sku,
                'url' => $listing->url ?: $detail?->listing_url,
                'status' => $listing->status,
                'is_active' => (bool) $listing->is_active,
                'pack_quantity' => $listing->pack_quantity,
            ],
            'synced_at' => $syncedAt ? Carbon::parse($syncedAt)->toIso8601String() : null,
            'detail_fetched' => (bool) $detail?->fetched_at,
            'fields' => $fields,
            'summary' => $summary,
        ];
    }

    /** the platform's mappings, sort order; WooCommerce: the shop's site's */
    private function mappings(MarketplaceListing $listing): Collection
    {
        $model = self::MAPPING_MODELS[$listing->platform] ?? null;
        if (! $model) {
            return collect();
        }
        $load = fn () => $model::query()->whereNotNull('target_field')->whereHas('attribute')->orderBy('sort_order')->orderBy('id')->get();
        if ($listing->platform !== 'woocommerce') {
            return $load();
        }
        $siteId = (int) $listing->shop?->woocommerce_site_id;

        return $siteId ? WooCommerceSiteContext::using($siteId, $load) : collect();
    }

    /** @return array<string, string> the platform attributes' names */
    private function customLabels(string $platform, Collection $keys): array
    {
        if ($keys->isEmpty()) {
            return [];
        }

        return match ($platform) {
            'lazada' => LazadaAttribute::whereIn('name', $keys)->get(['name', 'label'])->mapWithKeys(fn ($a) => [$a->name => $a->label ?: $a->name])->all(),
            'shopee' => ShopeeAttribute::whereIn('id', $keys)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
            'tiktok' => TikTokAttribute::whereIn('id', $keys)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
            'woocommerce' => WooCommerceAttribute::whereIn('id', $keys)->pluck('name', 'id')->mapWithKeys(fn ($n, $id) => [(string) $id => (string) $n])->all(),
            default => [],
        };
    }

    /**
     * The product's values, Thai first, channel-less; a select's as its option labels.
     *
     * @param  list<int>  $attributeIds
     * @return array<int, string>
     */
    private function pimValues(Product $product, array $attributeIds): array
    {
        if ($attributeIds === []) {
            return [];
        }
        $raw = [];
        DB::table('product_values')
            ->where('product_id', $product->id)
            ->whereIn('attribute_id', $attributeIds)
            ->whereNull('channel_id')
            ->whereNotNull('value')
            ->whereRaw("btrim(value) not in ('', '[]', '{}', 'null')")
            ->orderByRaw(...LocaleFallback::orderBy(Locale::idForCode('th')))
            ->get(['attribute_id', 'value'])
            ->each(function ($v) use (&$raw) {
                $raw[(int) $v->attribute_id] ??= $v->value;
            });

        $selects = Attribute::whereIn('id', array_keys($raw))->whereIn('type', ['select', 'multiselect'])->pluck('id')->all();
        if ($selects !== []) {
            $thId = Locale::idForCode('th');
            $labels = AttributeOption::whereIn('attribute_id', $selects)->with('translations')->get(['id', 'attribute_id', 'code', 'admin_label'])
                ->mapWithKeys(fn ($o) => [$o->attribute_id.'|'.$o->code => $o->translations->firstWhere('locale_id', $thId)?->label ?: ($o->admin_label ?: $o->code)]);
            foreach ($selects as $id) {
                $codes = json_decode($raw[$id], true);
                $codes = is_array($codes) ? $codes : [$raw[$id]];
                $raw[$id] = collect($codes)->map(fn ($c) => $labels[$id.'|'.$c] ?? (string) $c)->implode(', ');
            }
        }

        return $raw;
    }

    private function matches(string $ours, string $theirs, bool $numeric): bool
    {
        $number = fn (string $v) => is_numeric($n = str_replace([',', ' ', '฿'], '', trim($v))) ? (float) $n : null;
        if ($numeric && ($a = $number($ours)) !== null && ($b = $number($theirs)) !== null) {
            return abs($a - $b) < 0.006;
        }
        $text = fn (string $v) => mb_strtolower(trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($v), ENT_QUOTES | ENT_HTML5))));
        $set = fn (string $v) => collect(preg_split('/\s*,\s*/u', $text($v)))->filter()->sort()->values()->all();

        // a multi-value attribute: the same values in any order
        return $text($ours) === $text($theirs) || $set($ours) === $set($theirs);
    }
}
