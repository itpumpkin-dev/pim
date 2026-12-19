<?php

namespace App\Services\ImportExport;

use App\Models\ExportConfig;
use App\Models\Product;
use App\Models\User;
use App\Services\ImportExport\Exporters\ProductRowExporter;
use Illuminate\Database\Eloquent\Builder;

class SampleTemplateBuilder
{
    /**
     * A header row (localized column labels) plus one example row, in the
     * generic {columns, rows} shape SpreadsheetWriter expects so the caller
     * can render it as either CSV or XLSX — this is just a schema reference,
     * independent of the config's chosen file_format. $user, when given,
     * drops columns for 'products' attributes that user's role can't edit
     * (see AttributeAccessPolicy) — no point handing out a template column
     * they'd never be allowed to fill in anyway.
     *
     * Header cells are the localized label, not the raw code — readable to
     * fill in by hand. RowHeaderNormalizer maps it straight back to the code
     * on import, so this is purely cosmetic for the importer side.
     *
     * $familyCode (products only) narrows the columns to that Attribute
     * Family's own attributes — it no longer sets anything on the product
     * itself (see ProductRowImporter::importRow()'s docblock on
     * Product::updateOrCreate() — family_id isn't settable from import
     * anymore, same as the Create/Edit product pages), so there's no
     * family_code cell to pre-fill in the example row either.
     *
     * $products (products only), when given, fills the file with those
     * products' current values (one row each, same columns and value format
     * as the template, so it can be edited and imported straight back)
     * instead of the single example row. Falls back to the example row when
     * the query matches nothing.
     *
     * $withExisting (every type but products) fills the file with every
     * existing record via that type's exporter — its columns are the
     * importer's own, so the file can be edited and imported straight back.
     * Falls back to the example row(s) when there's nothing yet.
     *
     * @param  Builder<Product>|null  $products
     * @return array{columns: array<int, string>, rows: iterable<int, array<string, string>>}
     */
    public static function build(string $type, ?User $user = null, ?string $familyCode = null, ?Builder $products = null, bool $withExisting = false): array
    {
        $importer = ImportExportRegistry::importer($type, $user, null, $familyCode);
        $columns = $importer->columns();
        $labels = $importer->columnLabels();

        $headerLabels = array_map(fn ($col) => $labels[$col] ?? $col, $columns);
        $toRow = function (array $values) use ($columns, $headerLabels): array {
            $row = [];
            foreach ($columns as $i => $col) {
                $row[$headerLabels[$i]] = (string) ($values[$col] ?? '');
            }

            return $row;
        };

        if ($type === 'products' && $products !== null && (clone $products)->exists()) {
            $exporter = new ProductRowExporter($user);
            $multiselect = ProductImportTemplate::multiselectCodes();
            $rows = (function () use ($exporter, $products, $toRow, $multiselect) {
                foreach ($exporter->rowsFor($products) as $values) {
                    yield $toRow(ProductImportTemplate::forFile($values, $multiselect)); // multiselect as "a;b"
                }
            })();

            return ['columns' => $headerLabels, 'rows' => $rows];
        }

        if ($type === 'categories') {
            // the ERP layout (MainCatId … SubCatName) — the same file the ERP
            // exports; ProcessImportJob converts it (ErpCategoryConverter).
            // The one-row-per-node layout below still imports too.
            return ['columns' => ErpCategoryConverter::HEADERS, 'rows' => ErpCategoryConverter::sampleRows($withExisting)];
        }

        if ($withExisting && $type !== 'products') {
            $existing = ImportExportRegistry::exporter($type)->rows(new ExportConfig);
            $existing->rewind();
            if ($existing->valid()) {
                $rows = (function () use ($existing, $toRow) {
                    for (; $existing->valid(); $existing->next()) {
                        yield $toRow($existing->current());
                    }
                })();

                return ['columns' => $headerLabels, 'rows' => $rows];
            }
        }

        if ($type !== 'products') {
            // a few real records as the example (like the categories sample),
            // so the file shows what this system's data actually looks like
            $examples = [];
            foreach (ImportExportRegistry::exporter($type)->rows(new ExportConfig) as $values) {
                $examples[] = $toRow($values);
                if (count($examples) >= self::EXAMPLE_ROWS) {
                    break;
                }
            }
            if ($examples !== []) {
                return ['columns' => $headerLabels, 'rows' => $examples];
            }
        }

        return ['columns' => $headerLabels, 'rows' => [$toRow(self::exampleRow($type))]];
    }

    /** Real records shown in a blank sample / the import wizard's preview. */
    private const EXAMPLE_ROWS = 3;

    private static function exampleRow(string $type): array
    {
        return match ($type) {
            'products' => ['sku' => 'SKU-0001', 'type' => 'simple', 'enabled' => '1', 'status' => 'new'],
            'attributes' => [
                'code' => 'color', 'name' => 'Color', 'type' => 'text', 'is_required' => '0',
                'is_unique' => '0', 'is_locale_based' => '0', 'is_channel_based' => '0', 'is_filterable' => '1',
            ],
            'attribute_families' => ['code' => 'default', 'name' => 'Default'],
            // ERP per-level masters (ErpCategoryLevelImporter)
            'main_categories' => ['maincatid' => 'A', 'maincatname' => 'เครื่องมือช่าง', 'maincatstatus' => 'Active', 'seqno' => '1'],
            'subcategories' => ['catid' => 'A001', 'catname' => 'สว่าน', 'catstatus' => 'Active', 'seqno' => '1', 'maincatid' => 'A', 'maincatname' => 'เครื่องมือช่าง'],
            'product_groups' => [
                'subcatid' => 'A001001', 'subcatname' => 'สว่านไร้สาย', 'subcatstatus' => 'Active', 'seqno' => '1',
                'catid' => 'A001', 'catname' => 'สว่าน', 'maincatid' => 'A', 'maincatname' => 'เครื่องมือช่าง',
            ],
            'attribute_options' => [
                'attribute_code' => 'color', 'code' => 'red', 'admin_label' => 'Red', 'swatch_value' => '#ff0000', 'sort_order' => '0',
            ],
            'brands' => ['code' => 'nike', 'name' => 'Nike', 'slug' => 'nike', 'is_active' => '1'],
            'base_units' => ['code' => 'pcs', 'name' => 'Pieces', 'is_active' => '1'],
            'points' => ['point_type' => 'A', 'point_ratio' => '1.00', 'is_active' => '1'],
            'commission_groups' => ['code' => 'cg01', 'p_group_name' => 'Group 1', 'divisor_start' => '1.00', 'is_active' => '1'],
            'business_types' => ['code' => 'retail', 'name' => 'Retail', 'is_active' => '1'],
            // คอลัมน์ของ ERP Vendor Master (VendorRowImporter::COLUMNS) — ตัวอย่างจากเวนเดอร์จริงในไฟล์ ERP
            'vendors' => [
                'VendId' => '00435', 'VendName' => 'บริษัท ทีโออุตสาหกรรมเครื่องชั่ง จํากัด', 'VendStatus' => 'Active',
                'VendType' => 'LocalVend', 'VendEName' => 'TO Scale Industry Co., Ltd.', 'VendLat' => '0', 'VendLong' => '0',
                'InvAddrId' => '00435-001', 'InvName' => 'บริษัท ทีโออุตสาหกรรมเครื่องชั่ง จํากัด', 'InvAddr1' => '17 ซอยเอกชัย 55',
                'InvSubDistrict' => 'แขวงบางบอน', 'InvDistrict' => 'เขตบางบอน', 'InvProvince' => 'กรุงเทพมหานคร',
                'InvZipcode' => '10150', 'InvCountry' => 'Thailand', 'TaxCode' => '0105534106807',
                'PaymentId' => 'TNV', 'PaymentName' => 'TNV', 'CreditTerm' => '30', 'CreditLimit' => '0.00',
                'PaymentRemark' => '100% Against copy BL', 'CurrId' => 'THB', 'ContactId' => '00435-001',
                'ContactPerson' => 'คุณสมชาย', 'ContactPosition' => 'ฝ่ายขาย', 'ContactPhone' => '02-415-2982',
                'ContactEmail' => 'sales@example.com', 'BusinessTypeId' => 'LocalVend', 'BusinessTypeName' => 'ในประเทศ',
                'RevisionNo' => '0', 'VendShortName' => 'ทีโออุตสาหกรรมเครื่องชั่ง',
            ],
            'currencies' => ['code' => 'thb', 'name' => 'Thai Baht', 'exchange_rate' => '1.0000'],
            'product_grades' => ['code' => 'a', 'name' => 'Grade A', 'is_active' => '1'],
            'product_types' => ['code' => 'chemical', 'name' => 'Chemical', 'is_active' => '1'],
            default => [],
        };
    }
}
