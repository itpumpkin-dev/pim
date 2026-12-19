<?php

namespace App\Services\ImportExport;

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Product;
use App\Models\User;
use App\Services\ImportExport\Exporters\ProductRowExporter;
use App\Services\ImportExport\Importers\ProductRowImporter;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The blank products import file (xlsx), laid out like Shopee's mass-upload template:
 *  - the sheet to fill in: one header row (the column labels, required ones coloured, each with
 *    a note on how to fill it), data from row 2 — what the import reads, as before
 *  - "คำแนะนำ": how a product file is filled in, and every column: required or not, what it takes
 *  - "ตัวอย่างการลงสินค้า": a few of PIM's own products filled in the same columns
 * The import reads the sheet to fill in by its name (DATA_SHEETS), whichever sheet the file was
 * saved on.
 */
class ProductImportTemplate
{
    /** The sheet the import reads, in every language it is written in. */
    public const DATA_SHEETS = ['ข้อมูลนำเข้า', 'Import data', '导入数据'];

    private const EXAMPLE_PRODUCTS = 3;

    private const REQUIRED_FILL = 'FFF8D7D3';

    private const OPTIONAL_FILL = 'FFEDEDED';

    public static function dataSheetName(): string
    {
        return match (app()->getLocale()) {
            'th' => self::DATA_SHEETS[0],
            'zh' => self::DATA_SHEETS[2],
            default => self::DATA_SHEETS[1],
        };
    }

    public static function write(string $path, ?User $user, ?string $familyCode): void
    {
        $importer = new ProductRowImporter($user, null, $familyCode);
        $columns = $importer->columns();
        $labels = $importer->columnLabels();
        $required = array_flip($importer->requiredColumns());
        $attributes = Attribute::whereIn('code', $columns)->get()->keyBy('code');
        $examples = self::exampleRows($user, $familyCode);

        $guide = [];
        foreach ($columns as $code) {
            $guide[$code] = [
                'label' => $labels[$code] ?? $code,
                'required' => isset($required[$code]),
                'type' => self::typeName($code, $attributes->get($code)),
                'how' => self::howToFill($code, $attributes->get($code)),
                'example' => collect($examples)->pluck($code)->first(fn ($v) => trim((string) $v) !== '') ?? self::exampleValue($code, $attributes->get($code)),
            ];
        }

        $book = new Spreadsheet;
        $data = $book->getActiveSheet()->setTitle(self::dataSheetName());
        self::writeHeader($data, $columns, $guide, notes: true);
        $data->freezePane('A2');

        self::writeGuide($book->createSheet()->setTitle(__('Instructions')), $columns, $guide);

        $sample = $book->createSheet()->setTitle(__('Example products'));
        self::writeHeader($sample, $columns, $guide, notes: false);
        $sample->freezePane('A2');
        $rowNumber = 2;
        foreach ($examples ?: [array_map(fn ($g) => $g['example'], $guide)] as $values) {
            foreach ($columns as $i => $code) {
                $sample->setCellValueExplicit([$i + 1, $rowNumber], (string) ($values[$code] ?? ''), DataType::TYPE_STRING);
            }
            $rowNumber++;
        }
        $sample->getStyle('A2:'.$sample->getHighestColumn().max(2, $rowNumber - 1))->getFont()->getColor()->setARGB('FF555555');

        $book->setActiveSheetIndex(0);
        (new Xlsx($book))->save($path);
        $book->disconnectWorksheets();
    }

    /** @param  array<string, array<string, mixed>>  $guide */
    private static function writeHeader(Worksheet $sheet, array $columns, array $guide, bool $notes): void
    {
        foreach ($columns as $i => $code) {
            $cell = $sheet->getCell([$i + 1, 1]);
            $cell->setValueExplicit($guide[$code]['label'], DataType::TYPE_STRING);
            $style = $sheet->getStyle($cell->getCoordinate());
            $style->getFont()->setBold(true);
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($guide[$code]['required'] ? self::REQUIRED_FILL : self::OPTIONAL_FILL);
            $style->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
            $sheet->getColumnDimensionByColumn($i + 1)->setWidth(22);
            if ($notes) {
                $comment = $sheet->getComment($cell->getCoordinate());
                $comment->setAuthor('PIM')->setWidth('260pt')->setHeight('120pt');
                $comment->getText()->createTextRun(($guide[$code]['required'] ? __('Required') : __('Optional'))." · {$code}\n")->getFont()->setBold(true);
                $comment->getText()->createText($guide[$code]['how']);
            }
        }
    }

    /** @param  array<string, array<string, mixed>>  $guide */
    private static function writeGuide(Worksheet $sheet, array $columns, array $guide): void
    {
        $sheet->setCellValue('A1', __('How to fill in the product import file'));
        $sheet->getStyle('A1')->getFont()->setBold(true)->setSize(14);
        $lines = [
            __('Fill in the ":sheet" sheet only: one product per row from row 2. Leave its header row as it is.', ['sheet' => self::dataSheetName()]),
            __('SKU is required. A row whose SKU is already in PIM updates that product; a new SKU creates one.'),
            __('A blank cell leaves the product\'s current value as it is.'),
            __('Categories take codes. Brands and option columns take an option\'s code or name; several options are separated by ; (option1;option2). See the import page\'s tips (category tree, brands, product options) for the codes.'),
            __('Columns with a red header must be filled in; the note on each header says how to fill it.'),
            __('The ":sheet" sheet shows products filled in — it is not imported.', ['sheet' => __('Example products')]),
        ];
        $row = 3;
        foreach ($lines as $i => $line) {
            $sheet->setCellValue("A{$row}", ($i + 1).'. '.$line);
            $sheet->mergeCells("A{$row}:G{$row}");
            $sheet->getStyle("A{$row}")->getAlignment()->setWrapText(true);
            $sheet->getRowDimension($row)->setRowHeight(30);
            $row++;
        }

        $row++;
        $headers = [__('No.'), __('Column (header in the file)'), __('Column code'), __('Required'), __('Data type'), __('How to fill it'), __('Example')];
        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, $row], $header);
        }
        $sheet->getStyle("A{$row}:G{$row}")->getFont()->setBold(true);
        $sheet->getStyle("A{$row}:G{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::OPTIONAL_FILL);
        $first = $row + 1;
        foreach ($columns as $i => $code) {
            $row++;
            $g = $guide[$code];
            foreach ([$i + 1, $g['label'], $code, $g['required'] ? __('Required') : __('Optional'), $g['type'], $g['how'], (string) $g['example']] as $c => $value) {
                $sheet->setCellValueExplicit([$c + 1, $row], (string) $value, DataType::TYPE_STRING);
            }
            if ($g['required']) {
                $sheet->getStyle("D{$row}")->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB(self::REQUIRED_FILL);
            }
        }
        $sheet->getStyle("A{$first}:G{$row}")->getAlignment()->setVertical(Alignment::VERTICAL_TOP)->setWrapText(true);
        foreach (['A' => 6, 'B' => 30, 'C' => 26, 'D' => 14, 'E' => 18, 'F' => 60, 'G' => 40] as $letter => $width) {
            $sheet->getColumnDimension($letter)->setWidth($width);
        }
    }

    private static function typeName(string $code, ?Attribute $attribute): string
    {
        if (in_array($code, ProductRowImporter::CATEGORY_COLUMNS, true)) {
            return __('Category code');
        }

        return match ($code) {
            'sku' => __('Text'),
            'type', 'status' => __('Option'),
            'enabled' => __('Yes / no'),
            default => match ($attribute?->type) {
                'textarea' => __('Long text'),
                'number' => __('Number'),
                'price' => __('Price'),
                'boolean' => __('Yes / no'),
                'date', 'datetime' => __('Date'),
                'select' => __('Option'),
                'multiselect' => __('Several options'),
                'image' => __('Image'),
                'gallery' => __('Images'),
                'file', 'video' => __('File'),
                default => __('Text'),
            },
        };
    }

    private static function howToFill(string $code, ?Attribute $attribute): string
    {
        return match (true) {
            $code === 'sku' => __('The product code, unique: an existing SKU updates that product, a new one creates it.'),
            $code === 'type' => __('simple (a product) or configurable (a product with variants). Blank: simple.'),
            $code === 'enabled' => __('1 = published, 0 = not published. Blank: 1.'),
            $code === 'status' => __('One of: :values. Blank: unchanged (a new product is "new").', ['values' => implode(', ', Product::STATUSES)]),
            $code === 'pcatname' => __('The category\'s code (level 1) — see the category tree. Filling only the deepest level is enough.'),
            $code === 'psubcatname' => __('The subcategory\'s code (level 2) — see the category tree.'),
            $code === 'productgroupname' => __('The product group\'s code (level 3) — see the category tree.'),
            default => match ($attribute?->type) {
                'textarea' => __('Text; HTML such as <p>…</p> is kept.'),
                'number' => __('A number, e.g. 4 or 12.5.'),
                'price' => __('A price, numbers only, e.g. 175.00.'),
                'boolean' => __('1 = yes, 0 = no.'),
                'date', 'datetime' => __('A date as YYYY-MM-DD, e.g. 2026-08-08.'),
                'select' => self::optionsHint($attribute, __('One option, its code or name')),
                'multiselect' => self::optionsHint($attribute, __('One or more options, their codes or names, separated by ; (option1;option2)')),
                'image' => __('The image\'s URL, e.g. https://…/image.jpg'),
                'gallery' => __('The images\' URLs written as ["url1","url2"]'),
                'file', 'video' => __('The file\'s URL or path.'),
                default => __('Text.'),
            },
        };
    }

    private static function optionsHint(Attribute $attribute, string $what): string
    {
        $codes = AttributeOption::where('attribute_id', $attribute->id)->where('is_active', true)->orderBy('sort_order')->orderBy('code')->limit(5)->pluck('code')->all();
        $where = $attribute->code === 'pbrand' ? __('the brands page') : __('the product options page');

        return $codes === []
            ? __(':what — see :where for the codes.', ['what' => $what, 'where' => $where])
            : __(':what, e.g. :codes — see :where for every code.', ['what' => $what, 'codes' => implode(', ', $codes), 'where' => $where]);
    }

    private static function exampleValue(string $code, ?Attribute $attribute): string
    {
        return match ($code) {
            'sku' => 'SKU-0001',
            'type' => 'simple',
            'enabled' => '1',
            'status' => Product::STATUS_NEW,
            default => '',
        };
    }

    /**
     * A few of PIM's own products in the template's columns — the products of the categories
     * bound to the template's families (any product when it isn't narrowed).
     *
     * @return list<array<string, string>>
     */
    private static function exampleRows(?User $user, ?string $familyCode): array
    {
        $query = Product::query()->whereNotNull('sku')->where('sku', '!=', '');
        $codes = array_values(array_filter(array_map('trim', explode(',', (string) $familyCode))));
        if ($codes !== []) {
            $query->whereIn('id', DB::table('product_category')
                ->join('category_attribute_family', 'category_attribute_family.category_id', '=', 'product_category.category_id')
                ->join('attribute_families', 'attribute_families.id', '=', 'category_attribute_family.family_id')
                ->whereIn('attribute_families.code', $codes)
                ->select('product_category.product_id'));
        }
        $ids = $query->orderByDesc('enabled')->orderByDesc('updated_at')->limit(self::EXAMPLE_PRODUCTS)->pluck('id')->all();
        if ($ids === []) {
            return [];
        }

        $multiple = self::multiselectCodes();
        $rows = [];
        foreach ((new ProductRowExporter($user))->rowsFor(Product::whereIn('id', $ids)) as $values) {
            $rows[] = self::forFile($values, $multiple);
        }

        return $rows;
    }

    /** @return array<string, true> the multiselect attributes' codes */
    public static function multiselectCodes(): array
    {
        return array_fill_keys(Attribute::where('type', 'multiselect')->pluck('code')->all(), true);
    }

    /**
     * A product's exported values as a product file writes them: a multiselect's stored JSON array
     * ["a","b"] as "a;b" (the import takes both).
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, true>  $multiselect
     * @return array<string, string>
     */
    public static function forFile(array $values, array $multiselect): array
    {
        foreach ($values as $code => $value) {
            $value = (string) $value;
            if (isset($multiselect[$code]) && str_starts_with(trim($value), '[')) {
                $list = json_decode($value, true);
                if (is_array($list)) {
                    $value = implode(';', array_map(fn ($v) => (string) $v, $list));
                }
            }
            $values[$code] = $value;
        }

        return $values;
    }
}
