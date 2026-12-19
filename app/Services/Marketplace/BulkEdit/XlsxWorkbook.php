<?php

namespace App\Services\Marketplace\BulkEdit;

use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use ZipArchive;

/**
 * A marketplace's own xlsx (Lazada / TikTok Shop Seller Center bulk-edit files) read and edited in
 * place at the XML level: only the cells written change and only the sheets holding them are
 * rewritten, so everything else the platform put in the file — hidden sheets, dropdowns, styles,
 * custom properties — stays byte for byte. PhpSpreadsheet would rebuild the whole file.
 */
class XlsxWorkbook
{
    public const NS = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL_NS = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /** @var list<string> */
    private array $shared = [];

    /** @var array<string, string> sheet name => zip entry */
    private array $sheets = [];

    /** @var array<string, DOMDocument> zip entry => its parsed XML, read when first asked for */
    private array $doms = [];

    /** @var array<string, true> zip entries written to */
    private array $dirty = [];

    public function __construct(private readonly string $path, private readonly string $name)
    {
        $zip = new ZipArchive;
        if ($zip->open($path) !== true) {
            throw new RuntimeException("{$name}: not an xlsx file.");
        }
        try {
            $this->shared = $this->sharedStrings($zip);
            $this->sheets = array_filter($this->sheetPaths($zip), fn (string $entry) => $zip->statName($entry) !== false);
        } finally {
            $zip->close();
        }
        if ($this->sheets === []) {
            throw new RuntimeException("{$name}: not an xlsx file.");
        }
    }

    public function name(): string
    {
        return $this->name;
    }

    /** @return list<string> */
    public function sheetNames(): array
    {
        return array_keys($this->sheets);
    }

    public function hasSheet(string $sheet): bool
    {
        return isset($this->sheets[$sheet]);
    }

    /**
     * @return array<int, array<int, string>> row number => column index (0-based) => text
     */
    public function rows(string $sheet): array
    {
        $rows = [];
        foreach ($this->dom($sheet)->getElementsByTagNameNS(self::NS, 'row') as $row) {
            $cells = [];
            foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $cell) {
                $cells[self::columnIndex($cell->getAttribute('r'))] = $this->cellText($cell);
            }
            $rows[(int) $row->getAttribute('r')] = $cells;
        }

        return $rows;
    }

    /**
     * The sheet's number / text-length rules (Excel data validation), by column: what the platform
     * itself will refuse on upload.
     *
     * @return array<int, list<array{type: string, operator: string, min: ?float, max: ?float, error: string}>>
     */
    public function validations(string $sheet): array
    {
        $rules = [];
        foreach ($this->dom($sheet)->getElementsByTagNameNS(self::NS, 'dataValidation') as $rule) {
            $type = $rule->getAttribute('type');
            if (! in_array($type, ['whole', 'decimal', 'textLength'], true)) {
                continue;
            }
            $formula = fn (string $tag) => ($node = $rule->getElementsByTagNameNS(self::NS, $tag)->item(0)) && is_numeric(trim($node->textContent))
                ? (float) trim($node->textContent) : null;
            $entry = [
                'type' => $type,
                'operator' => $rule->getAttribute('operator') ?: 'between',
                'min' => $formula('formula1'),
                'max' => $formula('formula2'),
                'error' => $rule->getAttribute('error'),
            ];
            foreach (preg_split('/\s+/', trim($rule->getAttribute('sqref'))) as $range) {
                if (preg_match('/^([A-Z]+)\d*(?::([A-Z]+)\d*)?$/', $range, $m)) {
                    for ($c = self::columnIndex($m[1]); $c <= self::columnIndex($m[2] ?? $m[1]); $c++) {
                        $rules[$c][] = $entry;
                    }
                }
            }
        }

        return $rules;
    }

    /** A cell's new text, written as an inline string (its style kept). */
    public function setCell(string $sheet, int $rowNumber, int $column, string $value): void
    {
        $entry = $this->sheets[$sheet] ?? throw new RuntimeException("{$this->name}: no sheet {$sheet}.");
        $dom = $this->dom($sheet);
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('m', self::NS);
        $row = $xpath->query("//m:sheetData/m:row[@r='{$rowNumber}']")->item(0);
        if (! $row instanceof DOMElement) {
            throw new RuntimeException("{$this->name}: row {$rowNumber} not found.");
        }

        $cell = null;
        $after = null;
        foreach ($row->getElementsByTagNameNS(self::NS, 'c') as $candidate) {
            $index = self::columnIndex($candidate->getAttribute('r'));
            if ($index === $column) {
                $cell = $candidate;
                break;
            }
            if ($index > $column) {
                $after = $candidate;
                break;
            }
        }
        if ($cell === null) {
            $cell = $dom->createElementNS(self::NS, 'c');
            $cell->setAttribute('r', self::columnLetters($column).$rowNumber);
            $row->insertBefore($cell, $after);
        }

        while ($cell->firstChild) {
            $cell->removeChild($cell->firstChild);
        }
        $cell->setAttribute('t', 'inlineStr');
        $is = $dom->createElementNS(self::NS, 'is');
        $t = $dom->createElementNS(self::NS, 't');
        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
        $t->appendChild($dom->createTextNode(self::xmlSafe($value)));
        $is->appendChild($t);
        $cell->appendChild($is);
        $this->dirty[$entry] = true;
    }

    /** Writes the changed sheets back into the file; nothing else in it is touched. */
    public function save(): void
    {
        if ($this->dirty === []) {
            return;
        }
        $zip = new ZipArchive;
        if ($zip->open($this->path) !== true) {
            throw new RuntimeException("{$this->name}: could not be reopened for writing.");
        }
        foreach (array_keys($this->dirty) as $entry) {
            $zip->addFromString($entry, $this->doms[$entry]->saveXML());
        }
        $zip->close();
        $this->dirty = [];
    }

    public static function columnIndex(string $ref): int
    {
        $index = 0;
        $length = strspn($ref, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ');
        for ($i = 0; $i < $length; $i++) {
            $index = $index * 26 + (ord($ref[$i]) - 64);
        }

        return $index - 1;
    }

    public static function columnLetters(int $index): string
    {
        $letters = '';
        for ($n = $index + 1; $n > 0; $n = intdiv($n - 1, 26)) {
            $letters = chr(65 + ($n - 1) % 26).$letters;
        }

        return $letters;
    }

    /** Characters XML 1.0 can't hold (control characters pasted into a description) are dropped. */
    public static function xmlSafe(string $value): string
    {
        return preg_replace('/[^\x{9}\x{A}\x{D}\x{20}-\x{D7FF}\x{E000}-\x{FFFD}\x{10000}-\x{10FFFF}]/u', '', $value) ?? '';
    }

    private function dom(string $sheet): DOMDocument
    {
        $entry = $this->sheets[$sheet] ?? throw new RuntimeException("{$this->name}: no sheet {$sheet}.");
        if (! isset($this->doms[$entry])) {
            $zip = new ZipArchive;
            if ($zip->open($this->path) !== true) {
                throw new RuntimeException("{$this->name}: could not be reopened.");
            }
            $xml = $zip->getFromName($entry);
            $zip->close();
            $dom = new DOMDocument;
            $dom->preserveWhiteSpace = true;
            if ($xml === false || ! $dom->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE)) {
                throw new RuntimeException("{$this->name}: sheet {$sheet} could not be read.");
            }
            $this->doms[$entry] = $dom;
        }

        return $this->doms[$entry];
    }

    /** @return array<string, string> sheet name => zip entry */
    private function sheetPaths(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/workbook.xml');
        $relsXml = $zip->getFromName('xl/_rels/workbook.xml.rels');
        if ($xml === false || $relsXml === false) {
            return [];
        }
        $workbook = new DOMDocument;
        $workbook->loadXML($xml, LIBXML_NONET);
        $rels = new DOMDocument;
        $rels->loadXML($relsXml, LIBXML_NONET);
        $targets = [];
        foreach ($rels->getElementsByTagName('Relationship') as $rel) {
            $target = ltrim($rel->getAttribute('Target'), '/');
            $targets[$rel->getAttribute('Id')] = str_starts_with($target, 'xl/') ? $target : 'xl/'.$target;
        }

        $paths = [];
        foreach ($workbook->getElementsByTagNameNS(self::NS, 'sheet') as $sheet) {
            $target = $targets[$sheet->getAttributeNS(self::REL_NS, 'id')] ?? null;
            if ($target !== null) {
                $paths[$sheet->getAttribute('name')] = $target;
            }
        }

        return $paths;
    }

    /** @return list<string> */
    private function sharedStrings(ZipArchive $zip): array
    {
        $xml = $zip->getFromName('xl/sharedStrings.xml');
        if ($xml === false) {
            return [];
        }
        $dom = new DOMDocument;
        $dom->loadXML($xml, LIBXML_NONET | LIBXML_PARSEHUGE);
        $strings = [];
        foreach ($dom->getElementsByTagNameNS(self::NS, 'si') as $si) {
            $strings[] = $this->text($si);
        }

        return $strings;
    }

    private function cellText(DOMElement $cell): string
    {
        $type = $cell->getAttribute('t');
        if ($type === 'inlineStr') {
            return $this->text($cell);
        }
        $v = $cell->getElementsByTagNameNS(self::NS, 'v')->item(0)?->textContent ?? '';

        return $type === 's' ? ($this->shared[(int) $v] ?? '') : $v;
    }

    /** The text runs (<t>) of a cell or shared string, phonetic runs left out. */
    private function text(DOMElement $node): string
    {
        $text = '';
        foreach ($node->getElementsByTagNameNS(self::NS, 't') as $t) {
            if ($t->parentNode?->localName !== 'rPh' && $t->parentNode?->parentNode?->localName !== 'rPh') {
                $text .= $t->textContent;
            }
        }

        return $text;
    }
}
