<?php

namespace App\Services\Marketplace\Listings;

use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use Carbon\Carbon;

/**
 * มาสเตอร์สินค้าออนไลน์: what the platform's item API returned beyond the main fields
 * (OnlineProductFields), read from the detail's `raw` response —
 *
 *  - fields(): a few of them editable on the online product page, per platform (EXTRA_FIELDS), in
 *    the same draft as the main fields;
 *  - sections(): the rest, shown only ("ข้อมูลอื่นจากแพลตฟอร์ม"), item-level and the listing's own
 *    SKU / model; the page also has the raw response itself.
 */
class OnlineProductExtras
{
    /**
     * Editable extra fields: key => [label, type (html | boolean | number | select), options].
     * All item-level.
     */
    public const EXTRA_FIELDS = [
        'lazada' => [
            'short_description' => ['label' => 'คำอธิบายสั้น (Highlights)', 'type' => 'html'],
        ],
        'woocommerce' => [
            'short_description' => ['label' => 'คำอธิบายสั้น', 'type' => 'html'],
        ],
        'shopee' => [
            'condition' => ['label' => 'สภาพสินค้า', 'type' => 'select', 'options' => ['NEW' => 'ใหม่', 'USED' => 'มือสอง']],
            'pre_order' => ['label' => 'สินค้าพรีออเดอร์', 'type' => 'boolean'],
            'days_to_ship' => ['label' => 'จำนวนวันเตรียมจัดส่ง', 'type' => 'number'],
        ],
        'tiktok' => [
            'is_cod_allowed' => ['label' => 'เก็บเงินปลายทาง (COD)', 'type' => 'boolean'],
        ],
    ];

    /** @return array<string, array{label: string, type: string, options?: array<string, string>}> */
    public function fields(string $platform): array
    {
        return self::EXTRA_FIELDS[$platform] ?? [];
    }

    /**
     * What the store has for each editable extra field (null: none); booleans as '1' / '0'.
     *
     * @return array<string, string|null>
     */
    public function storeValues(string $platform, ?MarketplaceListingDetail $detail): array
    {
        $raw = is_array($detail?->raw) ? $detail->raw : [];
        $bool = fn ($v) => $v === null ? null : ($v ? '1' : '0');
        $text = fn ($v) => is_scalar($v) && (string) $v !== '' ? (string) $v : null;

        $values = match ($platform) {
            'lazada' => ['short_description' => $text($raw['/product/item/get']['data']['attributes']['short_description'] ?? null)],
            'woocommerce' => ['short_description' => $text($raw['product']['short_description'] ?? null)],
            'shopee' => (function () use ($raw, $bool, $text) {
                $item = $raw['get_item_base_info']['response']['item_list'][0] ?? [];

                return [
                    'condition' => $text($item['condition'] ?? null),
                    'pre_order' => $bool($item['pre_order']['is_pre_order'] ?? null),
                    'days_to_ship' => $text($item['pre_order']['days_to_ship'] ?? null),
                ];
            })(),
            'tiktok' => ['is_cod_allowed' => $bool($raw['get_product']['data']['is_cod_allowed'] ?? null)],
            default => [],
        };

        return array_intersect_key($values, $this->fields($platform));
    }

    /**
     * The rest of what the API returned, to show: sections of label / value rows.
     *
     * @return list<array{title: string, rows: list<array{label: string, value: string}>}>
     */
    public function sections(MarketplaceListing $listing, ?MarketplaceListingDetail $detail): array
    {
        $raw = is_array($detail?->raw) ? $detail->raw : [];
        if ($raw === []) {
            return [];
        }

        $sections = match ($listing->platform) {
            'lazada' => $this->lazada($listing, $raw),
            'shopee' => $this->shopee($listing, $raw),
            'tiktok' => $this->tiktok($listing, $raw),
            'woocommerce' => $this->woocommerce($raw),
            default => [],
        };

        return array_values(array_filter(array_map(
            fn ($s) => ['title' => $s[0], 'rows' => array_values(array_filter(array_map(
                fn ($label, $value) => ($v = $this->format($value)) === null ? null : ['label' => $label, 'value' => $v],
                array_keys($s[1]),
                $s[1],
            )))],
            $sections,
        ), fn ($s) => $s['rows'] !== []));
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function lazada(MarketplaceListing $listing, array $raw): array
    {
        $data = $this->map($raw['/product/item/get']['data'] ?? null);
        $skus = $this->entries($data['skus'] ?? null);
        $sku = $this->own($skus, fn ($s) => (string) ($s['SkuId'] ?? ''), $listing);
        $warehouses = array_map(
            fn ($w) => ($w['warehouseCode'] ?? '?').': '.($w['sellableQuantity'] ?? $w['quantity'] ?? '?'),
            array_merge($this->entries($sku['multiWarehouseInventories'] ?? null), $this->entries($sku['fblWarehouseInventories'] ?? null), $this->entries($sku['channelInventories'] ?? null)),
        );

        return [
            ['สินค้า (Item)', [
                'สถานะ' => $data['status'] ?? null,
                'หมวดหมู่หลัก (id)' => $data['primary_category'] ?? null,
                'รูปสำหรับแคมเปญ (marketImages)' => $data['marketImages'] ?? null,
                'สินค้าทดลอง (trialProduct)' => $data['trialProduct'] ?? null,
                'จำนวน SKU' => count($skus),
                'สร้างเมื่อ' => $this->time($data['created_time'] ?? null),
                'แก้ไขล่าสุดบนแพลตฟอร์ม' => $this->time($data['updated_time'] ?? null),
            ]],
            ['SKU นี้', [
                'SkuId' => $sku['SkuId'] ?? null,
                'ShopSku' => $sku['ShopSku'] ?? null,
                'สถานะ SKU' => $sku['Status'] ?? null,
                'ตัวเลือก (saleProp)' => $sku['saleProp'] ?? null,
                'พร้อมขาย (Available)' => $sku['Available'] ?? null,
                'สต็อกตามคลัง' => $warehouses,
                'รูปของ SKU' => $sku['Images'] ?? null,
                'ลิงก์หน้าสินค้าของ SKU' => $sku['Url'] ?? null,
            ]],
        ];
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function shopee(MarketplaceListing $listing, array $raw): array
    {
        $item = $this->map($raw['get_item_base_info']['response']['item_list'][0] ?? null);
        $models = $this->entries($raw['get_model_list']['response']['model'] ?? null);
        $model = $models === [] ? [] : $this->own($models, fn ($m) => (string) ($m['model_id'] ?? ''), $listing);
        $price = $model['price_info'][0] ?? ($item['price_info'][0] ?? []);
        $stock = $model['stock_info_v2'] ?? ($item['stock_info_v2'] ?? []);
        $logistics = array_map(
            fn ($l) => ($l['logistic_name'] ?? $l['logistic_id'] ?? '?').(($l['enabled'] ?? false) ? '' : ' (ปิด)').(($l['is_free'] ?? false) ? ' · ส่งฟรี' : ''),
            $this->entries($item['logistic_info'] ?? null),
        );

        return [
            ['สินค้า (Item)', [
                'สถานะ' => $item['item_status'] ?? null,
                'item_sku' => $item['item_sku'] ?? null,
                'มีหลายตัวเลือก (has_model)' => $item['has_model'] ?? null,
                'ขนส่ง' => $logistics,
                'จำกัดจำนวนซื้อ' => $item['purchase_limit_info'] ?? null,
                'สินค้าอันตราย' => isset($item['item_dangerous']) ? (bool) $item['item_dangerous'] : null,
                'Size chart' => ($item['size_chart'] ?? '') ?: (($item['size_chart_id'] ?? 0) ?: null),
                'รูปโปรโมชัน' => $item['promotion_image']['image_url_list'] ?? null,
                'ข้อมูลรุ่นที่ใช้ร่วมกันได้' => $item['compatibility_info'] ?? null,
                'มีโปรโมชัน' => $item['has_promotion'] ?? null,
                'ถูกลดการมองเห็น (deboost)' => $item['deboost'] ?? null,
                'Fulfillment by Shopee' => $item['is_fulfillment_by_shopee'] ?? null,
                'แบรนด์ที่ได้รับอนุญาต (id)' => ($item['authorised_brand_id'] ?? 0) ?: null,
                'สร้างเมื่อ' => $this->time($item['create_time'] ?? null),
                'แก้ไขล่าสุดบนแพลตฟอร์ม' => $this->time($item['update_time'] ?? null),
            ]],
            ['ตัวเลือกนี้ (Model)', $model === [] ? [] : [
                'model_id' => $model['model_id'] ?? null,
                'model_sku' => $model['model_sku'] ?? null,
                'ชื่อตัวเลือก' => $model['model_name'] ?? null,
                'สถานะ' => $model['model_status'] ?? null,
                'ราคาปกติ' => $price['original_price'] ?? null,
                'ราคาขายตอนนี้' => $price['current_price'] ?? null,
                'สต็อกพร้อมขาย' => $stock['summary_info']['total_available_stock'] ?? null,
                'สต็อกที่ถูกจอง' => $stock['summary_info']['total_reserved_stock'] ?? null,
                'น้ำหนักของตัวเลือก (กก.)' => $model['weight'] ?? null,
                'ขนาดของตัวเลือก (ซม.)' => isset($model['dimension']) ? $this->dims($model['dimension']['package_length'] ?? null, $model['dimension']['package_width'] ?? null, $model['dimension']['package_height'] ?? null) : null,
                'พรีออเดอร์ของตัวเลือก' => $model['pre_order'] ?? null,
            ]],
            ['ตัวเลือกสินค้า (tier variation)', [
                'tier_variation' => array_map(
                    fn ($t) => ($t['name'] ?? '?').': '.implode(', ', array_map(fn ($o) => is_array($o) ? ($o['option'] ?? '?') : (string) $o, $this->entries($t['option_list'] ?? null, false))),
                    $this->entries($raw['get_model_list']['response']['tier_variation'] ?? null),
                ),
            ]],
        ];
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function tiktok(MarketplaceListing $listing, array $raw): array
    {
        $data = $this->map($raw['get_product']['data'] ?? null);
        $skus = $this->entries($data['skus'] ?? null);
        $sku = $this->own($skus, fn ($s) => (string) ($s['id'] ?? ''), $listing);
        $dims = $sku['sku_dimensions'] ?? null;

        return [
            ['สินค้า (Product)', [
                'สถานะ' => $data['status'] ?? null,
                'ผลการตรวจสอบ (audit)' => $data['audit']['status'] ?? null,
                'สินค้ามือสอง' => $data['is_pre_owned'] ?? null,
                'ไม่เปิดขาย (is_not_for_sale)' => $data['is_not_for_sale'] ?? null,
                'รูปแบบการขาย' => $data['selling_format'] ?? null,
                'เส้นทางหมวดหมู่' => implode(' › ', array_map(fn ($c) => $c['local_name'] ?? '?', $this->entries($data['category_chains'] ?? null))),
                'หมวดที่แพลตฟอร์มแนะนำ' => $data['recommended_categories'] ?? null,
                'ป้ายสินค้า' => $data['product_tags'] ?? null,
                'ผู้ผลิต (ids)' => $data['manufacturer_ids'] ?? null,
                'ผู้รับผิดชอบ (ids)' => $data['responsible_person_ids'] ?? null,
                'มีร่างค้างบน TikTok' => $data['has_draft'] ?? null,
                'สร้างเมื่อ' => $this->time($data['create_time'] ?? null),
                'แก้ไขล่าสุดบนแพลตฟอร์ม' => $this->time($data['update_time'] ?? null),
            ]],
            ['SKU นี้', [
                'SKU id' => $sku['id'] ?? null,
                'สถานะ SKU' => $sku['status_info']['status'] ?? null,
                'ราคา' => $sku['price']['sale_price'] ?? null,
                'สต็อกตามคลัง' => array_map(fn ($w) => ($w['warehouse_id'] ?? '?').': '.($w['quantity'] ?? '?'), $this->entries($sku['inventory'] ?? null)),
                'น้ำหนักของ SKU' => is_scalar($sku['sku_weight']['value'] ?? null) ? $sku['sku_weight']['value'].' '.(is_scalar($sku['sku_weight']['unit'] ?? null) ? $sku['sku_weight']['unit'] : '') : null,
                'ขนาดของ SKU' => is_array($dims) ? $this->dims($dims['length'] ?? null, $dims['width'] ?? null, $dims['height'] ?? null).' '.($dims['unit'] ?? '') : null,
                'ตัวเลือก' => array_map(fn ($a) => ($a['name'] ?? '?').': '.($a['value_name'] ?? '?'), $this->entries($sku['sales_attributes'] ?? null)),
                'รูปของตัวเลือก' => $this->entries(array_map(fn ($a) => $a['sku_img']['urls'][0] ?? null, array_filter($sku['sales_attributes'] ?? null))),
            ]],
        ];
    }

    /** @return list<array{0: string, 1: array<string, mixed>}> */
    private function woocommerce(array $raw): array
    {
        $p = $this->map($raw['product'] ?? null);

        return [
            ['สินค้า', [
                'ประเภท' => $p['type'] ?? null,
                'สถานะ' => $p['status'] ?? null,
                'การมองเห็นในแคตตาล็อก' => $p['catalog_visibility'] ?? null,
                'สินค้าแนะนำ (featured)' => $p['featured'] ?? null,
                'Slug' => isset($p['slug']) ? rawurldecode((string) $p['slug']) : null,
                'ลิงก์' => isset($p['permalink']) ? rawurldecode((string) $p['permalink']) : null,
                'แท็ก' => array_map(fn ($t) => $t['name'] ?? '?', $this->entries($p['tags'] ?? null)),
                'ลำดับเมนู' => $p['menu_order'] ?? null,
                'สร้างเมื่อ' => $p['date_created'] ?? null,
                'แก้ไขล่าสุดบนเว็บ' => $p['date_modified'] ?? null,
            ]],
            ['ราคาและสต็อก', [
                'ราคาปกติ' => $p['regular_price'] ?? null,
                'ราคาลด' => $p['sale_price'] ?? null,
                'กำลังลดราคา' => $p['on_sale'] ?? null,
                'ลดราคาตั้งแต่' => $p['date_on_sale_from'] ?? null,
                'ลดราคาถึง' => $p['date_on_sale_to'] ?? null,
                'จัดการสต็อก' => $p['manage_stock'] ?? null,
                'สถานะสต็อก' => $p['stock_status'] ?? null,
                'สั่งจองเมื่อหมด (backorders)' => $p['backorders'] ?? null,
                'ยอดขายรวม' => $p['total_sales'] ?? null,
                'คะแนนรีวิว' => isset($p['average_rating']) ? $p['average_rating'].' ('.($p['rating_count'] ?? 0).' รีวิว)' : null,
            ]],
            ['การจัดส่งและภาษี', [
                'Shipping class' => $p['shipping_class'] ?? null,
                'Tax status' => $p['tax_status'] ?? null,
                'Tax class' => $p['tax_class'] ?? null,
            ]],
            ['ที่เกี่ยวข้อง', [
                'Upsell (ids)' => $p['upsell_ids'] ?? null,
                'Cross-sell (ids)' => $p['cross_sell_ids'] ?? null,
                'สินค้าที่เกี่ยวข้อง (ids)' => $p['related_ids'] ?? null,
                'หมายเหตุหลังซื้อ (purchase note)' => $p['purchase_note'] ?? null,
            ]],
        ];
    }

    /** the listing's own SKU / model among the item's; one only: that one */
    private function own(array $list, callable $id, MarketplaceListing $listing): array
    {
        foreach ($list as $entry) {
            if ($id($entry) !== '' && $id($entry) === (string) $listing->variant_id) {
                return $entry;
            }
        }

        return count($list) === 1 ? $list[0] : [];
    }

    private function dims(mixed $l, mixed $w, mixed $h): ?string
    {
        return $l === null && $w === null && $h === null ? null : ($l ?? '?').' × '.($w ?? '?').' × '.($h ?? '?');
    }

    /** a unix time (seconds or milliseconds) as a date */
    private function time(mixed $value): ?string
    {
        if (! is_numeric($value) || (float) $value <= 0) {
            return null;
        }
        $seconds = (float) $value > 100_000_000_000 ? (int) ((float) $value / 1000) : (int) $value;

        return Carbon::createFromTimestamp($seconds, config('app.timezone'))->format('Y-m-d H:i');
    }

    /** a value as one line; nothing / an empty list: null */
    private function format(mixed $value): ?string
    {
        if ($value === null || $value === '' || $value === []) {
            return null;
        }
        if (is_bool($value)) {
            return $value ? 'ใช่' : 'ไม่ใช่';
        }
        if (is_array($value)) {
            return array_is_list($value) && collect($value)->every(fn ($v) => is_scalar($v))
                ? implode(', ', $value)
                : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return (string) $value;
    }

    /** @return list<mixed> a list from the API (only its arrays, unless $arraysOnly is off); anything else: none */
    private function entries(mixed $value, bool $arraysOnly = true): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values($arraysOnly ? array_filter($value, 'is_array') : array_filter($value, fn ($v) => $v !== null));
    }

    /** @return array<string, mixed> an object from the API; anything else: empty */
    private function map(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }
}
