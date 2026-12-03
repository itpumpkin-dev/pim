<?php

namespace App\Services\ImportExport\Exporters;

use App\Models\Category;
use App\Models\ExportConfig;
use App\Services\ImportExport\Importers\ErpCategoryLevelImporter;

/**
 * One level of the category tree in the ERP master's layout (see
 * ErpCategoryLevelImporter) — round-trips with that importer, and is what the
 * "sample with existing data" download for these types is built from.
 */
class ErpCategoryLevelExporter implements RowExporterInterface
{
    public function __construct(private readonly int $depth) {}

    public function columns(): array
    {
        return (new ErpCategoryLevelImporter($this->depth))->columns();
    }

    public function rows(ExportConfig $config): \Generator
    {
        $all = Category::query()->get(['id', 'code', 'name', 'parent_id', 'is_active', 'sort_order'])->keyBy('id');
        $chain = function (Category $c) use ($all): array {
            $path = [$c];
            for ($p = $c->parent_id; $p !== null && count($path) < 5; $p = $all[$p]->parent_id ?? null) {
                if (! isset($all[$p])) {
                    break;
                }
                array_unshift($path, $all[$p]);
            }

            return $path;
        };

        $rows = $all->map(fn ($c) => ['c' => $c, 'path' => $chain($c)])
            ->filter(fn ($x) => count($x['path']) === $this->depth + 1)
            ->sortBy([
                fn ($a, $b) => [$a['c']->sort_order === null, $a['c']->sort_order, $a['c']->code] <=> [$b['c']->sort_order === null, $b['c']->sort_order, $b['c']->code],
            ]);

        $ids = ['maincatid', 'catid', 'subcatid'];
        $names = ['maincatname', 'catname', 'subcatname'];
        $statuses = ['maincatstatus', 'catstatus', 'subcatstatus'];

        foreach ($rows as ['c' => $c, 'path' => $path]) {
            $row = [
                $statuses[$this->depth] => $c->is_active ? 'Active' : 'Delete',
                'seqno' => $c->sort_order === null ? '' : (string) $c->sort_order,
            ];
            foreach ($path as $d => $node) {
                $row[$ids[$d]] = strtoupper((string) $node->code);
                $row[$names[$d]] = (string) $node->name;
            }

            yield $row;
        }
    }
}
