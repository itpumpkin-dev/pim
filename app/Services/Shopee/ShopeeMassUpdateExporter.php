<?php

namespace App\Services\Shopee;

use App\Models\ShopeeCategory;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use RuntimeException;

/**
 * Writes a Shopee shop's live products (read-only, through the Open Platform API) as the files of
 * Seller Center's "แก้ไขข้อมูลสินค้าแบบชุด" (Mass Update) download — one xlsx per form:
 * basic_info, sales_info, shipping_info, dts_info, media_info. Same layout as Shopee's own:
 *
 *   row 1  column keys (et_title_…, ps_…)            hidden
 *   row 2  form, md5(row-1 keys joined), 0, shop id, search condition   hidden
 *   rows 3–6  labels / required flags / hints (which are hidden differs per form, as there)
 *   row 7+  one row per product (basic, dts, media) or per variation (sales, shipping)
 *
 * so a file can be edited and uploaded back on Seller Center. Shopee checks row 2's hash against
 * row 1, which is why the keys must match theirs exactly.
 */
class ShopeeMassUpdateExporter
{
    public const FORMS = ['basic_info', 'sales_info', 'shipping_info', 'dts_info', 'media_info'];

    public const STATUSES = ['NORMAL', 'UNLIST', 'BANNED', 'REVIEWING'];

    private const ON = 'เปิด';

    private const OFF = 'ปิด';

    private const AUTO_FEE = 'ระบบคำนวณค่าจัดส่งโดยอัตโนมัติ';

    private const COVER_FEE_HINT = 'หากเลือกตัวเลือกนี้ คุณจะต้องชำระค่าจัดส่งด้วยตัวเอง ผู้ซื้อจะไม่ต้องจ่ายค่าจัดส่งและทางร้านจะไม่ได้รับค่าชดเชยการจัดส่งจากทาง Shopee';

    private const IMAGE_SLOTS = 8;

    /** @var array<int, string> category id => "id - Parent/Child" */
    private array $categoryNames = [];

    /** @var array<int, array<string, mixed>> category id => dts_limit */
    private array $dtsLimits = [];

    /**
     * @param  array{status?: list<string>, category?: int, search?: string}  $filters
     * @param  list<string>  $forms  subset of FORMS
     * @param  ?callable(int $done, int $total): void  $progress  called while fetching (may throw to cancel)
     * @return array{files: array<string, string>, items: int} form => file path written in $dir
     */
    public function write(ShopeeClient $client, string $shopeeShopId, array $filters, array $forms, string $dir, ?callable $progress = null): array
    {
        $forms = array_values(array_intersect(self::FORMS, $forms)) ?: self::FORMS;
        $statuses = array_values(array_intersect(self::STATUSES, $filters['status'] ?? [])) ?: self::STATUSES;

        $ids = $this->itemIds($client, $statuses, trim((string) ($filters['search'] ?? '')));
        $categoryIds = isset($filters['category']) ? $this->categorySubtree((int) $filters['category']) : null;

        $items = [];
        $done = 0;
        foreach (array_chunk($ids, 50) as $chunk) {
            $response = $client->getItemBaseInfo($chunk);
            foreach ($response['response']['item_list'] ?? [] as $item) {
                if ($categoryIds !== null && ! isset($categoryIds[(int) ($item['category_id'] ?? 0)])) {
                    continue;
                }
                if (in_array('shipping_info', $forms, true) && $this->missingShippingFee($item)) {
                    // a batched get_item_base_info often leaves estimated_shipping_fee out (seen live
                    // 2026-12-18); the same item asked for alone carries it
                    $item = $client->getItemBaseInfo([(int) $item['item_id']])['response']['item_list'][0] ?? $item;
                }
                if (($item['has_model'] ?? false) && array_intersect($forms, ['sales_info', 'shipping_info', 'media_info'])) {
                    $item['_models'] = $client->getModelList((int) $item['item_id'])['response'] ?? [];
                }
                $items[] = $item;
            }
            $done += count($chunk);
            if ($progress) {
                $progress($done, count($ids));
            }
        }

        $channels = in_array('shipping_info', $forms, true) ? $this->channels($client) : [];
        $files = [];
        $stamp = now('Asia/Bangkok')->format('YmdHis');
        foreach ($forms as $form) {
            $path = rtrim($dir, '/\\').DIRECTORY_SEPARATOR."mass_update_{$form}_{$shopeeShopId}_{$stamp}.xlsx";
            [$columns, $rows] = match ($form) {
                'basic_info' => $this->basicInfo($items),
                'sales_info' => $this->salesInfo($items),
                'shipping_info' => $this->shippingInfo($items, $channels),
                'dts_info' => $this->dtsInfo($client, $items),
                'media_info' => $this->mediaInfo($items),
            };
            $this->writeSheet($path, $form, $shopeeShopId, $filters, $columns, $rows);
            $files[$form] = $path;
        }

        return ['files' => $files, 'items' => count($items)];
    }

    private function missingShippingFee(array $item): bool
    {
        foreach ($item['logistic_info'] ?? [] as $info) {
            if (($info['enabled'] ?? false) && ! isset($info['estimated_shipping_fee']) && ! isset($info['shipping_fee'])) {
                return true;
            }
        }

        return false;
    }

    /** @return list<int> */
    private function itemIds(ShopeeClient $client, array $statuses, string $search): array
    {
        $ids = [];
        foreach ($statuses as $status) {
            if ($search !== '') {
                // by name and by (parent) SKU — Shopee searches one field per call
                foreach (['item_name', 'item_sku'] as $field) {
                    $offset = '';
                    do {
                        $page = $client->searchItem([$field => $search], $status, $offset)['response'] ?? [];
                        foreach ($page['item_id_list'] ?? [] as $id) {
                            $ids[(int) $id] = true;
                        }
                        $offset = (string) ($page['next_offset'] ?? '');
                    } while ($offset !== '' && ! empty($page['item_id_list']));
                }

                continue;
            }

            $offset = 0;
            do {
                $page = $client->getItemList($offset, 100, $status)['response'] ?? [];
                foreach ($page['item'] ?? [] as $row) {
                    $ids[(int) $row['item_id']] = true;
                }
                $offset = (int) ($page['next_offset'] ?? 0);
            } while (($page['has_next_page'] ?? false) && $offset > 0);
        }

        return array_keys($ids);
    }

    /** @return array<int, true> the category and every category under it */
    private function categorySubtree(int $categoryId): array
    {
        $children = ShopeeCategory::query()->pluck('parent_id', 'id')->groupBy(fn ($parent) => (int) $parent, preserveKeys: true)
            ->map(fn ($group) => array_keys($group->all()));
        $result = [];
        $queue = [$categoryId];
        while ($queue !== []) {
            $id = array_shift($queue);
            if (isset($result[$id])) {
                continue;
            }
            $result[$id] = true;
            array_push($queue, ...($children[$id] ?? []));
        }

        return $result;
    }

    private function categoryName(int $categoryId): string
    {
        if ($categoryId <= 0) {
            return '';
        }
        if (! isset($this->categoryNames[$categoryId])) {
            $names = [];
            $seen = [];
            for ($node = ShopeeCategory::find($categoryId); $node && ! isset($seen[$node->id]); $node = $node->parent_id ? ShopeeCategory::find($node->parent_id) : null) {
                $seen[$node->id] = true;
                array_unshift($names, $node->name);
            }
            $this->categoryNames[$categoryId] = $names === [] ? (string) $categoryId : $categoryId.' - '.implode('/', $names);
        }

        return $this->categoryNames[$categoryId];
    }

    /** The shop's own channels (mask_channel_id 0 — the ones a product enables), in id order, as Seller Center lists them. */
    private function channels(ShopeeClient $client): array
    {
        $channels = array_values(array_filter(
            $client->getChannelList()['response']['logistics_channel_list'] ?? [],
            fn ($channel) => (int) ($channel['mask_channel_id'] ?? 0) === 0 && ($channel['enabled'] ?? false)
        ));
        usort($channels, fn ($a, $b) => (int) $a['logistics_channel_id'] <=> (int) $b['logistics_channel_id']);

        return $channels;
    }

    // ── forms ───────────────────────────────────────────────────────────

    /** @return array{0: list<array<string, mixed>>, 1: list<array<string, string>>} */
    private function basicInfo(array $items): array
    {
        $columns = [
            $this->col('et_title_product_id', 'รหัสสินค้า', style: 'id'),
            $this->col('et_title_parent_sku', 'Parent SKU'),
            $this->col('et_title_product_name', 'ชื่อสินค้า'),
            $this->col('et_title_product_description', 'รายละเอียดสินค้า'),
            $this->col('et_title_reason', 'เหตุผล', hidden: true),
        ];
        $rows = array_map(fn ($item) => [
            'et_title_product_id' => (string) $item['item_id'],
            'et_title_parent_sku' => (string) ($item['item_sku'] ?? ''),
            'et_title_product_name' => (string) ($item['item_name'] ?? ''),
            'et_title_product_description' => $this->description($item),
        ], $items);

        return [['columns' => $columns, 'hidden_rows' => [1, 2, 4, 5, 6]], $rows];
    }

    private function salesInfo(array $items): array
    {
        $columns = [
            $this->col('et_title_product_id', 'รหัสสินค้า', style: 'id'),
            $this->col('et_title_product_name', 'ชื่อสินค้า'),
            $this->col('et_title_variation_id', 'รหัสตัวเลือกสินค้า'),
            $this->col('et_title_variation_name', 'ชื่อตัวเลือกสินค้า'),
            $this->col('et_title_parent_sku', 'Parent SKU'),
            $this->col('et_title_variation_sku', 'เลข SKU'),
            $this->col('et_title_variation_price', 'ราคา', 'จำเป็นต้องกรอก', row6: 'ระบุราคาสินค้าระหว่าง 1-500000 ราคาของตัวเลือกสินค้าจะต้องต่างกันไม่เกิน 5 เท่า'),
            $this->col('ps_gtin_code', 'GTIN'),
            $this->col('et_title_variation_stock', 'คลัง', 'จำเป็นต้องกรอก'),
            $this->col('ps_cc_installment', 'ผ่อนชำระผ่านบัตรเครดิต', 'จำเป็นต้องกรอก', row6: 'หากต้องการเปิดใช้งานช่องทาง "ผ่อนชำระผ่านบัตรเครดิต" สินค้าจะต้องมีตัวเลือกสินค้าอย่างน้อย 1 ตัวเลือกที่มีราคาเกิน 1000', toggle: true),
            $this->col('ps_minimum_purchase_quantity', 'จำนวนการซื้อขั้นต่ำ', row6: 'จำนวนการซื้อขั้นต่ำ หมายถึงจำนวนสินค้าอย่างน้อยที่สุดที่ผู้ซื้อสามารถสั่งซื้อสินค้าชิ้นนี้ได้ โดยจะนับรวมจากทุกตัวเลือกสินค้าและตั้งค่าเป็น 1 ชิ้นโดยอัตโนมัติ หากจำนวนสินค้าในคลังของคุณมีน้อยกว่าจำนวนสินค้าขั้นต่ำ ผู้ซื้อจะไม่สามารถสั่งซื้อสินค้าชิ้นนี้ได้'),
            $this->col('ps_maximum_purchase_quantity', 'จำนวนสินค้าสูงสุดที่ซื้อได้', row6: '[ต่อคำสั่งซื้อและต่อช่วงเวลา] จำกัดจำนวนสินค้าที่ผู้ซื้อแต่ละคนสามารถซื้อได้ต่อ 1 คำสั่งซื้อหรือต่อช่วงเวลาที่เลือก กรุณากรอกตัวเลขระหว่าง 1-999,999'),
            $this->col('ps_maximum_purchase_quantity_start_date', 'จำนวนสินค้าสูงสุดที่ซื้อได้ - เวลาเริ่มต้น', row6: '[ต่อช่วงเวลา] กรุณาเลือกเวลาเริ่มต้นในรูปแบบ ปี-เดือน-วัน (YYYY-MM-DD) โดยสามารถเลือกได้ตั้งแต่วันพรุ่งนี้เป็นต้นไป'),
            $this->col('ps_maximum_purchase_quantity_time_period', 'จำนวนสินค้าสูงสุดที่ซื้อได้ - ระยะเวลา (วัน)', row6: '[ต่อช่วงเวลา] ช่วงเวลาจำกัดการซื้อจะสิ้นสุดหลังจากวันที่กำหนด กรุณากรอกตัวเลขระหว่าง 1-365'),
            $this->col('ps_maximum_purchase_quantity_end_date', 'จำนวนสินค้าสูงสุดที่ซื้อได้ - วันที่สิ้นสุด', row6: '[ต่อช่วงเวลา] หากคุณเลือกตั้งค่าแบบทำซ้ำ คุณจะต้องเลือกเวลาสิ้นสุดในรูปแบบ ปี-เดือน-วัน (YYYY-MM-DD) โดยระยะเวลาของแต่ละช่วงจะต้องเท่ากันและไม่เกิน 30 วัน เช่นหากคุณตั้งเวลาสิ้นสุดเป็น 7 วัน ช่วงเวลาจำกัดการซื้อจะสิ้นสุดในวันที่ 7 14 21 และ 28'),
            $this->col('et_title_reason', 'เหตุผล', hidden: true),
        ];

        $rows = [];
        foreach ($items as $item) {
            $limit = $item['purchase_limit_info'] ?? [];
            $max = $limit['max_purchase_limit'] ?? [];
            $common = [
                'et_title_product_id' => (string) $item['item_id'],
                'et_title_product_name' => (string) ($item['item_name'] ?? ''),
                'et_title_parent_sku' => (string) ($item['item_sku'] ?? ''),
                'ps_gtin_code' => (string) ($item['gtin_code'] ?? ''),
                'ps_minimum_purchase_quantity' => isset($limit['min_purchase_limit']) ? (string) $limit['min_purchase_limit'] : '',
                'ps_maximum_purchase_quantity' => ! empty($max['purchase_limit']) ? (string) $max['purchase_limit'] : '',
                'ps_maximum_purchase_quantity_start_date' => $this->date($max['start_date'] ?? null),
                'ps_maximum_purchase_quantity_time_period' => ! empty($max['time_period'] ?? $max['period'] ?? null) ? (string) ($max['time_period'] ?? $max['period']) : '',
                'ps_maximum_purchase_quantity_end_date' => $this->date($max['end_date'] ?? null),
            ];
            foreach ($this->variants($item) as $variant) {
                $rows[] = $common + [
                    'et_title_variation_id' => $variant['id'],
                    'et_title_variation_name' => $variant['name'],
                    'et_title_variation_sku' => $variant['sku'],
                    'et_title_variation_price' => $this->number($variant['source']['price_info'][0]['original_price'] ?? null),
                    'ps_gtin_code' => (string) ($variant['source']['gtin_code'] ?? $common['ps_gtin_code']),
                    'et_title_variation_stock' => $this->stock($variant['source']),
                ];
            }
        }

        return [['columns' => $columns, 'hidden_rows' => [1, 2, 4, 5]], $rows];
    }

    private function shippingInfo(array $items, array $channels): array
    {
        $columns = [
            $this->col('et_title_product_id', null, 'รหัสสินค้า', style: 'id'),
            $this->col('et_title_parent_sku', null, 'Parent SKU'),
            $this->col('et_title_product_name', null, 'ชื่อสินค้า'),
            $this->col('et_title_variation_id', null, 'รหัสตัวเลือกสินค้า'),
            $this->col('et_title_variation_name', null, 'ชื่อตัวเลือกสินค้า'),
            $this->col('et_title_product_weight', null, 'น้ำหนัก', 'สามารถกรอกแยกแต่ละตัวเลือกได้'),
            $this->col('et_title_product_length', null, 'ยาว', 'สามารถกรอกแยกแต่ละตัวเลือกได้'),
            $this->col('et_title_product_width', null, 'กว้าง', 'สามารถกรอกแยกแต่ละตัวเลือกได้'),
            $this->col('et_title_product_height', null, 'สูง', 'สามารถกรอกแยกแต่ละตัวเลือกได้'),
        ];
        foreach ($channels as $channel) {
            $id = (int) $channel['logistics_channel_id'];
            $columns[] = $this->col("et_title_product_channel_toggle.{$id}", (string) $channel['logistics_channel_name'], 'การจัดส่ง', row6: $this->channelLimits($channel), toggle: true, span: 3);
            $columns[] = $this->col("et_title_product_channel_cover_fee.{$id}", null, 'ฉันครอบคลุมค่าใช้จ่ายในการจัดส่ง', row6: self::COVER_FEE_HINT, toggle: true);
            $columns[] = $this->col("et_title_product_channel_fee.{$id}", null, 'ค่าจัดส่ง');
        }
        $columns[] = $this->col('et_title_reason', null, 'เหตุผล', hidden: true);

        $rows = [];
        foreach ($items as $item) {
            $logistics = [];
            foreach ($item['logistic_info'] ?? [] as $info) {
                $logistics[(int) $info['logistic_id']] = $info;
            }
            foreach ($this->variants($item) as $variant) {
                $source = $variant['source'];
                $dimension = $source['dimension'] ?? $item['dimension'] ?? [];
                $row = [
                    'et_title_product_id' => (string) $item['item_id'],
                    'et_title_parent_sku' => (string) ($item['item_sku'] ?? ''),
                    'et_title_product_name' => (string) ($item['item_name'] ?? ''),
                    'et_title_variation_id' => $variant['id'],
                    'et_title_variation_name' => $variant['name'],
                    'et_title_product_weight' => $this->number($source['weight'] ?? $item['weight'] ?? null, 2),
                    'et_title_product_length' => $this->number($dimension['package_length'] ?? null),
                    'et_title_product_width' => $this->number($dimension['package_width'] ?? null),
                    'et_title_product_height' => $this->number($dimension['package_height'] ?? null),
                ];
                foreach ($channels as $channel) {
                    $id = (int) $channel['logistics_channel_id'];
                    $info = $logistics[$id] ?? [];
                    $enabled = (bool) ($info['enabled'] ?? false);
                    $fee = $info['shipping_fee'] ?? $info['estimated_shipping_fee'] ?? null;
                    $row["et_title_product_channel_toggle.{$id}"] = $enabled ? self::ON : self::OFF;
                    $row["et_title_product_channel_cover_fee.{$id}"] = ($info['is_free'] ?? false) ? self::ON : self::OFF;
                    $row["et_title_product_channel_fee.{$id}"] = $enabled && $fee !== null && (float) $fee > 0 ? number_format((float) $fee, 2, '.', '') : self::AUTO_FEE;
                }
                $rows[] = $row;
            }
        }

        return [['columns' => $columns, 'hidden_rows' => [1, 2], 'label_row' => 4], $rows];
    }

    private function dtsInfo(ShopeeClient $client, array $items): array
    {
        $columns = [
            $this->col('et_title_product_id', 'รหัสสินค้า', style: 'id'),
            $this->col('et_title_parent_sku', 'Parent SKU'),
            $this->col('et_title_product_name', 'ชื่อสินค้า'),
            $this->col('et_title_product_category', 'หมวดหมู่'),
            $this->col('et_title_non_pre_order_dts', 'ระยะเวลาเตรียมพัสดุสำหรับสินค้าทั่วไป'),
            $this->col('et_title_pre_order_dts_range', 'ระยะเวลาเตรียมพัสดุสำหรับสินค้าพรีออเดอร์'),
            $this->col('et_title_product_dts', 'ระยะเวลาเตรียมพัสดุ', row5: 'กรุณาตรวจสอบข้อจำกัดในคอลัมน์ "ช่วงระยะเวลาเตรียมพัสดุสำหรับสินค้าพรีออเดอร์" และ "ระยะเวลาเตรียมพัสดุสำหรับสินค้าทั่วไป" ก่อนกรอกข้อมูลสินค้านี้'),
            $this->col('et_title_reason', 'เหตุผล', hidden: true),
        ];
        $rows = array_map(function ($item) use ($client) {
            $categoryId = (int) ($item['category_id'] ?? 0);
            $limit = $this->dtsLimit($client, $categoryId);
            $range = $limit['days_to_ship_limit'] ?? [];

            return [
                'et_title_product_id' => (string) $item['item_id'],
                'et_title_parent_sku' => (string) ($item['item_sku'] ?? ''),
                'et_title_product_name' => (string) ($item['item_name'] ?? ''),
                'et_title_product_category' => $this->categoryName($categoryId),
                'et_title_non_pre_order_dts' => isset($limit['non_pre_order_days_to_ship']) ? (string) $limit['non_pre_order_days_to_ship'] : '',
                'et_title_pre_order_dts_range' => isset($range['min_limit'], $range['max_limit']) ? "{$range['min_limit']} - {$range['max_limit']}" : '',
                'et_title_product_dts' => isset($item['pre_order']['days_to_ship']) ? (string) $item['pre_order']['days_to_ship'] : '',
            ];
        }, $items);

        return [['columns' => $columns, 'hidden_rows' => [1, 2, 4, 6]], $rows];
    }

    private function mediaInfo(array $items): array
    {
        $maxOptions = 1;
        foreach ($items as $item) {
            $maxOptions = max($maxOptions, count($item['_models']['tier_variation'][0]['option_list'] ?? []));
        }

        $columns = [
            $this->col('et_title_product_id', 'รหัสสินค้า', style: 'id'),
            $this->col('et_title_parent_sku', 'Parent SKU'),
            $this->col('et_title_product_name', 'ชื่อสินค้า'),
            $this->col('et_title_product_category', 'หมวดหมู่'),
            $this->col('ps_item_cover_image', 'ภาพปก', 'จำเป็นต้องกรอก', 'กรุณาใส่ลิงก์ของรูปภาพ โดยสินค้าแต่ละชิ้นจะต้องมีรูปภาพอย่างน้อย 1 รูป'),
        ];
        for ($i = 1; $i <= self::IMAGE_SLOTS; $i++) {
            $columns[] = $this->col("ps_item_image.{$i}", "รูปภาพ {$i}", 'ตัวเลือกเสริม', 'กรุณาใส่ลิงก์รูปภาพ');
        }
        $columns[] = $this->col('ps_new_size_chart', 'แบบฟอร์มตารางขนาดสินค้า', 'เงื่อนไขบังคับที่ต้องเลือก', 'กรุณากรอกรหัสแบบฟอร์มตารางขนาดสินค้า (ดูได้ในหน้ารายการตารางขนาดสินค้า)', 'กรุณากรอกรหัสแบบฟอร์มตารางขนาดสินค้า');
        $columns[] = $this->col('et_title_size_chart', 'รูปภาพตารางขนาดสินค้า', 'เงื่อนไขบังคับที่ต้องเลือก', 'เลือกกรอกข้อมูลในช่องแบบฟอร์มตารางขนาดสินค้าหรือรูปภาพตารางขนาดสินค้าช่องใดช่องหนึ่ง หากคุณกรอกทั้ง 2 ช่อง ระบบจะเลือกใช้แบบฟอร์มเป็นหลัก', "กรอกลิงก์ที่นี่\nขนาดไฟล์: ไม่เกิน 2Mb \nความละเอียดไม่เกิน 1280x1280px\nนามสกุลไฟล์: PDF,JPG,PNG");
        $columns[] = $this->col('et_title_variation_1', 'ชื่อตัวเลือก 1', 'ไม่สามารถแก้ไขได้');
        for ($i = 1; $i <= $maxOptions; $i++) {
            $columns[] = $this->col("et_title_option_{$i}_for_variation_1", "ชื่อตัวเลือก {$i}", 'ไม่สามารถแก้ไขได้');
            $columns[] = $this->col("et_title_option_image_{$i}_for_variation_1", "รูปภาพตัวเลือก {$i}", 'ตัวเลือกเสริม', $i === 1 ? 'หากสินค้าของคุณมีตัวเลือกสินค้า คุณจะสามารถอัปโหลดรูปภาพได้ตัวเลือกละ 1 รูป โดยหากคุณเลือกอัปโหลดรูปภาพสำหรับตัวเลือกสินค้า คุณจะต้องอัปโหลดรูปภาพสำหรับทุกตัวเลือก' : null);
        }
        $columns[] = $this->col('et_title_reason', 'เหตุผล', hidden: true);

        $rows = array_map(function ($item) {
            $images = array_values($item['image']['image_url_list'] ?? []);
            $row = [
                'et_title_product_id' => (string) $item['item_id'],
                'et_title_parent_sku' => (string) ($item['item_sku'] ?? ''),
                'et_title_product_name' => (string) ($item['item_name'] ?? ''),
                'et_title_product_category' => $this->categoryName((int) ($item['category_id'] ?? 0)),
                'ps_item_cover_image' => (string) ($images[0] ?? ''),
                'ps_new_size_chart' => ! empty($item['size_chart_id']) ? (string) $item['size_chart_id'] : '',
                'et_title_size_chart' => (string) ($item['size_chart'] ?? ''),
            ];
            for ($i = 1; $i <= self::IMAGE_SLOTS; $i++) {
                $row["ps_item_image.{$i}"] = (string) ($images[$i] ?? '');
            }
            $tier = $item['_models']['tier_variation'][0] ?? null;
            if ($tier) {
                $row['et_title_variation_1'] = (string) ($tier['name'] ?? '');
                foreach (array_values($tier['option_list'] ?? []) as $i => $option) {
                    $row['et_title_option_'.($i + 1).'_for_variation_1'] = (string) ($option['option'] ?? '');
                    $row['et_title_option_image_'.($i + 1).'_for_variation_1'] = (string) ($option['image']['image_url'] ?? '');
                }
            }

            return $row;
        }, $items);

        return [['columns' => $columns, 'hidden_rows' => [1, 2]], $rows];
    }

    // ── helpers ─────────────────────────────────────────────────────────

    /**
     * One column: its key (row 1), label (row 3, or row 4 on the shipping form, where row 3 holds the
     * channel names), and the required-flag / hint rows.
     */
    private function col(string $key, ?string $row3, ?string $row4 = null, ?string $row5 = null, ?string $row6 = null, bool $hidden = false, bool $toggle = false, int $span = 1, string $style = 'text'): array
    {
        return ['key' => $key, 'rows' => [3 => $row3, 4 => $row4, 5 => $row5, 6 => $row6], 'hidden' => $hidden, 'toggle' => $toggle, 'span' => $span, 'style' => $style];
    }

    /**
     * Every sellable variant of an item: its models, or the item itself when it has none.
     *
     * @return list<array{id: string, name: string, sku: string, source: array<string, mixed>}>
     */
    private function variants(array $item): array
    {
        $models = $item['_models']['model'] ?? [];
        if ($models === []) {
            return [['id' => '', 'name' => '', 'sku' => (string) ($item['item_sku'] ?? ''), 'source' => $item]];
        }

        return array_map(fn ($model) => [
            'id' => (string) $model['model_id'],
            'name' => (string) ($model['model_name'] ?? ''),
            'sku' => (string) ($model['model_sku'] ?? ''),
            'source' => $model,
        ], $models);
    }

    private function description(array $item): string
    {
        $description = (string) ($item['description'] ?? '');
        if ($description === '') {
            $texts = [];
            foreach ($item['description_info']['extended_description']['field_list'] ?? [] as $field) {
                if (($field['field_type'] ?? null) === 'text' && ($field['text'] ?? '') !== '') {
                    $texts[] = (string) $field['text'];
                }
            }
            $description = implode("\n", $texts);
        }

        return $description;
    }

    /** Seller stock (what Seller Center's "คลัง" column shows): seller_stock summed, else the older stock_info. */
    private function stock(array $source): string
    {
        $seller = $source['stock_info_v2']['seller_stock'] ?? null;
        if (is_array($seller)) {
            return (string) array_sum(array_map(fn ($s) => (int) ($s['stock'] ?? 0), $seller));
        }
        if (isset($source['stock_info'][0]['normal_stock'])) {
            return (string) $source['stock_info'][0]['normal_stock'];
        }

        return '';
    }

    private function number(mixed $value, ?int $decimals = null): string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if ($decimals !== null) {
            return number_format((float) $value, $decimals, '.', '');
        }
        $float = (float) $value;

        return $float == (int) $float ? (string) (int) $float : (string) $float;
    }

    private function date(mixed $timestamp): string
    {
        return is_numeric($timestamp) && (int) $timestamp > 0 ? date('Y-m-d', (int) $timestamp) : '';
    }

    private function dtsLimit(ShopeeClient $client, int $categoryId): array
    {
        if ($categoryId <= 0) {
            return [];
        }
        if (! array_key_exists($categoryId, $this->dtsLimits)) {
            try {
                $this->dtsLimits[$categoryId] = $client->getItemLimit($categoryId)['response']['dts_limit'] ?? [];
            } catch (RuntimeException) {
                $this->dtsLimits[$categoryId] = [];
            }
        }

        return $this->dtsLimits[$categoryId];
    }

    /** The channel's weight / size limits, worded as Seller Center's row-6 note. */
    private function channelLimits(array $channel): string
    {
        $weight = $channel['weight_limit'] ?? [];
        $size = $channel['item_max_dimension'] ?? [];
        $lines = [];
        if (isset($weight['item_min_weight'], $weight['item_max_weight'])) {
            $lines[] = sprintf('ข้อจำกัดน้ำหนัก : ขั้นต่ำ%.3fkg-สูงสุด%.3fkg', $weight['item_min_weight'], $weight['item_max_weight']);
        }
        if (! empty($size['dimension_sum'])) {
            $lines[] = sprintf(' ผลรวมขนาด <%.2f ข้อจำกัดขนาด : กว้าง <%s, ยาว <%s, สูง <%s', $size['dimension_sum'], $size['width'] ?? '', $size['length'] ?? '', $size['height'] ?? '');
        }
        $lines[] = 'ระบบจะคำนวณค่าจัดส่งจากน้ำหนักและขนาดโดยอัตโนมัติ';

        return implode("\n", $lines);
    }

    /** @param  array{columns: list<array<string, mixed>>, hidden_rows: list<int>, label_row?: int}  $layout */
    private function writeSheet(string $path, string $form, string $shopeeShopId, array $filters, array $layout, array $rows): void
    {
        $columns = $layout['columns'];
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('Sheet1');
        $keys = array_column($columns, 'key');
        $last = Coordinate::stringFromColumnIndex(count($columns));
        $firstData = 7;
        $lastData = max($firstData, $firstData + count($rows) - 1);

        $condition = array_filter([
            'item_status' => $filters['status'] ?? null,
            'category_id' => isset($filters['category']) ? (int) $filters['category'] : null,
            'keyword' => ($filters['search'] ?? '') !== '' ? $filters['search'] : null,
        ]);
        $meta = [$form, md5(implode('', $keys)), '0', $shopeeShopId, json_encode(['search_condition' => (object) $condition], JSON_UNESCAPED_UNICODE)];

        foreach ($columns as $i => $column) {
            $letter = Coordinate::stringFromColumnIndex($i + 1);
            $sheet->setCellValueExplicit("{$letter}1", $column['key'], DataType::TYPE_STRING);
            foreach ($column['rows'] as $row => $text) {
                if ($text !== null) {
                    $sheet->setCellValueExplicit("{$letter}{$row}", $text, DataType::TYPE_STRING);
                }
            }
            if ($column['span'] > 1) {
                $end = Coordinate::stringFromColumnIndex($i + $column['span']);
                $sheet->mergeCells("{$letter}3:{$end}3");
            }
            $dimension = $sheet->getColumnDimension($letter);
            $dimension->setWidth(20);
            if ($column['hidden']) {
                $dimension->setVisible(false);
            }
            $sheet->getStyle("{$letter}1:{$letter}{$lastData}")->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
            if ($column['toggle']) {
                $validation = $sheet->getCell("{$letter}{$firstData}")->getDataValidation();
                $validation->setType(DataValidation::TYPE_LIST)->setAllowBlank(true)->setShowDropDown(true)->setFormula1('"'.self::ON.','.self::OFF.'"');
                $validation->setSqref("{$letter}{$firstData}:{$letter}".($firstData + 1000));
            }
        }
        foreach ($meta as $i => $value) {
            $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).'2', $value, DataType::TYPE_STRING);
        }

        foreach ($rows as $r => $row) {
            foreach ($keys as $i => $key) {
                $value = $row[$key] ?? '';
                if ($value !== '') {
                    $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).($firstData + $r), $value, DataType::TYPE_STRING);
                }
            }
        }

        for ($row = 1; $row <= 6; $row++) {
            $sheet->getRowDimension($row)->setRowHeight(70);
            if (in_array($row, $layout['hidden_rows'], true)) {
                $sheet->getRowDimension($row)->setVisible(false);
            }
        }
        $sheet->getStyle("A1:{$last}6")->getAlignment()->setHorizontal(Alignment::HORIZONTAL_CENTER)->setVertical(Alignment::VERTICAL_CENTER)->setWrapText(true);
        $sheet->getStyle('A'.($layout['label_row'] ?? 3).":{$last}".($layout['label_row'] ?? 3))->getFont()->setBold(true);
        if (($layout['label_row'] ?? 3) === 4) {
            $sheet->getStyle("A3:{$last}3")->getFont()->setBold(true);
        }
        $sheet->freezePane('A5');

        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();
    }
}
