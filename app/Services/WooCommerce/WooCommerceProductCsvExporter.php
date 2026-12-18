<?php

namespace App\Services\WooCommerce;

use RuntimeException;

/**
 * Writes a WooCommerce store's products (live, through the REST API — read-only) as the CSV that
 * WooCommerce's own Products → Export screen produces: same columns, same value formats
 * (published 1 / 0 / -1, "In stock?" 1 / 0 / backorder, categories "Parent > Child", descriptions
 * with literal \n, "Meta: key" columns, ...), so the file opens like a WordPress export and
 * re-imports through Products → Import. Variations follow their parent row.
 *
 * Two passes: the products are fetched page by page into a temp JSON-lines file (a store's meta —
 * Elementor data, oEmbed caches — can be large), then the header is known (how many attribute
 * columns, which meta keys) and the CSV is written.
 */
class WooCommerceProductCsvExporter
{
    private const PER_PAGE = 50;

    /** key => [English header (WooCommerce core), Thai header (WooCommerce th translation)] */
    private const COLUMNS = [
        'id' => ['ID', 'ID'],
        'type' => ['Type', 'ชนิด'],
        'sku' => ['SKU', 'รหัสสินค้า'],
        'global_unique_id' => ['GTIN, UPC, EAN, or ISBN', 'GTIN, UPC, EAN, or ISBN'],
        'name' => ['Name', 'ชื่อ'],
        'published' => ['Published', 'เผยแพร่แล้ว'],
        'featured' => ['Is featured?', 'เป็นรายการเด่นหรือไม่'],
        'catalog_visibility' => ['Visibility in catalog', 'การมองเห็นในแค็ตตาล็อก'],
        'short_description' => ['Short description', 'คำอธิบายแบบย่อ'],
        'description' => ['Description', 'คำอธิบาย'],
        'date_on_sale_from' => ['Date sale price starts', 'วันเริ่มต้นลดราคา'],
        'date_on_sale_to' => ['Date sale price ends', 'วันสิ้นสุดการลดราคา'],
        'tax_status' => ['Tax status', 'สถานะภาษี'],
        'tax_class' => ['Tax class', 'กลุ่มภาษี'],
        'stock_status' => ['In stock?', 'มีสินค้าในคลังสินค้า?'],
        'stock' => ['Stock', 'คลังสินค้า'],
        'low_stock_amount' => ['Low stock amount', 'สินค้าคงคลังเหลือน้อย'],
        'backorders' => ['Backorders allowed?', 'อนุญาตให้จองสินค้าหรือไม่'],
        'sold_individually' => ['Sold individually?', 'จำกัดการขายแค่ 1 ชิ้นหรือไม่?'],
        'weight' => ['Weight (kg)', 'น้ำหนัก (กก.)'],
        'length' => ['Length (cm)', 'ยาว (เซนติเมตร)'],
        'width' => ['Width (cm)', 'กว้าง (เซนติเมตร)'],
        'height' => ['Height (cm)', 'สูง (เซนติเมตร)'],
        'reviews_allowed' => ['Allow customer reviews?', 'เปิดให้ผู้ใช้รีวิวสินค้า?'],
        'purchase_note' => ['Purchase note', 'บันทึกในการสั่งซื้อ'],
        'sale_price' => ['Sale price', 'ราคาที่ลด'],
        'regular_price' => ['Regular price', 'ราคาปกติ'],
        'category_ids' => ['Categories', 'หมวดหมู่'],
        'tag_ids' => ['Tags', 'ป้ายกำกับ'],
        'shipping_class_id' => ['Shipping class', 'ประเภทการจัดส่ง'],
        'images' => ['Images', 'ไฟล์รูปภาพ'],
        'download_limit' => ['Download limit', 'ลิมิตจำนวนดาวน์โหลด'],
        'download_expiry' => ['Download expiry days', 'วันหมดอายุดาวน์โหลด'],
        'parent_id' => ['Parent', 'หลัก'],
        'grouped_products' => ['Grouped products', 'สินค้ากลุ่ม'],
        'upsell_ids' => ['Upsells', 'Up-sells'],
        'cross_sell_ids' => ['Cross-sells', 'Cross-sells'],
        'product_url' => ['External URL', 'URL ภายนอก'],
        'button_text' => ['Button text', 'ข้อความของปุ่ม'],
        'menu_order' => ['Position', 'ตำแหน่ง'],
    ];

    /** Product fields that are not a taxonomy column even though they hold {id, name} lists. */
    private const NOT_TAXONOMIES = ['categories', 'tags', 'images', 'attributes', 'default_attributes', 'downloads', 'meta_data', 'variations', 'grouped_products', 'related_ids', 'upsell_ids', 'cross_sell_ids', '_links'];

    /** @var array<int, string> term id => "Parent > Child" */
    private array $categoryPaths = [];

    /** @var array<string, string> shipping class slug => name */
    private array $shippingClasses = [];

    /** @var array<int, string> product id => SKU (for parent / grouped / up-sell / cross-sell references) */
    private array $skuById = [];

    /** @var array<int, true> product ids referenced but not exported */
    private array $referencedIds = [];

    private int $maxAttributes = 0;

    private int $maxDownloads = 0;

    private bool $hasDefaults = false;

    /** @var array<string, string> taxonomy field => header */
    private array $taxonomies = [];

    /** @var array<string, true> meta keys, in first-seen order */
    private array $metaKeys = [];

    /**
     * @param  array{status?: string, type?: string, category?: int, stock_status?: string, search?: string}  $filters  WooCommerce /products filters
     * @param  array{language?: 'th'|'en', include_meta?: bool}  $options
     * @param  ?callable(int $done, int $total): void  $progress  called after every page (may throw to cancel)
     * @return int rows written (products + variations)
     */
    public function write(WooCommerceClient $client, array $filters, array $options, string $path, ?callable $progress = null): int
    {
        $language = ($options['language'] ?? 'th') === 'en' ? 'en' : 'th';
        $includeMeta = (bool) ($options['include_meta'] ?? true);

        $this->loadCategoryPaths($client);
        $this->loadShippingClasses($client);

        $buffer = tempnam(sys_get_temp_dir(), 'wcexp');
        $out = fopen($buffer, 'w');
        $count = 0;

        try {
            $page = 1;
            do {
                $result = $client->searchProducts(array_filter($filters, fn ($v) => $v !== null && $v !== ''), $page, self::PER_PAGE);
                foreach ($result['items'] as $product) {
                    $this->skuById[(int) $product['id']] = (string) ($product['sku'] ?? '');
                    fwrite($out, json_encode($this->productRow($product, $includeMeta), JSON_UNESCAPED_UNICODE)."\n");
                    $count++;

                    if (($product['type'] ?? '') === 'variable' && ! empty($product['variations'])) {
                        foreach ($this->variations($client, (int) $product['id']) as $variation) {
                            $this->skuById[(int) $variation['id']] = (string) ($variation['sku'] ?? '');
                            fwrite($out, json_encode($this->variationRow($variation, $product, $includeMeta), JSON_UNESCAPED_UNICODE)."\n");
                            $count++;
                        }
                    }
                }
                if ($progress) {
                    $progress(min($page * self::PER_PAGE, $result['total']), $result['total']);
                }
                $page++;
            } while ($page <= $result['total_pages']);

            fclose($out);
            $this->loadReferencedSkus($client);
            $this->writeCsv($buffer, $path, $language);
        } finally {
            if (is_resource($out)) {
                fclose($out);
            }
            @unlink($buffer);
        }

        return $count;
    }

    private function loadCategoryPaths(WooCommerceClient $client): void
    {
        $terms = [];
        $page = 1;
        do {
            $fetched = $client->getCategories($page);
            foreach ($fetched as $term) {
                $terms[(int) $term['id']] = ['name' => (string) $term['name'], 'parent' => (int) ($term['parent'] ?? 0)];
            }
            $page++;
        } while (count($fetched) === 100);

        foreach ($terms as $id => $term) {
            $names = [];
            $seen = [];
            for ($node = $id; $node && isset($terms[$node]) && ! isset($seen[$node]); $node = $terms[$node]['parent']) {
                $seen[$node] = true;
                array_unshift($names, $this->escapeTerm(html_entity_decode($terms[$node]['name'], ENT_QUOTES)));
            }
            $this->categoryPaths[$id] = implode(' > ', $names);
        }
    }

    private function loadShippingClasses(WooCommerceClient $client): void
    {
        try {
            foreach ($client->getShippingClasses() as $class) {
                $this->shippingClasses[(string) $class['slug']] = html_entity_decode((string) $class['name'], ENT_QUOTES);
            }
        } catch (RuntimeException) {
            // no shipping classes endpoint / permission — the slug is written instead
        }
    }

    /** @return list<array<string, mixed>> */
    private function variations(WooCommerceClient $client, int $productId): array
    {
        $all = [];
        $page = 1;
        do {
            $fetched = $client->listVariations($productId, $page);
            array_push($all, ...$fetched);
            $page++;
        } while (count($fetched) === 100);

        return $all;
    }

    /** SKUs of products referenced (parent / grouped / up-sell / cross-sell) but outside the export. */
    private function loadReferencedSkus(WooCommerceClient $client): void
    {
        $missing = array_values(array_diff(array_keys($this->referencedIds), array_keys($this->skuById)));
        foreach (array_chunk($missing, 100) as $ids) {
            $result = $client->searchProducts(['include' => implode(',', $ids)], 1, 100);
            foreach ($result['items'] as $product) {
                $this->skuById[(int) $product['id']] = (string) ($product['sku'] ?? '');
            }
        }
    }

    /** @return array<string, string> */
    private function productRow(array $p, bool $includeMeta): array
    {
        $downloadable = (bool) ($p['downloadable'] ?? false);
        $row = [
            'id' => (string) $p['id'],
            'type' => $this->type((string) ($p['type'] ?? 'simple'), $p),
            'sku' => (string) ($p['sku'] ?? ''),
            'global_unique_id' => (string) ($p['global_unique_id'] ?? ''),
            'name' => html_entity_decode((string) ($p['name'] ?? ''), ENT_QUOTES),
            'published' => $this->published((string) ($p['status'] ?? '')),
            'featured' => $this->bool($p['featured'] ?? false),
            'catalog_visibility' => (string) ($p['catalog_visibility'] ?? ''),
            'short_description' => $this->description($p['short_description'] ?? ''),
            'description' => $this->description($p['description'] ?? ''),
            'date_on_sale_from' => $this->date($p['date_on_sale_from'] ?? null),
            'date_on_sale_to' => $this->date($p['date_on_sale_to'] ?? null),
            'tax_status' => (string) ($p['tax_status'] ?? ''),
            'tax_class' => (string) ($p['tax_class'] ?? ''),
            'stock_status' => $this->stockStatus((string) ($p['stock_status'] ?? '')),
            'stock' => ($p['manage_stock'] ?? false) === true && ($p['stock_quantity'] ?? null) !== null ? (string) $p['stock_quantity'] : '',
            'low_stock_amount' => isset($p['low_stock_amount']) && $p['low_stock_amount'] !== null ? (string) $p['low_stock_amount'] : '',
            'backorders' => $this->backorders((string) ($p['backorders'] ?? 'no')),
            'sold_individually' => $this->bool($p['sold_individually'] ?? false),
            'weight' => (string) ($p['weight'] ?? ''),
            'length' => (string) ($p['dimensions']['length'] ?? ''),
            'width' => (string) ($p['dimensions']['width'] ?? ''),
            'height' => (string) ($p['dimensions']['height'] ?? ''),
            'reviews_allowed' => $this->bool($p['reviews_allowed'] ?? false),
            'purchase_note' => $this->description($p['purchase_note'] ?? ''),
            'sale_price' => (string) ($p['sale_price'] ?? ''),
            'regular_price' => (string) ($p['regular_price'] ?? ''),
            'category_ids' => implode(', ', array_map(fn ($c) => $this->categoryPaths[(int) $c['id']] ?? $this->escapeTerm(html_entity_decode((string) $c['name'], ENT_QUOTES)), $p['categories'] ?? [])),
            'tag_ids' => $this->termNames($p['tags'] ?? []),
            'shipping_class_id' => $this->shippingClass((string) ($p['shipping_class'] ?? '')),
            'images' => implode(', ', array_map(fn ($i) => (string) $i['src'], $p['images'] ?? [])),
            'download_limit' => $downloadable && ($p['download_limit'] ?? -1) != -1 ? (string) $p['download_limit'] : '',
            'download_expiry' => $downloadable && ($p['download_expiry'] ?? -1) != -1 ? (string) $p['download_expiry'] : '',
            'parent_id' => $this->reference((int) ($p['parent_id'] ?? 0)),
            'grouped_products' => $this->references($p['grouped_products'] ?? []),
            'upsell_ids' => $this->references($p['upsell_ids'] ?? []),
            'cross_sell_ids' => $this->references($p['cross_sell_ids'] ?? []),
            'product_url' => (string) ($p['external_url'] ?? ''),
            'button_text' => (string) ($p['button_text'] ?? ''),
            'menu_order' => (string) ($p['menu_order'] ?? 0),
        ];

        // Brands and any other taxonomy the store exposes on products (e.g. a theme's "Vehicles")
        foreach ($p as $field => $value) {
            if (in_array($field, self::NOT_TAXONOMIES, true) || ! $this->isTermList($value)) {
                continue;
            }
            $this->taxonomies[$field] ??= ucfirst(str_replace(['_', '-'], ' ', $field));
            $row["tax:{$field}"] = $this->termNames($value);
        }

        $defaults = [];
        foreach ($p['default_attributes'] ?? [] as $default) {
            $defaults[$this->attributeKey($default)] = (string) ($default['option'] ?? '');
        }
        $i = 0;
        foreach ($p['attributes'] ?? [] as $attribute) {
            $i++;
            $row["attr:{$i}:name"] = html_entity_decode((string) ($attribute['name'] ?? ''), ENT_QUOTES);
            $row["attr:{$i}:value"] = implode(', ', array_map(fn ($o) => $this->escapeTerm((string) $o), $attribute['options'] ?? []));
            $row["attr:{$i}:visible"] = $this->bool($attribute['visible'] ?? false);
            $row["attr:{$i}:global"] = ((int) ($attribute['id'] ?? 0)) > 0 ? '1' : '0';
            if (($p['type'] ?? '') === 'variable') {
                $row["attr:{$i}:default"] = $defaults[$this->attributeKey($attribute)] ?? '';
                $this->hasDefaults = true;
            }
        }
        $this->maxAttributes = max($this->maxAttributes, $i);

        if ($downloadable) {
            $d = 0;
            foreach ($p['downloads'] ?? [] as $download) {
                $d++;
                $row["dl:{$d}:id"] = (string) ($download['id'] ?? '');
                $row["dl:{$d}:name"] = (string) ($download['name'] ?? '');
                $row["dl:{$d}:url"] = (string) ($download['file'] ?? '');
            }
            $this->maxDownloads = max($this->maxDownloads, $d);
        }

        return $includeMeta ? $row + $this->meta($p['meta_data'] ?? []) : $row;
    }

    /** @return array<string, string> */
    private function variationRow(array $v, array $parent, bool $includeMeta): array
    {
        $parentId = (int) $parent['id'];
        $this->skuById[$parentId] = (string) ($parent['sku'] ?? '');
        $downloadable = (bool) ($v['downloadable'] ?? false);
        // a variation of a draft parent shows the parent's status, as WooCommerce's exporter does
        $status = ($parent['status'] ?? '') === 'draft' ? 'draft' : (string) ($v['status'] ?? '');

        $row = [
            'id' => (string) $v['id'],
            'type' => $this->type('variation', $v),
            'sku' => (string) ($v['sku'] ?? ''),
            'global_unique_id' => (string) ($v['global_unique_id'] ?? ''),
            'name' => html_entity_decode((string) ($v['name'] ?? $parent['name'] ?? ''), ENT_QUOTES),
            'published' => $this->published($status),
            'featured' => '0',
            'catalog_visibility' => 'visible',
            'short_description' => '',
            'description' => $this->description($v['description'] ?? ''),
            'date_on_sale_from' => $this->date($v['date_on_sale_from'] ?? null),
            'date_on_sale_to' => $this->date($v['date_on_sale_to'] ?? null),
            'tax_status' => (string) ($v['tax_status'] ?? ''),
            'tax_class' => (string) ($v['tax_class'] ?? ''),
            'stock_status' => $this->stockStatus((string) ($v['stock_status'] ?? '')),
            'stock' => ($v['manage_stock'] ?? false) === true && ($v['stock_quantity'] ?? null) !== null ? (string) $v['stock_quantity'] : '',
            'low_stock_amount' => isset($v['low_stock_amount']) && $v['low_stock_amount'] !== null ? (string) $v['low_stock_amount'] : '',
            'backorders' => $this->backorders((string) ($v['backorders'] ?? 'no')),
            'sold_individually' => '0',
            'weight' => (string) ($v['weight'] ?? ''),
            'length' => (string) ($v['dimensions']['length'] ?? ''),
            'width' => (string) ($v['dimensions']['width'] ?? ''),
            'height' => (string) ($v['dimensions']['height'] ?? ''),
            'reviews_allowed' => '0',
            'purchase_note' => '',
            'sale_price' => (string) ($v['sale_price'] ?? ''),
            'regular_price' => (string) ($v['regular_price'] ?? ''),
            'category_ids' => '',
            'tag_ids' => '',
            'shipping_class_id' => $this->shippingClass((string) ($v['shipping_class'] ?? '')),
            'images' => isset($v['image']['src']) ? (string) $v['image']['src'] : '',
            'download_limit' => $downloadable && ($v['download_limit'] ?? -1) != -1 ? (string) $v['download_limit'] : '',
            'download_expiry' => $downloadable && ($v['download_expiry'] ?? -1) != -1 ? (string) $v['download_expiry'] : '',
            'parent_id' => $this->reference($parentId),
            'grouped_products' => '',
            'upsell_ids' => '',
            'cross_sell_ids' => '',
            'product_url' => '',
            'button_text' => '',
            'menu_order' => (string) ($v['menu_order'] ?? 0),
        ];

        $i = 0;
        foreach ($v['attributes'] ?? [] as $attribute) {
            $i++;
            $row["attr:{$i}:name"] = html_entity_decode((string) ($attribute['name'] ?? ''), ENT_QUOTES);
            $row["attr:{$i}:value"] = $this->escapeTerm((string) ($attribute['option'] ?? ''));
            $row["attr:{$i}:visible"] = '';
            $row["attr:{$i}:global"] = ((int) ($attribute['id'] ?? 0)) > 0 ? '1' : '0';
        }
        $this->maxAttributes = max($this->maxAttributes, $i);

        if ($downloadable) {
            $d = 0;
            foreach ($v['downloads'] ?? [] as $download) {
                $d++;
                $row["dl:{$d}:id"] = (string) ($download['id'] ?? '');
                $row["dl:{$d}:name"] = (string) ($download['name'] ?? '');
                $row["dl:{$d}:url"] = (string) ($download['file'] ?? '');
            }
            $this->maxDownloads = max($this->maxDownloads, $d);
        }

        return $includeMeta ? $row + $this->meta($v['meta_data'] ?? []) : $row;
    }

    private function writeCsv(string $buffer, string $path, string $language): void
    {
        $th = $language === 'th';
        $keys = array_keys(self::COLUMNS);
        $header = array_map(fn ($labels) => $labels[$th ? 1 : 0], self::COLUMNS);

        foreach ($this->taxonomies as $field => $label) {
            $keys[] = "tax:{$field}";
            $header[] = $label;
        }
        for ($d = 1; $d <= $this->maxDownloads; $d++) {
            array_push($keys, "dl:{$d}:id", "dl:{$d}:name", "dl:{$d}:url");
            array_push($header, "Download {$d} ID", "Download {$d} name", "Download {$d} URL");
        }
        for ($i = 1; $i <= $this->maxAttributes; $i++) {
            array_push($keys, "attr:{$i}:name", "attr:{$i}:value", "attr:{$i}:visible", "attr:{$i}:global");
            array_push($header, ...($th
                ? ["ชื่อคุณสมบัติ {$i}", "ค่าคุณสมบัติ {$i}", "คุณสมบัติภายนอกที่เห็นได้ {$i}", "คุณสมบัติทั่วไป {$i}"]
                : ["Attribute {$i} name", "Attribute {$i} value(s)", "Attribute {$i} visible", "Attribute {$i} global"]));
            if ($this->hasDefaults) {
                $keys[] = "attr:{$i}:default";
                $header[] = "Attribute {$i} default";
            }
        }
        foreach (array_keys($this->metaKeys) as $metaKey) {
            $keys[] = "meta:{$metaKey}";
            $header[] = ($th ? 'Meta : ' : 'Meta: ').$metaKey;
        }

        $in = fopen($buffer, 'r');
        $out = fopen($path, 'w');
        fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM, as WooCommerce writes it (Excel reads Thai correctly)
        fputcsv($out, $header);
        while (($line = fgets($in)) !== false) {
            $row = json_decode($line, true);
            // references are resolved now that every exported / referenced SKU is known
            foreach (['parent_id', 'grouped_products', 'upsell_ids', 'cross_sell_ids'] as $ref) {
                $row[$ref] = $this->resolveReferences($row[$ref] ?? '');
            }
            fputcsv($out, array_map(fn ($key) => $row[$key] ?? '', $keys));
        }
        fclose($in);
        fclose($out);
    }

    private function type(string $type, array $p): string
    {
        $types = [$type];
        if ($p['virtual'] ?? false) {
            $types[] = 'virtual';
        }
        if ($p['downloadable'] ?? false) {
            $types[] = 'downloadable';
        }

        return implode(', ', $types);
    }

    private function published(string $status): string
    {
        return match ($status) {
            'publish' => '1',
            'private' => '0',
            default => '-1',
        };
    }

    private function bool(mixed $value): string
    {
        return $value ? '1' : '0';
    }

    /** WooCommerce writes line breaks as a literal \n (and an existing literal \n as \\n). */
    private function description(mixed $text): string
    {
        $text = str_replace('\n', '\\\\n', (string) $text);

        return str_replace(["\r\n", "\n"], '\n', $text);
    }

    private function date(?string $value): string
    {
        return $value ? substr($value, 0, 10) : '';
    }

    private function stockStatus(string $status): string
    {
        return match ($status) {
            'instock' => '1',
            'outofstock' => '0',
            'onbackorder' => 'backorder',
            default => '',
        };
    }

    private function backorders(string $value): string
    {
        return match ($value) {
            'yes' => '1',
            'notify' => 'notify',
            default => '0',
        };
    }

    private function shippingClass(string $slug): string
    {
        return $slug === '' ? '' : ($this->shippingClasses[$slug] ?? $slug);
    }

    /** A term name inside a comma-separated list: its own commas are escaped, as WooCommerce does. */
    private function escapeTerm(string $name): string
    {
        return str_replace(',', '\\,', $name);
    }

    private function termNames(array $terms): string
    {
        return implode(', ', array_map(fn ($t) => $this->escapeTerm(html_entity_decode((string) ($t['name'] ?? ''), ENT_QUOTES)), $terms));
    }

    private function isTermList(mixed $value): bool
    {
        return is_array($value) && $value !== [] && array_is_list($value)
            && is_array($value[0]) && isset($value[0]['id'], $value[0]['name']);
    }

    private function attributeKey(array $attribute): string
    {
        return ((int) ($attribute['id'] ?? 0)) > 0 ? 'id:'.$attribute['id'] : 'name:'.mb_strtolower((string) ($attribute['name'] ?? ''));
    }

    /** A product reference, resolved to SKU or "id:N" when the CSV is written. */
    private function reference(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $this->referencedIds[$id] = true;

        return "@{$id}";
    }

    private function references(array $ids): string
    {
        return implode(',', array_filter(array_map(fn ($id) => $this->reference((int) $id), $ids)));
    }

    private function resolveReferences(string $value): string
    {
        if ($value === '') {
            return '';
        }

        return implode(',', array_map(function (string $ref) {
            $id = (int) ltrim($ref, '@');
            $sku = $this->skuById[$id] ?? '';

            return $sku !== '' ? $sku : "id:{$id}";
        }, explode(',', $value)));
    }

    /**
     * Scalar meta only (WooCommerce's exporter skips arrays / objects); a key repeated on one
     * product keeps its last value, as there.
     *
     * @return array<string, string>
     */
    private function meta(array $metaData): array
    {
        $row = [];
        foreach ($metaData as $meta) {
            $key = (string) ($meta['key'] ?? '');
            $value = $meta['value'] ?? null;
            if ($key === '' || ! (is_scalar($value) || $value === null)) {
                continue;
            }
            $this->metaKeys[$key] = true;
            $row["meta:{$key}"] = is_bool($value) ? ($value ? '1' : '') : (string) $value;
        }

        return $row;
    }
}
