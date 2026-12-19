<?php

namespace App\Services\Marketplace\BulkEdit;

use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * One sheet of a "products to look at" export (Lazada / TikTok product lists): a bold frozen header
 * row, text kept as text (ids and SKUs are long numbers Excel would round), numbers as numbers, an
 * auto filter and sensible column widths.
 */
class ProductListSheet
{
    /** Excel's own limit for one cell, less a margin. */
    private const CELL_MAX = 32000;

    private int $row = 1;

    private int $columns = 0;

    public function __construct(private readonly Worksheet $sheet) {}

    public function header(array $headers): void
    {
        $this->columns = count($headers);
        foreach ($headers as $i => $header) {
            $this->sheet->setCellValue([$i + 1, 1], $header);
        }
        $range = 'A1:'.self::letter($this->columns - 1).'1';
        $this->sheet->getStyle($range)->getFont()->setBold(true);
        $this->sheet->getStyle($range)->getFill()->setFillType('solid')->getStartColor()->setRGB('EAF1FB');
        $this->sheet->freezePane('A2');
        $this->row = 2;
    }

    public function add(array $values): void
    {
        foreach (array_values($values) as $i => $value) {
            if ($value === null || $value === '') {
                continue;
            }
            is_int($value) || is_float($value)
                ? $this->sheet->setCellValue([$i + 1, $this->row], $value)
                : $this->sheet->setCellValueExplicit([$i + 1, $this->row], (string) $value, DataType::TYPE_STRING);
        }
        $this->row++;
    }

    /** @param  array<string, int>  $wide  column letter => width (others 16) */
    public function finish(array $wide = []): void
    {
        $last = self::letter($this->columns - 1);
        $this->sheet->setAutoFilter("A1:{$last}".max(1, $this->row - 1));
        for ($i = 0; $i < $this->columns; $i++) {
            $letter = self::letter($i);
            $this->sheet->getColumnDimension($letter)->setWidth($wide[$letter] ?? 16);
        }
    }

    public static function letter(int $index): string
    {
        return Coordinate::stringFromColumnIndex($index + 1);
    }

    public static function number(mixed $value): int|float|string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return is_numeric($value) ? $value + 0 : (string) $value;
    }

    /** Plain text for a cell: HTML (descriptions) loses its tags but keeps its line breaks. */
    public static function text(mixed $value, bool $html = false): string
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
}
