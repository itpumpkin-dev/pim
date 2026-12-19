<?php

namespace App\Services\TikTok;

use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Models\TikTokBrand;
use App\Services\Marketplace\BulkEdit\XlsxWorkbook;
use RuntimeException;

/**
 * "Export สินค้า" for TikTok Shop: fills Seller Center's own batch-edit files (Products → Batch
 * edit: basic / sales / shipping / media / product property / all information) with PIM's data, so
 * they can be uploaded back.
 *
 * The files are edited in place (XlsxWorkbook): hidden sheets (dropdown lists, the per-category
 * Mandatory/Optional/Forbid table, TemplateConfig) stay as TikTok wrote them. A cell is written only
 * when PIM has a value for it, the value differs, the category allows the column, and it passes
 * the file's own number / length rules. Unlike Lazada's files there is no per-row checksum: TikTok
 * takes every row back, unchanged rows included, as they are.
 *
 * Layout of the "Template" sheet: row 1 the field keys (product_id, price, parcel_weight,
 * product_property/100107 …, hidden), row 2 the version and file type ("V4", "Sales_Information",
 * "metric"), rows 3-5 headers, data from row 6.
 */
class TikTokBulkEditFiller
{
    /** What can be filled; the user picks some. */
    public const GROUPS = ['name', 'description', 'attributes', 'package', 'price', 'stock', 'images'];

    private const SHEET = 'Template';

    private const FIRST_DATA_ROW = 6;

    /** TikTok: "the product belongs to another seller" */
    private const OTHER_SELLER = 12052048;

    /** product name / description are shown read-only in the other file types */
    private const TEXT_EDITABLE_IN = ['Basic_Information', 'All_Information'];

    /** @var array<string, array<string, mixed>|null> seller sku => bulkEditValues() (null = no such PIM product) */
    private array $valuesBySku = [];

    /** @var array<string, array<string, mixed>|null> product id => values for its product-level columns */
    private array $productValues = [];

    /** @var array<string, array<string, string>> TikTok product id => [sku id => seller sku], read from TikTok */
    private array $apiSkus = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly TikTokClient $client,
        private readonly TikTokProductSyncService $sync,
        private readonly SalesPlatformShop $shop,
    ) {
        $this->sync->rememberLookups(); // a read-only run over many products
    }

    /**
     * @param  array<string, string>  $paths  absolute path => the file's original name; rewritten in place
     * @param  list<string>  $groups  self::GROUPS to fill
     * @param  (callable(int): void)|null  $progress  called with the number of data rows done
     * @return array{rows: int, changed_rows: int, changed_cells: int, unmatched_rows: int, warnings: list<string>}
     */
    public function fill(array $paths, array $groups, ?callable $progress = null): array
    {
        $groups = array_flip($groups);
        $files = [];
        foreach ($paths as $path => $name) {
            $files[] = $this->open($path, $name);
        }
        $this->checkShop($files);

        $skusByProduct = $this->skusByProduct($files);
        $stats = ['rows' => 0, 'changed_rows' => 0, 'changed_cells' => 0, 'unmatched_rows' => 0];

        foreach ($files as $file) {
            $keys = $file['keys'];
            $productColumn = $this->column($keys, 'product_id');
            $categoryColumn = $this->column($keys, 'category');
            foreach ($file['rows'] as $rowNumber => $cells) {
                $stats['rows']++;
                $productId = trim($cells[$productColumn] ?? '');
                $sku = $this->rowSku($cells, $keys, $skusByProduct);
                $skuValues = $sku !== null ? $this->valuesFor($sku) : null;
                $productValues = $this->productValuesFor($productId, $skusByProduct, $file['name'], $rowNumber);
                if ($sku !== null && $skuValues === null) {
                    $this->warnings[] = "{$file['name']} row {$rowNumber}: seller SKU {$sku} is not a PIM product — its price, stock and parcel are not filled.";
                }
                if ($skuValues === null && $productValues === null) {
                    $stats['unmatched_rows']++;
                } else {
                    $category = trim($cells[$categoryColumn] ?? '');
                    $changed = 0;
                    foreach ($keys as $column => $key) {
                        $value = $this->fieldValue($file, $key, $groups, $skuValues, $productValues, $category);
                        if ($value === null || $this->same($key, $cells[$column] ?? '', $value)) {
                            continue;
                        }
                        if (($file['styles'][$category][$column] ?? null) === 'Forbid') {
                            continue; // the category doesn't take this column
                        }
                        if (($problem = $this->breaksRule($file['rules'][$column] ?? [], $value)) !== null) {
                            $this->warnings[] = "{$file['name']} row {$rowNumber} {$key}: PIM's value is not accepted by TikTok ({$problem}) — left as it was.";

                            continue;
                        }
                        $file['book']->setCell(self::SHEET, $rowNumber, $column, $value);
                        $changed++;
                    }
                    if ($changed > 0) {
                        $stats['changed_rows']++;
                        $stats['changed_cells'] += $changed;
                    }
                }
                if ($progress && $stats['rows'] % 25 === 0) {
                    $progress($stats['rows']);
                }
            }
            $file['book']->save();
        }

        return $stats + ['warnings' => array_values(array_unique($this->warnings))];
    }

    // ─── reading ─────────────────────────────────────────────────────────────

    /**
     * @return array{name: string, type: string, unit: string, book: XlsxWorkbook, keys: array<int, string>, rows: array<int, array<int, string>>, styles: array<string, array<int, string>>, brands: array<string, list<string>>, rules: array<int, list<array<string, mixed>>>}
     */
    private function open(string $path, string $name): array
    {
        $book = new XlsxWorkbook($path, $name);
        $rows = $book->hasSheet(self::SHEET) ? $book->rows(self::SHEET) : [];
        $type = trim($rows[2][1] ?? '');
        if (! preg_match('/^V\d+$/', trim($rows[2][0] ?? '')) || ! str_ends_with($type, '_Information')) {
            throw new RuntimeException("{$name}: not a TikTok Shop Seller Center batch edit file.");
        }

        $keys = array_filter($rows[1] ?? [], fn ($key) => trim($key) !== '');
        $productColumn = $this->column($keys, 'product_id') ?? throw new RuntimeException("{$name}: no product_id column.");

        // HiddenStyle: per category, each column's Mandatory / Optional / Forbid (column A is the category)
        $styles = [];
        if ($book->hasSheet('HiddenStyle')) {
            foreach ($book->rows('HiddenStyle') as $cells) {
                $category = trim($cells[0] ?? '');
                if ($category !== '') {
                    $styles[$category] = array_map('trim', $cells);
                }
            }
        }
        // Brand: the brands each category may take, as the dropdown shows them ("pumpkin (7032166665970288386)")
        $brands = [];
        if ($book->hasSheet('Brand')) {
            foreach ($book->rows('Brand') as $cells) {
                if (trim($cells[0] ?? '') !== '' && trim($cells[1] ?? '') !== '') {
                    $brands[trim($cells[0])][] = trim($cells[1]);
                }
            }
        }

        return [
            'name' => $name,
            'type' => $type,
            'unit' => strtolower(trim($rows[2][2] ?? 'metric')) ?: 'metric',
            'book' => $book,
            'keys' => $keys,
            'rows' => array_filter(
                $rows,
                fn ($cells, $rowNumber) => $rowNumber >= self::FIRST_DATA_ROW && trim($cells[$productColumn] ?? '') !== '',
                ARRAY_FILTER_USE_BOTH,
            ),
            'styles' => $styles,
            'brands' => $brands,
            'rules' => $book->validations(self::SHEET),
        ];
    }

    /** The files carry no shop id: one of their products must be this shop's (TikTok refuses another seller's). */
    private function checkShop(array $files): void
    {
        foreach ($files as $file) {
            $first = $file['rows'] === [] ? [] : reset($file['rows']);
            $productId = trim((string) ($first[$this->column($file['keys'], 'product_id')] ?? ''));
            if ($productId === '') {
                continue;
            }
            try {
                $this->apiSkusFor($productId, rethrow: true);
            } catch (RuntimeException $e) {
                if ($e->getCode() === self::OTHER_SELLER) {
                    throw new RuntimeException("{$file['name']}: these products belong to another TikTok shop, not to '{$this->shop->name}'.");
                }
                throw $e;
            }

            return;
        }
    }

    /**
     * TikTok product id => [sku id => seller sku], from every uploaded file that has both columns
     * (sales / all information) — the other files only carry the product id (and sku id).
     *
     * @return array<string, array<string, string>>
     */
    private function skusByProduct(array $files): array
    {
        $map = [];
        foreach ($files as $file) {
            $productColumn = $this->column($file['keys'], 'product_id');
            $skuIdColumn = $this->column($file['keys'], 'sku_id');
            $sellerSkuColumn = $this->column($file['keys'], 'seller_sku');
            if ($skuIdColumn === null || $sellerSkuColumn === null) {
                continue;
            }
            foreach ($file['rows'] as $cells) {
                $skuId = trim($cells[$skuIdColumn] ?? '');
                $sellerSku = trim($cells[$sellerSkuColumn] ?? '');
                if ($skuId !== '' && $sellerSku !== '') {
                    $map[trim($cells[$productColumn] ?? '')][$skuId] = $sellerSku;
                }
            }
        }

        return $map;
    }

    /** The row's seller SKU, for files with one row per SKU; null for product rows. */
    private function rowSku(array $cells, array $keys, array $skusByProduct): ?string
    {
        $sellerSkuColumn = $this->column($keys, 'seller_sku');
        if ($sellerSkuColumn !== null && ($sku = trim($cells[$sellerSkuColumn] ?? '')) !== '') {
            return $sku;
        }
        $skuIdColumn = $this->column($keys, 'sku_id');
        if ($skuIdColumn === null || ($skuId = trim($cells[$skuIdColumn] ?? '')) === '') {
            return null;
        }
        $productId = trim($cells[$this->column($keys, 'product_id')] ?? '');

        return $skusByProduct[$productId][$skuId] ?? $this->apiSkusFor($productId)[$skuId] ?? null;
    }

    /** @return array<string, string> sku id => seller sku, read from TikTok when no uploaded file lists them */
    private function apiSkusFor(string $productId, bool $rethrow = false): array
    {
        if (! array_key_exists($productId, $this->apiSkus)) {
            try {
                $skus = $this->client->getProduct($productId)['data']['skus'] ?? [];
                $this->apiSkus[$productId] = collect($skus)->filter(fn ($s) => ($s['id'] ?? '') !== '' && ($s['seller_sku'] ?? '') !== '')
                    ->mapWithKeys(fn ($s) => [(string) $s['id'] => (string) $s['seller_sku']])->all();
            } catch (RuntimeException $e) {
                if ($rethrow) {
                    throw $e;
                }
                $this->apiSkus[$productId] = [];
                $this->warnings[] = "TikTok product {$productId}: its SKUs could not be read ({$e->getMessage()}).";
            }
        }

        return $this->apiSkus[$productId];
    }

    private function valuesFor(string $sku): ?array
    {
        if (! array_key_exists($sku, $this->valuesBySku)) {
            $product = Product::where('sku', $sku)->first();
            $this->valuesBySku[$sku] = $product ? $this->sync->bulkEditValues($product, $this->shop) : null;
        }

        return $this->valuesBySku[$sku];
    }

    /**
     * Values for the product-level columns (name, description, brand, images, properties): the PIM
     * product of its one SKU, or — a product with variations — the PIM parent all its SKUs belong to.
     */
    private function productValuesFor(string $productId, array $skusByProduct, string $file, int $rowNumber): ?array
    {
        if ($productId === '') {
            return null;
        }
        if (! array_key_exists($productId, $this->productValues)) {
            $skus = array_values(array_unique($skusByProduct[$productId] ?? $this->apiSkusFor($productId)));
            $values = null;
            if (count($skus) === 1) {
                $values = $this->valuesFor($skus[0]);
            } elseif (count($skus) > 1) {
                $parents = Product::whereIn('sku', $skus)->pluck('parent_id', 'sku');
                $parentIds = $parents->filter()->unique();
                $parent = $parents->count() === count($skus) && $parentIds->count() === 1 ? Product::find($parentIds->first()) : null;
                if ($parent) {
                    $values = $this->sync->bulkEditValues($parent, $this->shop);
                } else {
                    $this->warnings[] = "{$file} row {$rowNumber}: TikTok product {$productId} has ".count($skus).' SKUs that are not variants of one PIM product — its name, description, brand, images and properties are not filled.';
                }
            }
            $this->productValues[$productId] = $values;
        }

        return $this->productValues[$productId];
    }

    // ─── what goes in a cell ────────────────────────────────────────────────

    /**
     * PIM's value for one column of a row, as Seller Center writes it — null leaves the cell as is.
     *
     * @param  array<string, true>  $groups
     */
    private function fieldValue(array $file, string $key, array $groups, ?array $sku, ?array $product, string $category): ?string
    {
        $in = fn (string $group) => isset($groups[$group]);
        $textEditable = in_array($file['type'], self::TEXT_EDITABLE_IN, true);

        $value = match (true) {
            $key === 'product_name' && $textEditable && $in('name') => $product['name'] ?? null,
            $key === 'product_description' && $textEditable && $in('description') => $product['description'] ?? null,
            $key === 'brand' && $in('attributes') => $this->brand($file, $product['brand_id'] ?? null, $category),
            str_starts_with($key, 'product_property/') && $in('attributes') => $this->property($product, substr($key, 17)),
            $key === 'price' && $in('price') => $this->number($sku['price'] ?? null, 2),
            $key === 'quantity' && $in('stock') => $this->integer($sku['qty'] ?? null),
            $key === 'parcel_weight' && $in('package') => $this->weight($file, $sku['weight'] ?? null),
            $key === 'parcel_length' && $in('package') => $this->number($sku['length'] ?? null, 2),
            $key === 'parcel_width' && $in('package') => $this->number($sku['width'] ?? null, 2),
            $key === 'parcel_height' && $in('package') => $this->number($sku['height'] ?? null, 2),
            $key === 'main_image' && $in('images') => $product['images'][0] ?? null,
            (bool) preg_match('/^image_(\d)$/', $key, $m) && $in('images') => $product['images'][(int) $m[1] - 1] ?? null,
            default => null,
        };

        return $value === null || trim($value) === '' ? null : $value;
    }

    /** The brand as the category's dropdown shows it ("pumpkin (7032166665970288386)"). */
    private function brand(array $file, ?string $brandId, string $category): ?string
    {
        if ($brandId === null || $brandId === '') {
            return null;
        }
        $suffix = "({$brandId})";
        foreach ($file['brands'][$category] ?? [] as $option) {
            if (str_ends_with($option, $suffix)) {
                return $option;
            }
        }
        if ($file['brands'] !== []) {
            $name = TikTokBrand::find($brandId)?->name ?? $brandId;
            $this->warnings[] = "{$file['name']}: brand {$name} is not one TikTok offers for category {$category} — left as it was.";
        }

        return null;
    }

    private function property(?array $product, string $attributeId): ?string
    {
        $names = $product['attributes'][$attributeId] ?? [];

        return $names === [] ? null : implode(',', $names);
    }

    /** PIM keeps kilograms; a "metric" file takes grams. */
    private function weight(array $file, ?string $kilograms): ?string
    {
        if ($file['unit'] !== 'metric') {
            $this->warnings[] = "{$file['name']}: weights are in {$file['unit']} units — parcel weight is not filled.";

            return null;
        }
        if ($kilograms === null || ! is_numeric(trim($kilograms))) {
            return null;
        }

        return $this->number((string) ((float) trim($kilograms) * 1000), 2);
    }

    /** "1920", "12.5" — no trailing zeros, at most $places decimals */
    private function number(?string $value, int $places): ?string
    {
        if ($value === null || ! is_numeric(trim($value))) {
            return null;
        }
        $text = rtrim(rtrim(number_format((float) trim($value), $places, '.', ''), '0'), '.');

        return $text === '' || $text === '-0' ? '0' : $text;
    }

    private function integer(?string $value): ?string
    {
        return $value !== null && is_numeric(trim($value)) ? (string) (int) floor((float) trim($value)) : null;
    }

    /** Numbers compare by value ("1920" = "1920.00"), text by its trimmed content. */
    private function same(string $key, string $current, string $value): bool
    {
        $current = trim($current);
        if (in_array($key, ['price', 'quantity', 'parcel_weight', 'parcel_length', 'parcel_width', 'parcel_height'], true)
            && is_numeric($current) && is_numeric($value)) {
            return abs((float) $current - (float) $value) < 0.0005;
        }

        return $current === trim($value);
    }

    /** Why the file's own validation would refuse the value, or null. */
    private function breaksRule(array $rules, string $value): ?string
    {
        foreach ($rules as $rule) {
            if ($rule['operator'] !== 'between') {
                continue;
            }
            $measure = match ($rule['type']) {
                'textLength' => (float) mb_strlen($value),
                'whole' => is_numeric($value) && (float) $value == floor((float) $value) ? (float) $value : null,
                'decimal' => is_numeric($value) ? (float) $value : null,
                default => 0.0,
            };
            if ($measure === null
                || ($rule['min'] !== null && $measure < $rule['min'])
                || ($rule['max'] !== null && $measure > $rule['max'])) {
                return $rule['error'] !== '' ? $rule['error'] : "{$rule['type']} {$rule['min']}–{$rule['max']}";
            }
        }

        return null;
    }

    /** @param  array<int, string>  $keys */
    private function column(array $keys, string $key): ?int
    {
        $column = array_search($key, $keys, true);

        return $column === false ? null : $column;
    }
}
