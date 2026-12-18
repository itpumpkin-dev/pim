<?php

namespace App\Services\ImportExport;

use PhpOffice\PhpSpreadsheet\IOFactory;

class SpreadsheetReader
{
    /**
     * Yields each data row as an associative array keyed by the header row.
     *
     * Blank rows at the end of the file are dropped: an xlsx often keeps tens of thousands of
     * formatted-but-empty rows after the data (one import file: 19,800 products, 41,586 rows),
     * and each one used to go through the importer and fail as "sku is required". A blank row
     * between data rows is still yielded, so row numbers in the job's log stay the file's own.
     */
    public static function read(string $absolutePath, string $format, string $separator = ','): \Generator
    {
        $rows = $format === 'csv' ? self::readCsv($absolutePath, $separator) : self::readSpreadsheet($absolutePath);

        $blank = [];
        foreach ($rows as $row) {
            if (self::isBlank($row)) {
                $blank[] = $row;

                continue;
            }
            foreach ($blank as $pending) {
                yield $pending;
            }
            $blank = [];
            yield $row;
        }
    }

    private static function isBlank(array $row): bool
    {
        foreach ($row as $value) {
            if ($value !== null && trim((string) $value) !== '') {
                return false;
            }
        }

        return true;
    }

    private static function readCsv(string $path, string $separator): \Generator
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            throw new \RuntimeException("Unable to open file: {$path}");
        }

        // escape='' disables fgetcsv's non-standard backslash-escape handling
        // (PHP's default) — without it, a literal backslash right before a
        // doubled quote in a field's content (e.g. embedded JSON with \"
        // sequences) desyncs the quoted-field state and silently shifts
        // every later column into the wrong field for the rest of the file.
        // See WooCommerceConverter::convert() for a reproduction.
        $header = fgetcsv($handle, 0, $separator, '"', '');
        if ($header === false) {
            fclose($handle);
            return;
        }
        $header = array_map(fn ($h) => trim((string) $h), $header);
        $count = count($header);

        while (($row = fgetcsv($handle, 0, $separator, '"', '')) !== false) {
            $row = array_slice(array_pad($row, $count, null), 0, $count);
            yield array_combine($header, $row);
        }

        fclose($handle);
    }

    /** xlsx: streamed row by row (StreamingXlsxReader) — loading the workbook ran imports out of memory. */
    private static function readSpreadsheet(string $path): \Generator
    {
        $header = null;
        $count = 0;
        foreach ((new StreamingXlsxReader)->rows($path) as $row) {
            if ($header === null) {
                $header = array_map(fn ($h) => trim((string) $h), $row);
                $count = count($header);

                continue;
            }
            $row = array_slice(array_pad($row, $count, null), 0, $count);
            yield array_combine($header, $row);
        }
    }

    /** The old whole-workbook read — kept for comparing StreamingXlsxReader against it in tests. */
    public static function readSpreadsheetWithPhpSpreadsheet(string $path): \Generator
    {
        $spreadsheet = IOFactory::load($path);
        $rows = $spreadsheet->getActiveSheet()->toArray(null, true, true, false);

        if (empty($rows)) {
            return;
        }

        $header = array_map(fn ($h) => trim((string) $h), array_shift($rows));
        $count = count($header);

        foreach ($rows as $row) {
            $row = array_slice(array_pad($row, $count, null), 0, $count);
            yield array_combine($header, $row);
        }
    }
}
