<?php

namespace App\Services\ImportExport\Importers;

use App\Models\Category;
use App\Models\CategoryTranslation;
use App\Models\ImportConfig;
use App\Models\User;
use App\Services\ImportExport\Importers\Concerns\WritesLocalizedTranslation;
use App\Services\ImportExport\RowImportException;

/**
 * One level of the category tree, in the ERP master's own layout:
 *  depth 0 — ProdMainCat_Master (หมวดหมู่):       MainCatId, MainCatName, MainCatStatus, SeqNo
 *  depth 1 — ProdCat_Master     (หมวดหมู่ย่อย):    CatId, CatName, CatStatus, SeqNo, MainCatId, MainCatName
 *  depth 2 — ProdSubCat_Master  (กลุ่มสินค้า):     SubCatId, SubCatName, SubCatStatus, SeqNo, CatId, CatName, MainCatId, MainCatName
 *
 * All three still write the one `categories` tree (product links, option
 * mirrors and marketplace mappings all hang off it). Codes are lower-cased;
 * Status Active = enabled, Delete / Inactive = disabled (never deleted, so
 * products keep their category); SeqNo → sort_order. The *Name columns of
 * the parent levels are informational — the parent is found by its id.
 * Creating / editing a row needs the same permission as that level's
 * master page.
 */
class ErpCategoryLevelImporter implements RowImporterInterface
{
    use WritesLocalizedTranslation;

    /** depth => [id column, name column, status column, permission resource] */
    private const LEVELS = [
        0 => ['MainCatId', 'MainCatName', 'MainCatStatus', 'categories'],
        1 => ['CatId', 'CatName', 'CatStatus', 'subcategories'],
        2 => ['SubCatId', 'SubCatName', 'SubCatStatus', 'product_groups'],
    ];

    public function __construct(private readonly int $depth, private readonly ?User $user = null) {}

    /** ERP header names, in the ERP file's order. */
    public function headers(): array
    {
        [$id, $name, $status] = self::LEVELS[$this->depth];
        $headers = [$id, $name, $status, 'SeqNo'];
        for ($d = $this->depth - 1; $d >= 0; $d--) {
            $headers[] = self::LEVELS[$d][0];
            $headers[] = self::LEVELS[$d][1];
        }

        return $headers;
    }

    public function columns(): array
    {
        return array_map('strtolower', $this->headers());
    }

    public function columnLabels(): array
    {
        return array_combine($this->columns(), $this->headers());
    }

    public function requiredColumns(): array
    {
        $required = [strtolower(self::LEVELS[$this->depth][0]), strtolower(self::LEVELS[$this->depth][1])];
        if ($this->depth > 0) {
            $required[] = strtolower(self::LEVELS[$this->depth - 1][0]);
        }

        return $required;
    }

    public function importRow(array $row, ImportConfig $config): array
    {
        [$idCol, $nameCol, $statusCol, $resource] = array_map('strtolower', self::LEVELS[$this->depth]);
        $levelName = __('import.levels.'.CategoryRowImporter::LEVEL_KEYS[$this->depth]);

        $rawCode = trim((string) ($row[$idCol] ?? ''));
        $code = strtolower($rawCode);
        $active = $this->parseStatus((string) ($row[$statusCol] ?? ''));
        $existing = $code === '' ? null : Category::whereRaw('lower(code) = ?', [$code])->first();

        // a "Delete" row for something the system never had — nothing to do
        if ($active === false && ! $existing) {
            return [__(':code is marked :status and is not in the system — skipped', ['code' => $rawCode, 'status' => $row[$statusCol] ?? ''])];
        }

        if (! preg_match('/^[a-z][0-9]*$/', $code)) {
            throw new RowImportException(__('Invalid code ":code" (one letter followed by digits, e.g. A, A001, A001001)', ['code' => $rawCode]));
        }

        $name = trim(preg_replace('/\s+/u', ' ', (string) ($row[$nameCol] ?? '')));
        if ($name === '' && ! $existing) {
            throw new RowImportException(__(':column is required', ['column' => self::LEVELS[$this->depth][1]]));
        }

        if ($existing && CategoryRowImporter::depthOf($existing) !== $this->depth) {
            throw new RowImportException(__(':code is a :actual in the system, not a :expected', [
                'code' => $rawCode,
                'actual' => __('import.levels.'.CategoryRowImporter::LEVEL_KEYS[min(CategoryRowImporter::depthOf($existing), 2)]),
                'expected' => $levelName,
            ]));
        }

        $parent = null;
        if ($this->depth > 0) {
            $parentCol = strtolower(self::LEVELS[$this->depth - 1][0]);
            $parentCode = strtolower(trim((string) ($row[$parentCol] ?? '')));
            $parent = $parentCode === '' ? null : Category::whereRaw('lower(code) = ?', [$parentCode])->first();
            if (! $parent) {
                throw new RowImportException(__('Unknown :column ":code" — import the level above first', ['column' => self::LEVELS[$this->depth - 1][0], 'code' => $row[$parentCol] ?? '']));
            }
            if (CategoryRowImporter::depthOf($parent) !== $this->depth - 1) {
                throw new RowImportException(__(':code is not a :expected', [
                    'code' => $parent->code,
                    'expected' => __('import.levels.'.CategoryRowImporter::LEVEL_KEYS[$this->depth - 1]),
                ]));
            }
        }

        $action = $existing ? "edit_{$resource}" : "create_{$resource}";
        if ($this->user && ! $this->user->hasPermission($resource, $action)) {
            throw new RowImportException(__('You do not have permission to :action :level', [
                'action' => $existing ? __('edit') : __('create'),
                'level' => $levelName,
            ]));
        }

        $seq = trim((string) ($row['seqno'] ?? ''));
        $attributes = [
            'parent_id' => $parent?->id,
            'is_active' => $active ?? ($existing->is_active ?? true),
            'sort_order' => is_numeric($seq) ? (int) $seq : ($existing->sort_order ?? null),
        ];
        if ($name !== '') {
            $attributes['name'] = $this->resolveRawColumnValue($existing?->getRawOriginal('name'), $name, $config->source_locale);
        }

        if ($existing) {
            $existing->update($attributes);
            $category = $existing;
        } else {
            $category = Category::create($attributes + ['code' => $code, 'display_type' => 'default']);
        }

        if ($name !== '') {
            $this->writeLocalizedTranslation(CategoryTranslation::class, 'category_id', $category->id, $name, $config->source_locale, (bool) $config->ai_translate);
        }

        return [];
    }

    /** true = Active, false = Delete / Inactive, null = blank (keep). */
    private function parseStatus(string $status): ?bool
    {
        $s = strtolower(trim($status));
        if ($s === '') {
            return null;
        }
        if (in_array($s, ['active', '1', 'true', 'yes', 'y'], true)) {
            return true;
        }
        if (in_array($s, ['delete', 'deleted', 'inactive', '0', 'false', 'no', 'n'], true)) {
            return false;
        }

        throw new RowImportException(__('Unknown status ":status" (Active / Delete)', ['status' => $status]));
    }
}
