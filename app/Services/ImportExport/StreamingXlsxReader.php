<?php

namespace App\Services\ImportExport;

use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use RuntimeException;
use XMLReader;
use ZipArchive;

/**
 * Reads the active sheet of an xlsx row by row (XMLReader over the zip entry) instead of loading
 * the whole workbook: PhpSpreadsheet's IOFactory::load() of a 4.9 MB product file went past the
 * worker's 512 MB memory limit and killed the import (2026-12-18). Memory here is the shared
 * strings plus one row.
 *
 * Values come out as PhpSpreadsheet's toArray(null, true, true) gave them — the cached value of a
 * formula, numbers through their cell's number format (dates "d/m/yyyy", "0.00", …) — so imports
 * read files exactly as before.
 */
class StreamingXlsxReader
{
    /** @var list<string> */
    private array $sharedStrings = [];

    /** @var list<string> style index => number format code */
    private array $styleFormats = [];

    /**
     * Every row of the active worksheet (the one the file was saved on — what getActiveSheet() read) as a list of cell values (column A = index 0), blank
     * rows included so the caller's row numbers stay the file's own.
     *
     * @return \Generator<int, list<string|null>>
     */
    public function rows(string $path): \Generator
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("Unable to open file: {$path}");
        }
        $sheetPath = $this->activeSheetPath($zip);
        $this->sharedStrings = $this->readSharedStrings($zip);
        $this->styleFormats = $this->readStyleFormats($zip);
        $zip->close();

        $reader = new XMLReader;
        if (! $reader->open('zip://'.str_replace('\\', '/', $path).'#'.$sheetPath, null, LIBXML_NONET | LIBXML_COMPACT)) {
            throw new RuntimeException("Unable to read the worksheet of: {$path}");
        }

        $expected = 1;
        try {
            while ($reader->read()) {
                if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'row') {
                    continue;
                }
                $number = (int) ($reader->getAttribute('r') ?: $expected);
                for (; $expected < $number; $expected++) {
                    yield []; // rows the file skips are blank rows
                }
                $expected = $number + 1;
                yield $this->readRow($reader);
            }
        } finally {
            $reader->close();
        }
    }

    /** @return list<string|null> */
    private function readRow(XMLReader $reader): array
    {
        $cells = [];
        if ($reader->isEmptyElement) {
            return $cells;
        }
        $depth = $reader->depth;
        $column = 0;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'row' && $reader->depth === $depth) {
                break;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT || $reader->localName !== 'c') {
                continue;
            }
            $ref = $reader->getAttribute('r');
            $index = $ref !== null ? $this->columnIndex($ref) : $column;
            $column = $index + 1;
            $type = $reader->getAttribute('t') ?? 'n';
            $style = (int) ($reader->getAttribute('s') ?? 0);
            [$value, $inline] = $this->readCell($reader);

            $cells[$index] = $this->value($type, $style, $value, $inline);
        }

        if ($cells === []) {
            return [];
        }
        $row = array_fill(0, max(array_keys($cells)) + 1, null);
        foreach ($cells as $i => $v) {
            $row[$i] = $v;
        }

        return $row;
    }

    /** @return array{0: ?string, 1: ?string} the <v> text and an inline string's text */
    private function readCell(XMLReader $reader): array
    {
        if ($reader->isEmptyElement) {
            return [null, null];
        }
        $depth = $reader->depth;
        $value = null;
        $inline = null;
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::END_ELEMENT && $reader->localName === 'c' && $reader->depth === $depth) {
                break;
            }
            if ($reader->nodeType !== XMLReader::ELEMENT) {
                continue;
            }
            if ($reader->localName === 'v') {
                $value = $reader->readString();
            } elseif ($reader->localName === 'is') {
                $inline = $this->textOf($reader->readOuterXml());
            }
        }

        return [$value, $inline];
    }

    private function value(string $type, int $style, ?string $value, ?string $inline): ?string
    {
        return match ($type) {
            's' => $value === null ? null : ($this->sharedStrings[(int) $value] ?? ''),
            'inlineStr' => $inline,
            'str', 'e', 'd' => $value,
            'b' => $value === null ? null : ($value === '1' ? 'TRUE' : 'FALSE'),
            default => $this->number($value, $style),
        };
    }

    /** A numeric cell through its number format, as toArray(formatData: true) gives it. */
    private function number(?string $value, int $style): ?string
    {
        if ($value === null || $value === '') {
            return $value;
        }
        $format = $this->styleFormats[$style] ?? NumberFormat::FORMAT_GENERAL;
        $number = str_contains($value, '.') || stripos($value, 'e') !== false ? (float) $value : (int) $value;
        if ($format === NumberFormat::FORMAT_GENERAL) {
            return NumberFormat::toFormattedString($number, NumberFormat::FORMAT_GENERAL);
        }

        return NumberFormat::toFormattedString($number, $format);
    }

    private function columnIndex(string $ref): int
    {
        $index = 0;
        $length = strspn($ref, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + (ord($ref[$i]) - 64);
        }

        return $index - 1;
    }

    private function activeSheetPath(ZipArchive $zip): string
    {
        $workbook = $zip->getFromName('xl/workbook.xml');
        $rels = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($workbook !== false && $rels !== false) {
            $wb = simplexml_load_string($workbook);
            $active = (int) ($wb?->bookViews->workbookView['activeTab'] ?? 0);
            $sheet = $wb?->sheets->sheet[$active] ?? $wb?->sheets->sheet[0] ?? null;
            // PIM's products template: its sheet to fill in, whichever sheet (the instructions, the
            // example products) the file was saved on
            foreach ($wb?->sheets->sheet ?? [] as $candidate) {
                if (in_array((string) $candidate['name'], ProductImportTemplate::DATA_SHEETS, true)) {
                    $sheet = $candidate;
                    break;
                }
            }
            $rid = $sheet ? (string) ($sheet->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'] ?? '') : '';
            foreach (simplexml_load_string($rels)?->Relationship ?? [] as $rel) {
                if ((string) $rel['Id'] === $rid) {
                    $target = ltrim((string) $rel['Target'], '/');

                    return str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
                }
            }
        }

        return 'xl/worksheets/sheet1.xml';
    }

    /** @return list<string> */
    private function readSharedStrings(ZipArchive $zip): array
    {
        $name = $zip->locateName('xl/sharedStrings.xml') !== false ? 'xl/sharedStrings.xml' : null;
        if ($name === null) {
            return [];
        }
        $reader = new XMLReader;
        $reader->XML($zip->getFromName($name), null, LIBXML_NONET | LIBXML_COMPACT);
        $strings = [];
        while ($reader->read()) {
            if ($reader->nodeType === XMLReader::ELEMENT && $reader->localName === 'si') {
                $strings[] = $this->textOf($reader->readOuterXml());
            }
        }
        $reader->close();

        return $strings;
    }

    /** The text of a <si> / <is> element: its <t> runs, without phonetic (<rPh>) runs. */
    private function textOf(string $xml): string
    {
        $xml = preg_replace('#<(?:\w+:)?rPh\b.*?</(?:\w+:)?rPh>#s', '', $xml) ?? $xml;
        preg_match_all('#<(?:\w+:)?t(?:\s[^>]*)?>(.*?)</(?:\w+:)?t>|<(?:\w+:)?t(?:\s[^>]*)?/>#s', $xml, $matches);

        return html_entity_decode(implode('', $matches[1]), ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /** @return list<string> cellXfs index => format code */
    private function readStyleFormats(ZipArchive $zip): array
    {
        $styles = $zip->getFromName('xl/styles.xml');
        if ($styles === false) {
            return [];
        }
        $xml = simplexml_load_string($styles);
        if (! $xml) {
            return [];
        }
        $custom = [];
        foreach ($xml->numFmts->numFmt ?? [] as $numFmt) {
            $custom[(int) $numFmt['numFmtId']] = (string) $numFmt['formatCode'];
        }
        $formats = [];
        foreach ($xml->cellXfs->xf ?? [] as $xf) {
            $id = (int) ($xf['numFmtId'] ?? 0);
            $formats[] = $custom[$id] ?? (NumberFormat::builtInFormatCode($id) ?: NumberFormat::FORMAT_GENERAL);
        }

        return $formats;
    }
}
