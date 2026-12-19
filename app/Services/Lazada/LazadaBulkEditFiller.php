<?php

namespace App\Services\Lazada;

use App\Models\LazadaProduct;
use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Services\Marketplace\BulkEdit\XlsxWorkbook;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * "Export สินค้า" for Lazada: fills Seller Center's own bulk-edit files (basic / attribute /
 * pricestock / skuimg / freight, exported from Products → Bulk Manage) with PIM's data, so they can
 * be uploaded back to Seller Center.
 *
 * The files are edited in place at the XML level — every hidden sheet, dropdown and checksum stays
 * as Lazada wrote it (the workbook checksum in `global_hide` is made by Lazada and can't be
 * reproduced, so building the files from scratch could be refused). A cell is written only when
 * PIM has a value for it and that value differs: a row left alone still matches its md5 column
 * (md5 of the row's cells joined together) and Lazada skips it; a changed row doesn't and is updated.
 *
 * Layout of every data sheet: rows 1-4 Lazada's headers, data from row 5; its hidden twin
 * ("template_hide" for "template", "<sheet>_hide" in the attribute file) holds each column's field
 * key in row 3 (title.th_TH, sku.price, catProperty.p-30600 …).
 */
class LazadaBulkEditFiller
{
    /** What can be filled; the user picks some. */
    public const GROUPS = ['name', 'description', 'attributes', 'package', 'price', 'stock', 'images'];

    private const FIRST_DATA_ROW = 5;

    private const BRAND_PROPERTY = 'catProperty.p-20000';

    /** @var array<int, array<int, array{name: string, input_type: string, options: list<array{id: mixed, name: string, en_name: string}>}>> catId => attribute id => attribute (th_TH) */
    private array $categoryAttributes = [];

    /** @var array<string, array<string, mixed>|null> seller sku => bulkEditValues() (null = no such PIM product) */
    private array $valuesBySku = [];

    /** @var list<string> */
    private array $warnings = [];

    public function __construct(
        private readonly LazadaClient $client,
        private readonly LazadaProductSyncService $sync,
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
        $workbooks = [];
        foreach ($paths as $path => $name) {
            $workbooks[$path] = $this->open($path, $name);
        }

        $skusByItem = $this->skusByItem($workbooks);
        $stats = ['rows' => 0, 'changed_rows' => 0, 'changed_cells' => 0, 'unmatched_rows' => 0];

        foreach ($workbooks as $workbook) {
            foreach ($workbook['sheets'] as $sheetName => $sheet) {
                foreach ($sheet['rows'] as $rowNumber => $cells) {
                    $stats['rows']++;
                    $product = $this->rowValues($cells, $sheet['keys'], $skusByItem, $workbook['name'], $rowNumber);
                    if ($product === null) {
                        $stats['unmatched_rows']++;
                    } else {
                        $changed = 0;
                        // SKU-level files (pricestock / skuimg / freight) repeat the product's title on every
                        // SKU row only to show it — product fields are edited through basic / attribute, and
                        // a product with variations would get each child's own name on its rows
                        $skuSheet = $this->keyColumn($sheet['keys'], 'sku.SellerSku') !== null;
                        foreach ($sheet['keys'] as $column => $key) {
                            if ($skuSheet && ! str_starts_with($key, 'sku.')) {
                                continue;
                            }
                            $value = $this->fieldValue($key, $product, $groups, (int) ($cells[$this->keyColumn($sheet['keys'], 'catId')] ?? 0));
                            if ($value === null || $this->same($key, $cells[$column] ?? '', $value)) {
                                continue;
                            }
                            $workbook['book']->setCell($sheetName, $rowNumber, $column, $value);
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
            }
            $workbook['book']->save();
        }

        return $stats + ['warnings' => array_values(array_unique($this->warnings))];
    }

    // ─── reading ─────────────────────────────────────────────────────────────

    /**
     * @return array{name: string, type: string, book: XlsxWorkbook, sheets: array<string, array{keys: array<int, string>, rows: array<int, array<int, string>>}>}
     */
    private function open(string $path, string $name): array
    {
        $book = new XlsxWorkbook($path, $name);
        $global = $book->hasSheet('global_hide') ? $book->rows('global_hide') : [];
        $type = $global[2][2] ?? null; // requestActionType: basic / attribute / pricestock / skuimg / freight
        if (($global[2][1] ?? null) !== 'EXPORT' || ! $type) {
            throw new RuntimeException("{$name}: not a Lazada Seller Center bulk-edit export file.");
        }
        $this->checkSeller($name);

        $sheets = [];
        foreach ($book->sheetNames() as $sheetName) {
            $hidden = $sheetName === 'template' ? 'template_hide' : $sheetName.'_hide';
            if (str_ends_with($sheetName, '_hide') || ! $book->hasSheet($hidden)) {
                continue;
            }
            $keys = array_filter($book->rows($hidden)[3] ?? [], fn ($key) => $key !== '');
            if (! in_array('md5key', $keys, true)) {
                continue;
            }
            $sheets[$sheetName] = [
                'keys' => $keys,
                'rows' => array_filter(
                    $book->rows($sheetName),
                    fn ($cells, $rowNumber) => $rowNumber >= self::FIRST_DATA_ROW && trim($cells[0] ?? '') !== '',
                    ARRAY_FILTER_USE_BOTH,
                ),
            ];
        }

        return ['name' => $name, 'type' => $type, 'book' => $book, 'sheets' => $sheets];
    }

    /** The seller id Seller Center puts in the file name ("pricestock101204176088export…") must be this shop's. */
    private function checkSeller(string $name): void
    {
        if (preg_match('/^[a-z]+(\d+)export\d+/i', $name, $m) && preg_match('/^seller_(\d+)$/', (string) $this->shop->code, $own) && $m[1] !== $own[1]) {
            throw new RuntimeException("{$name}: this file belongs to Lazada seller {$m[1]}, not to shop '{$this->shop->name}'.");
        }
    }

    // ─── matching rows to PIM products ──────────────────────────────────────

    /**
     * Product ID => its seller SKUs, from every uploaded file that has both (pricestock / skuimg /
     * freight) — basic and attribute rows only carry the Product ID.
     *
     * @return array<string, list<string>>
     */
    private function skusByItem(array $workbooks): array
    {
        $map = [];
        foreach ($workbooks as $workbook) {
            foreach ($workbook['sheets'] as $sheet) {
                $idColumn = $this->keyColumn($sheet['keys'], 'id');
                $skuColumn = $this->keyColumn($sheet['keys'], 'sku.SellerSku');
                if ($idColumn === null || $skuColumn === null) {
                    continue;
                }
                foreach ($sheet['rows'] as $cells) {
                    $sku = trim($cells[$skuColumn] ?? '');
                    if ($sku !== '') {
                        $map[trim($cells[$idColumn] ?? '')][$sku] = true;
                    }
                }
            }
        }

        return array_map(fn ($skus) => array_keys($skus), $map);
    }

    /** The PIM values for a row, or null when the row matches no single PIM product. */
    private function rowValues(array $cells, array $keys, array $skusByItem, string $file, int $rowNumber): ?array
    {
        $skuColumn = $this->keyColumn($keys, 'sku.SellerSku');
        if ($skuColumn !== null) {
            $sku = trim($cells[$skuColumn] ?? '');
            $values = $sku === '' ? null : $this->valuesFor($sku);
            if ($values === null) {
                $this->warnings[] = $sku === ''
                    ? "{$file} row {$rowNumber}: no SellerSKU — not filled."
                    : "{$file} row {$rowNumber}: SellerSKU {$sku} is not a PIM product — not filled.";
            }

            return $values;
        }

        // product-level sheet (basic / attribute): Product ID → its SKU(s)
        $itemId = trim($cells[$this->keyColumn($keys, 'id') ?? 0] ?? '');
        $skus = $skusByItem[$itemId] ?? $this->skusFromPim($itemId);
        if (count($skus) !== 1) {
            $this->warnings[] = $skus === []
                ? "{$file} row {$rowNumber}: Product ID {$itemId} — its SellerSKU is unknown (upload the pricestock file with it) — not filled."
                : "{$file} row {$rowNumber}: Product ID {$itemId} has ".count($skus).' SKUs — product-level fields are not filled for products with variations.';

            return null;
        }
        $values = $this->valuesFor($skus[0]);
        if ($values === null) {
            $this->warnings[] = "{$file} row {$rowNumber}: SellerSKU {$skus[0]} is not a PIM product — not filled.";
        }

        return $values;
    }

    /** @return list<string> seller SKUs PIM knows for a Lazada item of this shop */
    private function skusFromPim(string $itemId): array
    {
        if ($itemId === '') {
            return [];
        }
        $skus = LazadaProduct::where('sales_platform_shop_id', $this->shop->id)->where('item_id', $itemId)
            ->whereNotNull('seller_sku')->pluck('seller_sku')->unique()->values()->all();
        if ($skus !== []) {
            return $skus;
        }

        return Product::whereIn('id', DB::table('product_platform_shops')->where('sales_platform_shop_id', $this->shop->id)
            ->where('platform_item_id', $itemId)->select('product_id'))->pluck('sku')->all();
    }

    private function valuesFor(string $sku): ?array
    {
        if (! array_key_exists($sku, $this->valuesBySku)) {
            $product = Product::where('sku', $sku)->first();
            $this->valuesBySku[$sku] = $product ? $this->sync->bulkEditValues($product, $this->shop) : null;
        }

        return $this->valuesBySku[$sku];
    }

    // ─── what goes in a cell ────────────────────────────────────────────────

    /**
     * PIM's value for one column of a row, as Seller Center writes it — null leaves the cell as is
     * (a field this export doesn't fill, a group not picked, or no PIM value).
     *
     * @param  array<string, true>  $groups
     */
    private function fieldValue(string $key, array $values, array $groups, int $catId): ?string
    {
        $in = fn (string $group) => isset($groups[$group]);

        $value = match (true) {
            $key === 'title.th_TH' && $in('name') => $values['name'],
            $key === 'title.en_TH' && $in('name') => $values['name_en'],
            $key === 'description' && $in('description') => $this->attributeText($values, 'description'),
            $key === 'shortDescription' && $in('description') => $this->attributeText($values, 'short_description'),
            $key === 'warrantyType' && $in('attributes') => $this->attributeDisplay($values, 'warranty_type', $catId),
            $key === 'warrantyPeriod' && $in('attributes') => $this->attributeDisplay($values, 'warranty', $catId),
            $key === 'warrantyPolicy' && $in('attributes') => $this->attributeDisplay($values, 'product_warranty', $catId),
            $key === self::BRAND_PROPERTY && $in('attributes') => $values['brand'],
            str_starts_with($key, 'catProperty.p-') && $in('attributes') => $this->propertyDisplay($values, (int) substr($key, 14), $catId),
            $key === 'sku.price' && $in('price') => $this->decimal($values['price'], 2),
            $key === 'sku.quantity' && $in('stock') => $this->integer($values['qty']),
            $key === 'sku.package_weight' && $in('package') => $this->decimal($values['weight'], null),
            $key === 'sku.package_length' && $in('package') => $this->decimal($values['length'], 2),
            $key === 'sku.package_width' && $in('package') => $this->decimal($values['width'], 2),
            $key === 'sku.package_height' && $in('package') => $this->decimal($values['height'], 2),
            (bool) preg_match('/^(mainImage|sku\.images)\.(\d)$/', $key, $m) && $in('images') => $this->image($values['images'][(int) $m[2]] ?? null),
            default => null,
        };

        return $value === null || trim($value) === '' ? null : $value;
    }

    private function attributeText(array $values, string $lazadaName): ?string
    {
        $wire = $values['attributes'][$lazadaName]['wire_value'] ?? null;

        return is_array($wire) ? implode(',', $wire) : ($wire === null ? null : (string) $wire);
    }

    /** A category property (attribute file) by its Lazada attribute id. */
    private function propertyDisplay(array $values, int $attributeId, int $catId): ?string
    {
        $attribute = $this->categoryAttribute($catId, $attributeId);

        return $attribute ? $this->display($values['attributes'][$attribute['name']] ?? null, $attribute) : null;
    }

    private function attributeDisplay(array $values, string $lazadaName, int $catId): ?string
    {
        $mapped = $values['attributes'][$lazadaName] ?? null;
        if ($mapped === null) {
            return null;
        }
        foreach ($this->categoryAttributes($catId) as $attribute) {
            if ($attribute['name'] === $lazadaName) {
                return $this->display($mapped, $attribute);
            }
        }

        return $this->attributeText($values, $lazadaName);
    }

    /**
     * A mapped attribute value as the Thai text Seller Center's dropdown holds: options are matched
     * by id (single-select mappings store Lazada's option id) or by name / English name.
     */
    private function display(?array $mapped, array $attribute): ?string
    {
        if ($mapped === null) {
            return null;
        }
        if ($attribute['options'] === []) {
            $wire = $mapped['wire_value'];

            return is_array($wire) ? implode(',', $wire) : ($wire === null ? null : (string) $wire);
        }

        $find = function ($needle) use ($attribute): ?string {
            $needle = mb_strtolower(trim((string) $needle));
            foreach ($attribute['options'] as $option) {
                if ((string) $option['id'] === $needle || mb_strtolower($option['name']) === $needle || mb_strtolower($option['en_name']) === $needle) {
                    return $option['name'];
                }
            }

            return null;
        };

        $wanted = is_array($mapped['value']) ? $mapped['value'] : [$mapped['value'], $mapped['label']];
        if (is_array($mapped['value'])) {
            $names = array_values(array_filter(array_map($find, $wanted)));

            return $names === [] ? null : implode(',', array_unique($names));
        }
        foreach ($wanted as $candidate) {
            if ($candidate !== null && $candidate !== '' && ($name = $find($candidate)) !== null) {
                return $name;
            }
        }

        return null; // not one of the category's options — Lazada would refuse it
    }

    /** @return array<int, array{name: string, input_type: string, options: list<array{id: mixed, name: string, en_name: string}>}> */
    private function categoryAttributes(int $catId): array
    {
        if ($catId <= 0) {
            return [];
        }
        if (! isset($this->categoryAttributes[$catId])) {
            $byId = [];
            try {
                $response = $this->client->getCategoryAttributes($catId, 'th_TH');
                foreach ($response['data'] ?? [] as $attribute) {
                    $byId[(int) $attribute['id']] = [
                        'name' => (string) $attribute['name'],
                        'input_type' => (string) ($attribute['input_type'] ?? ''),
                        'options' => array_map(fn ($o) => [
                            'id' => $o['id'] ?? null,
                            'name' => (string) ($o['name'] ?? ''),
                            'en_name' => (string) ($o['en_name'] ?? ''),
                        ], $attribute['options'] ?? []),
                    ];
                }
            } catch (\Throwable $e) {
                $this->warnings[] = "Lazada category {$catId}: could not read its attributes ({$e->getMessage()}) — its attributes are not filled.";
            }
            $this->categoryAttributes[$catId] = $byId;
        }

        return $this->categoryAttributes[$catId];
    }

    private function categoryAttribute(int $catId, int $attributeId): ?array
    {
        return $this->categoryAttributes($catId)[$attributeId] ?? null;
    }

    private function decimal(?string $value, ?int $places): ?string
    {
        if ($value === null || ! is_numeric(trim($value))) {
            return null;
        }
        $number = (float) trim($value);
        if ($places !== null) {
            return number_format($number, $places, '.', '');
        }
        $text = rtrim(rtrim(number_format($number, 3, '.', ''), '0'), '.');

        return $text === '' ? '0' : $text;
    }

    private function integer(?string $value): ?string
    {
        return $value !== null && is_numeric(trim($value)) ? (string) (int) floor((float) trim($value)) : null;
    }

    /** PIM's image, uploaded to Lazada once (Seller Center takes Lazada-hosted image links). */
    private function image(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return null;
        }
        try {
            return Cache::rememberForever('lazada:uploaded-image:'.md5($url), fn () => $this->client->uploadImage($url));
        } catch (\Throwable $e) {
            $this->warnings[] = "Image {$url} could not be uploaded to Lazada ({$e->getMessage()}) — left as it was.";

            return null;
        }
    }

    /** Numbers compare by value ("1" = "1.00"), text by its trimmed content. */
    private function same(string $key, string $current, string $value): bool
    {
        $current = trim($current);
        if (is_numeric($current) && is_numeric($value) && str_starts_with($key, 'sku.') && ! str_contains($key, 'Sku')) {
            return abs((float) $current - (float) $value) < 0.0005;
        }

        return $current === trim($value);
    }

    // ─── helpers ────────────────────────────────────────────────────────────

    /** @param  array<int, string>  $keys */
    private function keyColumn(array $keys, string $key): ?int
    {
        $column = array_search($key, $keys, true);

        return $column === false ? null : $column;
    }
}
