<?php

namespace App\Services\ImportExport;

use App\Models\Category;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\ImportExport\Importers\CategoryRowImporter;
use Illuminate\Support\Facades\DB;

/**
 * Turns the ERP's flat category master (one row per Product Group, all three
 * levels side by side: MainCatId | MainCatName | CatId | CatName | SubCatId |
 * SubCatName) into CategoryRowImporter's one-row-per-node file.
 *
 * The ERP export contradicts itself in places (one code with two names, one
 * code under two parents, catch-all groups like Y001001 pasted under many
 * subcategories). The rule agreed with the business is "อิงตาม MASTER": when
 * the file disagrees with itself, the category as it is in the system wins;
 * a code the system doesn't have yet that the file can't agree on is skipped.
 * Where the file *is* consistent but differs from the system (rename / move)
 * the change is offered and the user ticks which ones to apply.
 */
class ErpCategoryConverter
{
    /** The ERP file's header row, in order — also the categories import sample's columns. */
    public const HEADERS = ['MainCatId', 'MainCatName', 'CatId', 'CatName', 'SubCatId', 'SubCatName'];

    /** ERP header => level (0 = หมวดหมู่, 1 = หมวดหมู่ย่อย, 2 = กลุ่มสินค้า) and role */
    public const COLUMNS = [
        'maincatid' => [0, 'code'], 'maincatname' => [0, 'name'],
        'catid' => [1, 'code'], 'catname' => [1, 'name'],
        'subcatid' => [2, 'code'], 'subcatname' => [2, 'name'],
    ];

    /**
     * @return array{
     *   items: list<array{code: string, name: string, parent_code: string, depth: int, status: string, old_name: ?string, old_parent: ?string, resolved: ?string, rows: list<int>}>,
     *   skipped: list<array{code: string, names: string, reason: string, rows: list<int>}>,
     *   missing: list<array{code: string, name: string, depth: int, products: int}>,
     *   stats: array<string, int>
     * }
     */
    public function analyze(string $absolutePath, string $locale, ?string $format = null, string $separator = ','): array
    {
        $format ??= strtolower(pathinfo($absolutePath, PATHINFO_EXTENSION)) === 'csv' ? 'csv' : 'xlsx';

        return $this->analyzeRows(SpreadsheetReader::read($absolutePath, $format, $separator), $locale);
    }

    /**
     * @param  iterable<array<string, mixed>>  $rows  header-keyed (SpreadsheetReader)
     */
    public function analyzeRows(iterable $rows, string $locale): array
    {
        $previousLocale = app()->getLocale();
        app()->setLocale($locale); // compare against the names in the file's language
        try {
            return $this->doAnalyze($this->readNodes($rows));
        } finally {
            app()->setLocale($previousLocale);
        }
    }

    /** True when a header row is the ERP layout (rather than CategoryRowImporter's). */
    public static function isErpHeader(array $headers): bool
    {
        $normalized = array_map(fn ($h) => strtolower(preg_replace('/\s+/', '', (string) $h)), $headers);

        return in_array('maincatid', $normalized, true) && in_array('maincatname', $normalized, true);
    }

    /**
     * Rows for the categories import sample, in the ERP layout: one row per
     * Product Group with its whole chain (a category / subcategory with
     * nothing under it gets a row of its own with the lower columns blank).
     * Codes are written the ERP way (upper case) — import lower-cases them.
     *
     * @return list<array<string, string>>
     */
    public static function sampleRows(bool $withExisting): array
    {
        if (! $withExisting) {
            return [
                ['MainCatId' => 'A', 'MainCatName' => 'เครื่องมือไฟฟ้า', 'CatId' => 'A001', 'CatName' => 'เครื่องฉีดน้ำแรงดันสูงและอุปกรณ์เสริม', 'SubCatId' => 'A001001', 'SubCatName' => 'เครื่องฉีดน้ำแรงดันสูง'],
                ['MainCatId' => 'A', 'MainCatName' => 'เครื่องมือไฟฟ้า', 'CatId' => 'A002', 'CatName' => 'เครื่องเป่าลม-ดูดฝุ่น', 'SubCatId' => 'A002001', 'SubCatName' => 'เครื่องดูดฝุ่น'],
                ['MainCatId' => 'A', 'MainCatName' => 'เครื่องมือไฟฟ้า', 'CatId' => 'A002', 'CatName' => 'เครื่องเป่าลม-ดูดฝุ่น', 'SubCatId' => 'A002002', 'SubCatName' => 'เครื่องเป่าลม'],
            ];
        }

        $all = Category::query()->get(['id', 'code', 'name', 'parent_id']);
        $children = $all->groupBy(fn ($c) => (string) $c->parent_id);
        $rows = [];
        $walk = function (Category $node, array $chain) use (&$walk, &$rows, $children): void {
            $chain[] = $node;
            $kids = ($children[(string) $node->id] ?? collect())->sortBy('code');
            if ($kids->isEmpty() || count($chain) >= 3) {
                $cell = fn (int $i, string $field) => isset($chain[$i]) ? ($field === 'code' ? strtoupper((string) $chain[$i]->code) : (string) $chain[$i]->name) : '';
                $rows[] = [
                    'MainCatId' => $cell(0, 'code'), 'MainCatName' => $cell(0, 'name'),
                    'CatId' => $cell(1, 'code'), 'CatName' => $cell(1, 'name'),
                    'SubCatId' => $cell(2, 'code'), 'SubCatName' => $cell(2, 'name'),
                ];

                return;
            }
            foreach ($kids as $kid) {
                $walk($kid, $chain);
            }
        };
        foreach (($children[''] ?? collect())->sortBy('code') as $root) {
            $walk($root, []);
        }

        return $rows;
    }

    /**
     * CategoryRowImporter rows (keyed by its column codes), parents before
     * children. A rename / move whose code is not in $accepted keeps the
     * system's current name / parent.
     *
     * @param  array<string, mixed>  $analysis
     * @param  list<string>  $accepted
     * @return list<array<string, string>>
     */
    public function importRows(array $analysis, array $accepted, string $locale): array
    {
        $accepted = array_flip(array_map('strtolower', $accepted));
        $items = $analysis['items'];
        usort($items, fn ($a, $b) => [$a['depth'], $a['code']] <=> [$b['depth'], $b['code']]);

        $existing = Category::whereIn('code', array_column($items, 'code'))->get()->keyBy('code');
        $levelLabels = [];
        foreach (CategoryRowImporter::LEVEL_KEYS as $d => $key) {
            $levelLabels[$d] = __("import.levels.{$key}", [], $locale);
        }

        $rows = [];
        foreach ($items as $item) {
            $e = $existing[$item['code']] ?? null;
            $take = isset($accepted[$item['code']]);
            $name = $item['old_name'] !== null && ! $take ? $item['old_name'] : $item['name'];
            $parent = $item['old_parent'] !== null && ! $take ? $item['old_parent'] : $item['parent_code'];

            $rows[] = [
                'code' => $item['code'],
                'name' => $name,
                // the rest is not in the ERP file — keep what the system has
                'slug' => (string) ($e->slug ?? ''),
                'description' => (string) ($e->description ?? ''),
                'parent_code' => $parent,
                'level' => $levelLabels[$item['depth']] ?? '',
                'display_type' => (string) ($e->display_type ?? 'default'),
                'thumbnail' => $e ? (AttributeValueFormatter::resolveStorageUrl($e->thumbnail) ?? '') : '',
                'is_active' => $e ? ($e->is_active ? '1' : '0') : '1',
            ];
        }

        return $rows;
    }

    /**
     * @return array<string, array{depths: array<int, true>, names: array<string, int>, parents: array<string, true>, rows: list<int>}>
     */
    /** @param iterable<array<string, mixed>> $rows header-keyed */
    private function readNodes(iterable $rows): array
    {
        $nodes = [];
        $index = null;
        $line = 1;
        foreach ($rows as $assoc) {
            $line++;
            if ($index === null) {
                // header => position, by normalized header name
                $header = array_map(fn ($h) => strtolower(preg_replace('/\s+/', '', (string) $h)), array_keys($assoc));
                $index = [];
                foreach (self::COLUMNS as $key => $_) {
                    $pos = array_search($key, $header, true);
                    if ($pos === false) {
                        throw new \InvalidArgumentException(__('The file is missing the ERP column ":column" (needs MainCatId, MainCatName, CatId, CatName, SubCatId, SubCatName).', ['column' => $key]));
                    }
                    $index[$key] = $pos;
                }
            }
            $row = array_values($assoc);
            $cell = fn (string $key) => trim(preg_replace('/\s+/u', ' ', (string) ($row[$index[$key]] ?? '')));
            $chain = [
                [$cell('maincatid'), $cell('maincatname')],
                [$cell('catid'), $cell('catname')],
                [$cell('subcatid'), $cell('subcatname')],
            ];
            if ($chain[0][0] === '' && $chain[1][0] === '' && $chain[2][0] === '') {
                continue;
            }
            foreach ($chain as $depth => [$code, $name]) {
                if ($code === '') {
                    continue;
                }
                $key = strtolower($code);
                $nodes[$key] ??= ['code' => $code, 'depths' => [], 'names' => [], 'parents' => [], 'rows' => []];
                $nodes[$key]['depths'][$depth] = true;
                if ($name !== '') {
                    $nodes[$key]['names'][$name] = ($nodes[$key]['names'][$name] ?? 0) + 1;
                }
                $nodes[$key]['parents'][$depth === 0 ? '' : strtolower($chain[$depth - 1][0])] = true;
                $nodes[$key]['rows'][] = $line;
            }
        }
        if ($index === null) {
            throw new \InvalidArgumentException(__('The file has no data rows.'));
        }

        return $nodes;
    }

    private static function normalizeName(string $name): string
    {
        return mb_strtolower(preg_replace('/\s*\/\s*/u', '/', preg_replace('/\s+/u', ' ', trim($name))));
    }

    /** @param array<string, mixed> $nodes */
    private function doAnalyze(array $nodes): array
    {
        $db = Category::query()->get(['id', 'code', 'name', 'parent_id'])->keyBy(fn ($c) => strtolower($c->code));
        $dbById = $db->keyBy('id');
        $dbDepth = function (Category $c) use ($dbById): int {
            $d = 0;
            for ($p = $c->parent_id; $p !== null && $d < 5; $p = $dbById[$p]->parent_id ?? null) {
                $d++;
            }

            return $d;
        };

        $items = [];
        $skipped = [];
        foreach ($nodes as $key => $node) {
            $e = $db[$key] ?? null;
            $rows = array_values(array_unique($node['rows']));
            $allNames = implode(' / ', array_keys($node['names']));
            $skip = function (string $reason) use (&$skipped, $key, $allNames, $rows): void {
                $skipped[$key] = ['code' => $key, 'names' => $allNames, 'reason' => $reason, 'rows' => $rows];
            };

            // ERP codes are one letter + digits (A, A001, A001001) — anything
            // else is a typo or a test row (e.g. "T0est01")
            if (! preg_match('/^[A-Za-z][0-9]*$/', $node['code'])) {
                $skip(__('Invalid code format'));

                continue;
            }

            $resolved = [];

            // level
            if (count($node['depths']) > 1) {
                if (! $e) {
                    $skip(__('Appears at more than one level'));

                    continue;
                }
                $depth = $dbDepth($e);
                $resolved[] = __('level');
            } else {
                $depth = array_key_first($node['depths']);
            }

            // name — spacing around "/" and letter case don't count as a conflict
            $distinct = [];
            arsort($node['names']);
            foreach (array_keys($node['names']) as $n) {
                $distinct[self::normalizeName($n)] ??= $n;
            }
            if (count($distinct) > 1) {
                if (! $e) {
                    $skip(__('One code with several names: :names', ['names' => implode(' / ', $distinct)]));

                    continue;
                }
                $name = $e->name;
                $resolved[] = __('name');
            } else {
                $name = reset($distinct) ?: ($e->name ?? '');
                if ($e && self::normalizeName($name) === self::normalizeName((string) $e->name)) {
                    $name = $e->name; // same apart from spacing/case — not a rename
                }
            }
            if ($name === '') {
                $skip(__('Name is empty'));

                continue;
            }

            // parent
            $parents = array_keys($node['parents']);
            if (count($parents) > 1) {
                if (! $e) {
                    $skip(__('Under several parents: :parents', ['parents' => implode(', ', $parents)]));

                    continue;
                }
                $parent = $e->parent_id ? strtolower($dbById[$e->parent_id]->code ?? '') : '';
                $resolved[] = __('parent');
            } else {
                $parent = (string) $parents[0];
            }

            $oldName = $e?->name;
            $oldParent = $e ? ($e->parent_id ? strtolower($dbById[$e->parent_id]->code ?? '') : '') : null;
            $renamed = $e && $name !== $oldName;
            $moved = $e && $parent !== $oldParent;

            $items[$key] = [
                'code' => $key,
                'name' => $name,
                'parent_code' => $parent,
                'depth' => $depth,
                'status' => ! $e ? 'new' : ($renamed && $moved ? 'rename_move' : ($renamed ? 'rename' : ($moved ? 'move' : 'same'))),
                'old_name' => $renamed ? $oldName : null,
                'old_parent' => $moved ? $oldParent : null,
                'resolved' => $resolved === [] ? null : implode(', ', $resolved),
                'rows' => $rows,
            ];
        }

        // a child whose parent is neither going in nor already in the system
        do {
            $changed = false;
            foreach ($items as $key => $item) {
                $p = $item['parent_code'];
                if ($p !== '' && ! isset($items[$p]) && ! isset($db[$p])) {
                    $skipped[$key] = ['code' => $key, 'names' => $item['name'], 'reason' => __('Parent :parent was skipped', ['parent' => $p]), 'rows' => $item['rows']];
                    unset($items[$key]);
                    $changed = true;
                }
            }
        } while ($changed);

        $inFile = array_flip(array_keys($nodes));
        $missingRows = $db->reject(fn ($c, $key) => isset($inFile[$key]));
        $productCounts = DB::table('product_category')->whereIn('category_id', $missingRows->pluck('id'))
            ->selectRaw('category_id, count(*) n')->groupBy('category_id')->pluck('n', 'category_id');
        $missing = $missingRows->map(fn ($c) => [
            'code' => $c->code,
            'name' => (string) $c->name,
            'depth' => $dbDepth($c),
            'products' => (int) ($productCounts[$c->id] ?? 0),
        ])->sortBy([['products', 'desc'], ['code', 'asc']])->values()->all();

        $items = array_values($items);
        usort($items, fn ($a, $b) => [$a['depth'], $a['code']] <=> [$b['depth'], $b['code']]);
        $skipped = array_values($skipped);
        usort($skipped, fn ($a, $b) => strcmp($a['code'], $b['code']));

        $count = fn (array $statuses) => count(array_filter($items, fn ($i) => in_array($i['status'], $statuses, true)));

        return [
            'items' => $items,
            'skipped' => $skipped,
            'missing' => $missing,
            'stats' => [
                'total' => count($items),
                'new' => $count(['new']),
                'rename' => $count(['rename', 'rename_move']),
                'move' => $count(['move', 'rename_move']),
                'same' => $count(['same']),
                'resolved' => count(array_filter($items, fn ($i) => $i['resolved'] !== null)),
                'skipped' => count($skipped),
                'missing' => count($missing),
                'missing_with_products' => count(array_filter($missing, fn ($m) => $m['products'] > 0)),
            ],
        ];
    }
}
