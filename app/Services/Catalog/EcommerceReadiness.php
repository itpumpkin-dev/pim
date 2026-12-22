<?php

namespace App\Services\Catalog;

use App\Models\Attribute;
use App\Models\LazadaAttributeMapping;
use App\Models\MarketplaceListingDetail;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeAttributeMapping;
use App\Models\TikTokAttributeMapping;
use App\Models\WooCommerceAttributeMapping;
use App\Services\Marketplace\Listings\ListingBindingStatus;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Support\Facades\DB;

/**
 * Whether a marketplace listing's PIM product has what a push to its platform needs — the
 * E-Commerce work grid's fields and work status (WorkGridListings):
 *
 *  - the platform's fixed push fields (name, description, images, price, stock, weight, size,
 *    video), each read from the PIM attributes the platform maps to it, the first with a value
 *    winning as on a push ({Platform}ProductSyncService::resolveMappedField()); images from the
 *    product's gallery, else its main image. Some are required on a platform (REQUIRED), the
 *    others are shown but don't hold the status back;
 *  - a value for the PIM attribute mapped to every mandatory attribute of the listing's category;
 *  - the grid's own columns (Customize Field).
 *
 * From the mappings and the stored values only — no payload is built and no platform is asked,
 * so a whole grid is worked out at once. Values count in any language, channel-less ones only,
 * as in a product grid. A bundle has no one product: nothing is filled.
 */
class EcommerceReadiness
{
    /** the grid's field columns, in order */
    public const FIELDS = ['name', 'description', 'images', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'];

    /** the fields each platform's push takes (others are not used there) */
    private const USED = [
        'lazada' => ['name', 'images', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'],
        'shopee' => ['name', 'description', 'images', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'],
        'tiktok' => ['name', 'description', 'images', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'],
        'woocommerce' => ['name', 'description', 'images', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'],
    ];

    /**
     * What a push stops without (the services' problems, and Lazada's package fields which its
     * categories all make mandatory); a description too where the platform's API requires one.
     */
    private const REQUIRED = [
        'lazada' => ['name', 'images', 'price', 'weight', 'length', 'width', 'height'],
        'shopee' => ['name', 'description', 'images', 'price'],
        'tiktok' => ['name', 'description', 'images', 'price'],
        'woocommerce' => ['name', 'price'],
    ];

    private const MAPPING_MODELS = [
        'lazada' => LazadaAttributeMapping::class,
        'shopee' => ShopeeAttributeMapping::class,
        'tiktok' => TikTokAttributeMapping::class,
        'woocommerce' => WooCommerceAttributeMapping::class,
    ];

    /**
     * @param  iterable<object>  $listings  id, product_id, platform, sales_platform_shop_id, item_id
     * @param  list<int>  $gridColumnIds  the grid's own columns
     * @return array<int, array{status: string, filled: int, total: int, fields: array<string, array{state: string, attribute_id: int|null}>, attributes: array{filled: int, total: int, missing: list<string>}, columns: array{filled: int, total: int}}>
     */
    public function forListings(iterable $listings, array $gridColumnIds): array
    {
        $listings = collect($listings)->values();
        if ($listings->isEmpty()) {
            return [];
        }
        $platforms = $listings->pluck('platform')->unique()->filter(fn ($p) => isset(self::USED[$p]))->values();

        // ---- the PIM attributes feeding each field, in order, per platform (WooCommerce: per site,
        // each shop pushing to its own site's mappings) ----
        $siteOfShop = SalesPlatformShop::whereIn('id', $listings->where('platform', 'woocommerce')->pluck('sales_platform_shop_id')->unique()->values())
            ->pluck('woocommerce_site_id', 'id');
        $sourceKey = fn ($l) => $l->platform === 'woocommerce' ? 'woocommerce:'.(int) ($siteOfShop[$l->sales_platform_shop_id] ?? 0) : $l->platform;
        $fieldSources = [];
        foreach ($listings->filter(fn ($l) => isset(self::USED[$l->platform]))->map($sourceKey)->unique() as $key) {
            [$platform, $siteId] = array_pad(explode(':', $key), 2, null);
            $targets = ['name', 'description', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'];
            if ($platform === 'woocommerce') {
                array_push($targets, 'short_description', 'image');
            }
            $load = fn () => (self::MAPPING_MODELS[$platform])::query()->whereIn('target_field', $targets)
                ->whereHas('attribute')->orderBy('sort_order')->orderBy('id')->get(['target_field', 'attribute_id']);
            $rows = $platform === 'woocommerce' ? ((int) $siteId ? WooCommerceSiteContext::using((int) $siteId, $load) : collect()) : $load();
            foreach ($rows as $row) {
                // WooCommerce's description is the description and short description sections together
                // and its mapped image goes first, before the gallery
                $field = match ($row->target_field) {
                    'short_description' => 'description',
                    'image' => 'images',
                    default => $row->target_field,
                };
                $fieldSources[$key][$field][] = (int) $row->attribute_id;
            }
        }
        $imageIds = array_values(array_filter([Attribute::idForCode('pgallery'), Attribute::idForCode('pimage')]));

        // ---- the mandatory attributes of each listing's category ----
        $details = MarketplaceListingDetail::query()
            ->whereIn('sales_platform_shop_id', $listings->pluck('sales_platform_shop_id')->unique()->values())
            ->whereIn('item_id', $listings->pluck('item_id')->unique()->values())
            ->get(['sales_platform_shop_id', 'item_id', 'category_id'])
            ->mapWithKeys(fn ($d) => [$d->sales_platform_shop_id.':'.$d->item_id => ctype_digit((string) $d->category_id) ? (int) $d->category_id : null]);
        $categoryOf = fn ($l) => $details[$l->sales_platform_shop_id.':'.$l->item_id] ?? null;
        $mandatory = [];
        foreach ($platforms->reject(fn ($p) => $p === 'woocommerce') as $platform) {
            $ids = $listings->where('platform', $platform)->map($categoryOf)->filter()->unique()->values()->all();
            $mandatory[$platform] = app(ListingBindingStatus::class)->mandatoryAttributes($platform, $ids);
        }

        // ---- which of those attributes each product has a value for ----
        $attributeIds = collect($fieldSources)->flatten()
            ->merge($imageIds)
            ->merge(collect($mandatory)->flatMap(fn ($m) => array_values($m['mapped'])))
            ->merge($gridColumnIds)
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        $productIds = $listings->pluck('product_id')->filter()->unique()->values()->all();
        $has = [];
        if ($productIds !== [] && $attributeIds !== []) {
            foreach (array_chunk($productIds, 2000) as $chunk) {
                DB::table('product_values')
                    ->whereIn('product_id', $chunk)
                    ->whereIn('attribute_id', $attributeIds)
                    ->whereNull('channel_id')
                    ->whereNotNull('value')
                    ->whereRaw("btrim(value) not in ('', '[]', '{}', 'null')")
                    ->distinct()
                    ->get(['product_id', 'attribute_id'])
                    ->each(function ($v) use (&$has) {
                        $has[$v->product_id.':'.$v->attribute_id] = true;
                    });
            }
        }
        $gridColumns = Attribute::whereIn('id', $gridColumnIds ?: [0])->pluck('id')->map(fn ($id) => (int) $id)->all();

        $out = [];
        foreach ($listings as $l) {
            $platform = $l->platform;
            $productId = $l->product_id ? (int) $l->product_id : null;
            $filledBy = fn (array $ids) => $productId === null ? null
                : collect($ids)->first(fn ($id) => isset($has[$productId.':'.$id]));

            // fixed fields
            $fields = [];
            $filled = 0;
            $total = 0;
            foreach (self::FIELDS as $field) {
                if (! in_array($field, self::USED[$platform] ?? [], true)) {
                    $fields[$field] = ['state' => 'unused', 'attribute_id' => null];

                    continue;
                }
                $sources = $fieldSources[$sourceKey($l)][$field] ?? [];
                $source = $filledBy($field === 'images' ? [...$sources, ...$imageIds] : $sources);
                $required = in_array($field, self::REQUIRED[$platform] ?? [], true);
                $fields[$field] = [
                    // missing: a required one is not there; empty: an optional one isn't
                    'state' => $source !== null ? 'filled' : ($required ? 'missing' : 'empty'),
                    'attribute_id' => $source,
                ];
                if ($required) {
                    $total++;
                    $filled += $source !== null ? 1 : 0;
                }
            }

            // the category's mandatory attributes
            $attrs = ['filled' => 0, 'total' => 0, 'missing' => []];
            $category = $categoryOf($l);
            if (isset($mandatory[$platform]) && $category !== null) {
                $m = $mandatory[$platform];
                foreach ($m['mandatory'][$category] ?? [] as $key) {
                    $attrs['total']++;
                    $attributeId = $m['mapped'][$key] ?? null;
                    if ($attributeId !== null && $filledBy([$attributeId]) !== null) {
                        $attrs['filled']++;
                    } else {
                        $attrs['missing'][] = $m['labels'][$key] ?? $key;
                    }
                }
            }

            // the grid's own columns
            $columns = ['filled' => count(array_filter($gridColumns, fn ($id) => $filledBy([$id]) !== null)), 'total' => count($gridColumns)];

            $filled += $attrs['filled'] + $columns['filled'];
            $total += $attrs['total'] + $columns['total'];

            $out[(int) $l->id] = [
                'status' => $productId === null || $filled === 0 ? 'not_started' : ($filled >= $total ? 'done' : 'in_progress'),
                'filled' => $filled,
                'total' => $total,
                'fields' => $fields,
                'attributes' => $attrs,
                'columns' => $columns,
            ];
        }

        return $out;
    }
}
