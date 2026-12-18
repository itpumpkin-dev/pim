<?php

namespace App\Services\Lazada;

use App\Models\LazadaCategory;
use App\Models\Product;
use Illuminate\Support\Carbon;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * "Export สินค้า" for Lazada, to look at only: a shop's products as they are on Lazada now
 * (`/products/get`, read-only) in a plain xlsx — one row per SKU, plus a sheet of every product's
 * category attributes. Not Seller Center's bulk-edit format: it can't be uploaded back (for that,
 * LazadaBulkEditFiller fills Lazada's own files).
 */
class LazadaProductListExporter
{
    /** Seller Center's product list tabs, as `/products/get` filters. */
    public const FILTERS = ['all', 'live', 'inactive', 'sold-out', 'pending', 'rejected'];

    private const PAGE_SIZE = 50;

    /** Excel's own limit for one cell. */
    private const CELL_MAX = 32000;

    /** attributes shown in their own columns on the products sheet, not repeated on the attributes sheet */
    private const OWN_COLUMNS = ['name', 'brand', 'description'];

    /** @var array<int, array{parent_id: ?int, name: string}>|null */
    private ?array $categories = null;

    /**
     * @param  callable(int $done, int $total): void|null  $progress  after every page; may throw to stop
     * @return array{items: int, skus: int}
     */
    public function write(LazadaClient $client, string $filter, ?string $search, string $path, ?callable $progress = null): array
    {
        $book = new Spreadsheet;
        $products = $book->getActiveSheet()->setTitle(__('Products'));
        $attributes = $book->createSheet()->setTitle(__('Attributes'));

        $productHeaders = [
            __('Product ID'), __('Product status'), __('Category ID'), __('Category'), __('Product name'), __('Brand'),
            __('SKU ID'), 'SellerSKU', 'ShopSKU', __('SKU status'), __('Variation'), __('Price'), __('Special price'),
            __('Stock'), __('Sellable stock'), __('Weight (kg)'), __('Length (cm)'), __('Width (cm)'), __('Height (cm)'),
            __('In PIM'), __('Main image'), __('Other images'), __('Lazada link'), __('Created'), __('Updated'), __('Description'),
        ];
        $attributeHeaders = [__('Product ID'), 'SellerSKU', __('Product name'), __('Category'), __('Attribute'), __('Value')];
        $this->headerRow($products, $productHeaders);
        $this->headerRow($attributes, $attributeHeaders);

        $row = 2;
        $attributeRow = 2;
        $items = 0;
        $offset = 0;
        do {
            $response = $client->getProducts($filter, $offset, self::PAGE_SIZE, $search);
            $page = $response['data']['products'] ?? [];
            $total = (int) ($response['data']['total_products'] ?? 0);

            $sellerSkus = collect($page)->flatMap(fn ($p) => array_column($p['skus'] ?? [], 'SellerSku'))->filter()->map(fn ($s) => (string) $s)->unique()->values()->all();
            $inPim = $sellerSkus === [] ? [] : array_flip(Product::whereIn('sku', $sellerSkus)->pluck('sku')->all());

            foreach ($page as $product) {
                $items++;
                $attrs = (array) ($product['attributes'] ?? []);
                $category = $this->categoryPath((int) ($product['primary_category'] ?? 0));
                $images = array_values(array_filter((array) ($product['images'] ?? [])));
                $common = [
                    (string) ($product['item_id'] ?? ''),
                    (string) ($product['status'] ?? ''),
                    (string) ($product['primary_category'] ?? ''),
                    $category,
                    $this->text($attrs['name'] ?? ''),
                    $this->text($attrs['brand'] ?? ''),
                ];

                $skus = (array) ($product['skus'] ?? []) ?: [[]];
                foreach ($skus as $sku) {
                    $skuImages = array_values(array_filter((array) ($sku['Images'] ?? [])));
                    $allImages = $skuImages ?: $images;
                    $sellerSku = (string) ($sku['SellerSku'] ?? '');
                    $this->putRow($products, $row++, [
                        ...$common,
                        (string) ($sku['SkuId'] ?? ''),
                        $sellerSku,
                        (string) ($sku['ShopSku'] ?? ''),
                        (string) ($sku['Status'] ?? ''),
                        $this->variation($sku['saleProp'] ?? []),
                        $this->number($sku['price'] ?? null),
                        $this->number($sku['special_price'] ?? null),
                        $this->number($sku['quantity'] ?? null),
                        $this->number($sku['sellableStock'] ?? $sku['Available'] ?? null),
                        $this->number($sku['package_weight'] ?? null),
                        $this->number($sku['package_length'] ?? null),
                        $this->number($sku['package_width'] ?? null),
                        $this->number($sku['package_height'] ?? null),
                        $sellerSku === '' ? '' : (isset($inPim[$sellerSku]) ? __('Yes') : __('No')),
                        $allImages[0] ?? '',
                        implode("\n", array_slice($allImages, 1)),
                        (string) ($sku['Url'] ?? ''),
                        $this->time($product['created_time'] ?? null),
                        $this->time($product['updated_time'] ?? null),
                        $this->text($attrs['description'] ?? '', html: true),
                    ]);
                }

                $firstSku = (string) ($skus[0]['SellerSku'] ?? '');
                foreach ($attrs as $key => $value) {
                    if (in_array($key, self::OWN_COLUMNS, true) || $value === null || $value === '' || $value === []) {
                        continue;
                    }
                    $this->putRow($attributes, $attributeRow++, [
                        (string) ($product['item_id'] ?? ''), $firstSku, $common[4], $category, (string) $key,
                        $this->text(is_scalar($value) ? (string) $value : json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)),
                    ]);
                }
            }

            $offset += self::PAGE_SIZE;
            if ($progress) {
                $progress($items, $total);
            }
            if ($page !== [] && $offset < $total) {
                usleep(300_000);
            }
        } while ($page !== [] && $offset < $total);

        $this->finish($products, count($productHeaders), $row - 1, [
            'D' => 40, 'E' => 50, 'U' => 40, 'V' => 40, 'W' => 40, 'Z' => 60,
        ]);
        $this->finish($attributes, count($attributeHeaders), $attributeRow - 1, ['C' => 50, 'D' => 40, 'E' => 28, 'F' => 50]);
        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();

        return ['items' => $items, 'skus' => $row - 2];
    }

    private function headerRow(Worksheet $sheet, array $headers): void
    {
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }
        $last = Coordinate::stringFromColumnIndex(count($headers));
        $sheet->getStyle("A1:{$last}1")->getFont()->setBold(true);
        $sheet->getStyle("A1:{$last}1")->getFill()->setFillType('solid')->getStartColor()->setRGB('EAF1FB');
        $sheet->freezePane('A2');
    }

    /** Text cells stay text (ids and SKUs are long numbers Excel would round); numbers stay numbers. */
    private function putRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach ($values as $i => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            is_int($value) || is_float($value)
                ? $sheet->setCellValue([$i + 1, $row], $value)
                : $sheet->setCellValueExplicit([$i + 1, $row], (string) $value, DataType::TYPE_STRING);
        }
    }

    /** @param  array<string, int>  $wide  column letter => width */
    private function finish(Worksheet $sheet, int $columns, int $lastRow, array $wide): void
    {
        $last = Coordinate::stringFromColumnIndex($columns);
        $sheet->setAutoFilter("A1:{$last}".max(1, $lastRow));
        for ($i = 1; $i <= $columns; $i++) {
            $letter = Coordinate::stringFromColumnIndex($i);
            $sheet->getColumnDimension($letter)->setWidth($wide[$letter] ?? 16);
        }
    }

    private function number(mixed $value): int|float|string
    {
        if ($value === null || $value === '') {
            return '';
        }
        if (! is_numeric($value)) {
            return (string) $value;
        }

        return $value + 0;
    }

    /** "สี: แดง, ขนาด: L" from a SKU's saleProp */
    private function variation(mixed $saleProp): string
    {
        if (! is_array($saleProp)) {
            return '';
        }

        return collect($saleProp)->map(fn ($value, $key) => is_scalar($value) ? "{$key}: {$value}" : null)->filter()->implode(', ');
    }

    /** Lazada sends milliseconds since the epoch. */
    private function time(mixed $ms): string
    {
        return is_numeric($ms) && (int) $ms > 0
            ? Carbon::createFromTimestampMs((int) $ms)->setTimezone('Asia/Bangkok')->format('Y-m-d H:i')
            : '';
    }

    /** Plain text for a cell: HTML (descriptions) loses its tags but keeps its line breaks. */
    private function text(mixed $value, bool $html = false): string
    {
        $text = (string) $value;
        if ($html) {
            $text = preg_replace('#<\s*(br|/p|/div|/li|/h[1-6]|/tr)\b[^>]*>#i', "\n", $text) ?? $text;
            $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $text = trim(preg_replace("/[ \t]*\n\s*\n+/", "\n", $text) ?? $text);
        }
        $text = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', $text) ?? '';

        return mb_strlen($text) > self::CELL_MAX ? mb_substr($text, 0, self::CELL_MAX).'…' : $text;
    }

    /** "Power Tools > Drills > Cordless Drills" from PIM's copy of Lazada's category tree. */
    private function categoryPath(int $id): string
    {
        if ($id <= 0) {
            return '';
        }
        $this->categories ??= LazadaCategory::query()->get(['id', 'parent_id', 'name'])
            ->mapWithKeys(fn (LazadaCategory $c) => [(int) $c->id => ['parent_id' => $c->parent_id ? (int) $c->parent_id : null, 'name' => (string) $c->name]])
            ->all();

        $names = [];
        $seen = [];
        for ($node = $id; $node !== null && isset($this->categories[$node]) && ! isset($seen[$node]); $node = $this->categories[$node]['parent_id']) {
            $seen[$node] = true;
            array_unshift($names, $this->categories[$node]['name']);
        }

        return implode(' > ', $names);
    }
}
