<?php

namespace App\Services\ImportExport;

use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;

class SpreadsheetWriter
{
    /**
     * @param array<int, string> $columns
     * @param iterable<array<string, mixed>> $rows
     * @param array<int, string>|null $headers หัวคอลัมน์ที่จะเขียนแทน $columns (ลำดับเดียวกัน) — null = ใช้ $columns
     */
    public static function write(string $absolutePath, string $format, array $columns, iterable $rows, string $separator = ',', ?array $headers = null): void
    {
        if ($format === 'csv') {
            self::writeCsv($absolutePath, $columns, $rows, $separator, $headers ?? $columns);
            return;
        }

        if ($format === 'xlsx') {
            self::writeXlsxStream($absolutePath, $columns, $rows, $headers ?? $columns);
            return;
        }

        self::writeSpreadsheet($absolutePath, $format, $columns, $rows, $headers ?? $columns);
    }

    private static function writeCsv(string $path, array $columns, iterable $rows, string $separator, array $headers): void
    {
        $handle = fopen($path, 'w');
        if ($handle === false) {
            throw new \RuntimeException("Unable to write file: {$path}");
        }

        fputcsv($handle, $headers, $separator);

        foreach ($rows as $row) {
            $line = [];
            foreach ($columns as $col) {
                $line[] = $row[$col] ?? '';
            }
            fputcsv($handle, $line, $separator);
        }

        fclose($handle);
    }

    /** Legacy .xls only — PhpSpreadsheet keeps every cell in memory. */
    private static function writeSpreadsheet(string $path, string $format, array $columns, iterable $rows, array $headers): void
    {
        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();

        foreach ($headers as $i => $header) {
            $sheet->setCellValue([$i + 1, 1], $header);
        }

        $rowIndex = 2;
        foreach ($rows as $row) {
            foreach ($columns as $i => $col) {
                $sheet->setCellValue([$i + 1, $rowIndex], $row[$col] ?? '');
            }
            $rowIndex++;
        }

        $writerType = $format === 'xls' ? 'Xls' : 'Xlsx';
        $writer = IOFactory::createWriter($spreadsheet, $writerType);
        $writer->save($path);
    }

    /**
     * Streaming .xlsx: rows go straight to the sheet XML on disk (inline
     * strings, no shared-string table), then get zipped. PhpSpreadsheet holds
     * every cell in memory — ~0.5 MB per 733-column row, so a full products
     * export (20k+ rows) needed GBs and minutes; this stays flat at a few MB.
     *
     * Typing mirrors PhpSpreadsheet's DefaultValueBinder closely enough for
     * our exports: ints/floats and plain numeric strings ("12", "-3.5") become
     * numbers; anything else — including "0123" (leading zero), long digit
     * strings and "=…" — stays text (never a formula).
     */
    private static function writeXlsxStream(string $path, array $columns, iterable $rows, array $headers): void
    {
        $sheetTmp = tempnam(sys_get_temp_dir(), 'xlsx_sheet_');
        $handle = $sheetTmp === false ? false : fopen($sheetTmp, 'w');
        if ($handle === false) {
            throw new \RuntimeException("Unable to write temp sheet for: {$path}");
        }

        try {
            $letters = [];
            foreach (array_keys($columns) as $i) {
                $letters[$i] = self::columnLetter($i + 1);
            }

            fwrite($handle, '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'."\n"
                .'<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<sheetViews><sheetView workbookViewId="0"><pane ySplit="1" topLeftCell="A2" activePane="bottomLeft" state="frozen"/></sheetView></sheetViews>'
                .'<sheetData>');

            $rowIndex = 1;
            $line = '<row r="1">';
            foreach (array_values($headers) as $i => $header) {
                $line .= self::cellXml($letters[$i] ?? self::columnLetter($i + 1), 1, (string) $header, true);
            }
            fwrite($handle, $line.'</row>');

            foreach ($rows as $row) {
                $rowIndex++;
                $line = '<row r="'.$rowIndex.'">';
                foreach (array_values($columns) as $i => $col) {
                    $value = $row[$col] ?? '';
                    if ($value === '' || $value === null) {
                        continue;
                    }
                    $line .= self::cellXml($letters[$i], $rowIndex, $value);
                }
                fwrite($handle, $line.'</row>');
            }

            fwrite($handle, '</sheetData></worksheet>');
            fclose($handle);
            $handle = null;

            $zip = new \ZipArchive();
            if ($zip->open($path, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
                throw new \RuntimeException("Unable to write file: {$path}");
            }
            $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                .'<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                .'<Default Extension="xml" ContentType="application/xml"/>'
                .'<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
                .'<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
                .'<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>'
                .'</Types>');
            $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
                .'</Relationships>');
            $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
                .'<sheets><sheet name="Worksheet" sheetId="1" r:id="rId1"/></sheets></workbook>');
            $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                .'<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
                .'<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>'
                .'</Relationships>');
            // style 0 = default, style 1 = bold (header row)
            $zip->addFromString('xl/styles.xml', '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                .'<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
                .'<fonts count="2"><font><sz val="11"/><name val="Calibri"/></font><font><b/><sz val="11"/><name val="Calibri"/></font></fonts>'
                .'<fills count="2"><fill><patternFill patternType="none"/></fill><fill><patternFill patternType="gray125"/></fill></fills>'
                .'<borders count="1"><border><left/><right/><top/><bottom/><diagonal/></border></borders>'
                .'<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
                .'<cellXfs count="2"><xf numFmtId="0" fontId="0" fillId="0" borderId="0" xfId="0"/><xf numFmtId="0" fontId="1" fillId="0" borderId="0" xfId="0" applyFont="1"/></cellXfs>'
                .'</styleSheet>');
            $zip->addFile($sheetTmp, 'xl/worksheets/sheet1.xml');
            if (! $zip->close()) {
                throw new \RuntimeException("Unable to write file: {$path}");
            }
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
            @unlink($sheetTmp);
        }
    }

    private static function cellXml(string $letter, int $rowIndex, mixed $value, bool $bold = false): string
    {
        $ref = $letter.$rowIndex;
        $style = $bold ? ' s="1"' : '';

        if (is_bool($value)) {
            return '<c r="'.$ref.'"'.$style.' t="b"><v>'.($value ? 1 : 0).'</v></c>';
        }
        if ((is_int($value) || is_float($value)) && is_finite((float) $value)) {
            return '<c r="'.$ref.'"'.$style.'><v>'.$value.'</v></c>';
        }

        $text = (string) $value;
        // plain decimal number without a leading zero (keeps "0123", SKUs
        // made of 16+ digits, "1e5" etc. as text) — what Excel users expect
        if (! $bold && preg_match('/^-?(0|[1-9]\d{0,14})(\.\d+)?$/', $text)) {
            return '<c r="'.$ref.'"'.$style.'><v>'.$text.'</v></c>';
        }

        return '<c r="'.$ref.'"'.$style.' t="inlineStr"><is><t xml:space="preserve">'.self::xmlText($text).'</t></is></c>';
    }

    private static function xmlText(string $text): string
    {
        if (! mb_check_encoding($text, 'UTF-8')) {
            $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        }
        // characters XML 1.0 forbids (control chars from pasted data)
        $text = preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $text) ?? '';
        // Excel's per-cell limit
        if (mb_strlen($text) > 32767) {
            $text = mb_substr($text, 0, 32767);
        }

        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    private static function columnLetter(int $index): string
    {
        $letter = '';
        while ($index > 0) {
            $mod = ($index - 1) % 26;
            $letter = chr(65 + $mod).$letter;
            $index = intdiv($index - 1, 26);
        }

        return $letter;
    }
}
