<?php

use App\Services\ImportExport\SpreadsheetReader;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * Blank rows after the data are dropped (an xlsx can carry tens of thousands of them), a blank
 * row between data rows is kept so the job's row numbers stay the file's own.
 */
it('drops trailing blank rows of a CSV and keeps blank rows between data rows', function () {
    $path = tempnam(sys_get_temp_dir(), 'csv');
    file_put_contents($path, "sku,name\nA,One\n,\nB,Two\n,\n , \n");

    $rows = iterator_to_array(SpreadsheetReader::read($path, 'csv'), false);
    unlink($path);

    expect(array_column($rows, 'sku'))->toBe(['A', '', 'B']);
});

it('drops trailing blank rows of an xlsx', function () {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([['sku', 'name'], ['A', 'One'], [null, null], ['B', 'Two']]);
    // formatted but empty rows far below the data, as Excel leaves them
    $sheet->getStyle('A5:B500')->getFont()->setBold(true);
    $sheet->setCellValue('A500', '');
    $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $rows = iterator_to_array(SpreadsheetReader::read($path, 'xlsx'), false);
    unlink($path);

    expect($rows)->toHaveCount(3)
        ->and(array_map(fn ($r) => (string) $r['sku'], $rows))->toBe(['A', '', 'B']);
});

/**
 * xlsx files are streamed (StreamingXlsxReader) instead of loaded whole — the values must stay
 * what PhpSpreadsheet's toArray(formatData: true) gave: shared and inline strings, numbers through
 * their format, dates, booleans, formulas' cached values, gaps between cells, skipped rows.
 */
it('streams an xlsx to the same values the whole-workbook read gave', function () {
    $spreadsheet = new Spreadsheet;
    $sheet = $spreadsheet->getActiveSheet();
    $sheet->fromArray([[' sku ', 'name', 'price', 'date', 'flag', 'sum', 'pct']]);
    $sheet->fromArray(['001', 'ไทย & <b>', 1234.5, 46000, true, null, 0.125], null, 'A2');
    $sheet->setCellValueExplicit('A2', '001', DataType::TYPE_STRING);
    $sheet->getStyle('C2')->getNumberFormat()->setFormatCode('#,##0.00');
    $sheet->getStyle('D2')->getNumberFormat()->setFormatCode('d/m/yyyy');
    $sheet->getStyle('G2')->getNumberFormat()->setFormatCode('0.0%');
    $sheet->setCellValue('F2', '=C2*2');
    $sheet->setCellValue('B3', 'gap before');   // A3 empty
    $sheet->setCellValue('A5', 7);              // row 4 absent
    $sheet->setCellValue('C5', 0.1 + 0.2);
    $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $normalize = fn (iterable $rows) => array_map(
        fn ($r) => array_map(fn ($v) => $v === null || $v === '' ? null : (string) $v, $r),
        iterator_to_array($rows, false),
    );
    $streamed = $normalize(SpreadsheetReader::read($path, 'xlsx'));
    $loaded = $normalize(SpreadsheetReader::readSpreadsheetWithPhpSpreadsheet($path));
    unlink($path);

    expect($streamed)->toBe($loaded)
        ->and(array_keys($streamed[0]))->toBe(['sku', 'name', 'price', 'date', 'flag', 'sum', 'pct'])
        ->and($streamed[0]['name'])->toBe('ไทย & <b>')
        ->and($streamed)->toHaveCount(4);
});

it('streams the sheet the xlsx was saved on, like getActiveSheet()', function () {
    $spreadsheet = new Spreadsheet;
    $spreadsheet->getActiveSheet()->fromArray([['sku'], ['FIRST']]);
    $second = $spreadsheet->createSheet();
    $second->fromArray([['sku'], ['SECOND']]);
    $spreadsheet->setActiveSheetIndex(1);
    $path = tempnam(sys_get_temp_dir(), 'xlsx').'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    $streamed = iterator_to_array(SpreadsheetReader::read($path, 'xlsx'), false);
    $loaded = iterator_to_array(SpreadsheetReader::readSpreadsheetWithPhpSpreadsheet($path), false);
    unlink($path);

    expect($streamed)->toBe([['sku' => 'SECOND']])->and($loaded)->toBe($streamed);
});
