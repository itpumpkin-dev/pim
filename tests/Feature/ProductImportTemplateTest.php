<?php

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Product;
use App\Services\ImportExport\ProductImportTemplate;
use App\Services\ImportExport\SpreadsheetReader;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * The blank products import file, laid out like Shopee's: the sheet to fill in, the instructions,
 * example products — and the import still reads the sheet to fill in.
 */
beforeEach(fn () => app()->setLocale('th'));

it('writes the sheet to fill in, the instructions and example products', function () {
    $color = Attribute::create(['code' => 'zt_color', 'type' => 'select']);
    AttributeOption::create(['attribute_id' => $color->id, 'code' => 'red', 'admin_label' => 'Red', 'is_active' => true]);
    Attribute::create(['code' => 'zt_price', 'type' => 'price']);
    Product::create(['sku' => 'ZT-1', 'type' => 'simple', 'enabled' => true]);

    $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
    ProductImportTemplate::write($path, null, null);
    $book = IOFactory::load($path);
    unlink($path);

    expect($book->getSheetNames())->toBe(['ข้อมูลนำเข้า', 'คำแนะนำ', 'ตัวอย่างการลงสินค้า'])
        ->and($book->getActiveSheetIndex())->toBe(0);

    $data = $book->getSheet(0);
    expect($data->getHighestRow())->toBe(1) // nothing to import by accident
        ->and($data->getComment('A1')->getText()->getPlainText())->toContain('จำเป็นต้องกรอก · sku');

    $guide = collect($book->getSheet(1)->toArray(null, false, false, false))->keyBy(fn ($row) => $row[2]);
    expect($guide['sku'][3])->toBe('จำเป็นต้องกรอก')
        ->and($guide['zt_color'][5])->toContain('red')
        ->and($guide['zt_price'][4])->toBe('ราคา');

    $examples = $book->getSheet(2)->toArray(null, false, false, false);
    expect(collect($examples)->pluck(0))->toContain('ZT-1');
});

it('imports the sheet to fill in, whichever sheet the file was saved on', function () {
    $path = tempnam(sys_get_temp_dir(), 'tpl').'.xlsx';
    ProductImportTemplate::write($path, null, null);
    $book = IOFactory::load($path);
    $book->getSheet(0)->setCellValue('A2', 'ZT-NEW');
    $book->setActiveSheetIndex(1); // saved on the instructions
    (new Xlsx($book))->save($path);

    $rows = iterator_to_array(SpreadsheetReader::read($path, 'xlsx'), false);
    unlink($path);

    expect($rows)->toHaveCount(1)
        ->and(reset($rows[0]))->toBe('ZT-NEW');
});
