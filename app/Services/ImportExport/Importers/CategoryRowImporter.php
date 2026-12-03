<?php

namespace App\Services\ImportExport\Importers;

use App\Models\Category;
use App\Models\CategoryTranslation;
use App\Models\ImportConfig;
use App\Services\ImportExport\Importers\Concerns\WritesLocalizedTranslation;
use App\Services\ImportExport\RowImportException;

class CategoryRowImporter implements RowImporterInterface
{
    use HasStaticColumnLabels;
    use WritesLocalizedTranslation;

    /**
     * Mirrors CategoryController::DISPLAY_TYPES — kept as its own copy here
     * rather than a shared constant since that one is `private` to the
     * controller and this importer has no other dependency on it, same as
     * how ProductRowImporter hardcodes its own `type` enum inline.
     */
    private const DISPLAY_TYPES = ['default', 'products', 'subcategories', 'both'];

    /**
     * The tree is exactly หมวดหมู่ (depth 0) > หมวดหมู่ย่อย (1) > กลุ่มสินค้า (2)
     * — one import type covers all three, the level comes from parent_code.
     * Anything deeper would be a row no master page (or product picker) shows.
     */
    public const MAX_DEPTH = 2;

    /** depth → key under lang/{locale}/import.php 'levels' */
    public const LEVEL_KEYS = ['category', 'subcategory', 'product_group'];

    /**
     * `level` is informational only (filled by the exporter / sample so the
     * file reads as หมวดหมู่ / หมวดหมู่ย่อย / กลุ่มสินค้า) — never read here;
     * the level always follows from parent_code.
     */
    public function columns(): array
    {
        return ['code', 'name', 'slug', 'description', 'parent_code', 'level', 'display_type', 'thumbnail', 'is_active'];
    }

    public function requiredColumns(): array
    {
        return ['code', 'name'];
    }

    public function importRow(array $row, ImportConfig $config): array
    {
        $code = trim((string) ($row['code'] ?? ''));
        if ($code === '' || !preg_match('/^[a-z][a-z0-9_]*$/', $code)) {
            throw new RowImportException("Invalid or missing code '{$code}' (lowercase letters, numbers, underscores; must start with a letter)");
        }

        if ($config->action === 'delete') {
            $category = Category::where('code', $code)->first();
            if (!$category) {
                throw new RowImportException("Category with code '{$code}' not found");
            }
            $category->delete();
            return [];
        }

        $parentCode = trim((string) ($row['parent_code'] ?? ''));
        $parent = null;
        if ($parentCode !== '') {
            $parent = Category::where('code', $parentCode)->first();
            if (!$parent) {
                throw new RowImportException("Unknown parent_code '{$parentCode}'");
            }
        }

        $existing = Category::where('code', $code)->first();
        $this->assertFitsTree($code, $existing, $parent);

        $name = trim((string) ($row['name'] ?? ''));
        if ($name === '') {
            throw new RowImportException('name is required');
        }

        $displayType = strtolower(trim((string) ($row['display_type'] ?? '')));
        if ($displayType !== '' && !in_array($displayType, self::DISPLAY_TYPES, true)) {
            throw new RowImportException("display_type must be one of: ".implode(', ', self::DISPLAY_TYPES));
        }

        // Same "1/true/yes" acceptance ProductRowImporter uses for its own
        // `enabled` column — defaults to active (matching the `is_active`
        // column's own DB default) when the row leaves it blank.
        $isActiveRaw = strtolower(trim((string) ($row['is_active'] ?? '1')));
        $isActive = in_array($isActiveRaw, ['1', 'true', 'yes'], true);

        $slug = trim((string) ($row['slug'] ?? ''));
        // A plain CSV/XLSX row can't carry an image file — this only
        // accepts an already-hosted URL (same as importFromWoocommerce()'s
        // thumbnail_url), not a local upload. Left blank keeps whatever
        // thumbnail (if any) the category already has, same "don't wipe
        // what a file input can't resupply" reasoning the create/edit forms
        // use for their own thumbnail upload.
        $thumbnail = trim((string) ($row['thumbnail'] ?? ''));

        $rawName = $this->resolveRawColumnValue($existing?->getRawOriginal('name'), $name, $config->source_locale);

        $category = Category::updateOrCreate(
            ['code' => $code],
            [
                'name' => $rawName,
                'slug' => $slug !== '' ? $slug : null,
                'description' => ($row['description'] ?? '') !== '' ? $row['description'] : null,
                'parent_id' => $parent?->id,
                'display_type' => $displayType !== '' ? $displayType : 'default',
                'thumbnail' => $thumbnail !== '' ? $thumbnail : ($existing->thumbnail ?? null),
                'is_active' => $isActive,
            ]
        );

        $this->writeLocalizedTranslation(
            CategoryTranslation::class,
            'category_id',
            $category->id,
            $name,
            $config->source_locale,
            (bool) $config->ai_translate,
        );

        return [];
    }

    /** 0 = หมวดหมู่, 1 = หมวดหมู่ย่อย, 2 = กลุ่มสินค้า. */
    public static function depthOf(Category $category): int
    {
        $depth = 0;
        $seen = [$category->id => true];
        $parentId = $category->parent_id;
        while ($parentId !== null) {
            if (isset($seen[$parentId]) || $depth > 10) {
                break; // corrupt cycle — don't loop forever
            }
            $seen[$parentId] = true;
            $depth++;
            $parentId = Category::whereKey($parentId)->value('parent_id');
        }

        return $depth;
    }

    /**
     * Row would sit at depth(parent) + 1; if it's an existing category being
     * moved, its own children/grandchildren move with it — the deepest of
     * them must still be within MAX_DEPTH. Also refuses parenting a category
     * under itself or one of its own descendants.
     */
    private function assertFitsTree(string $code, ?Category $existing, ?Category $parent): void
    {
        $depth = $parent ? self::depthOf($parent) + 1 : 0;

        if ($existing && $parent) {
            $cursor = $parent;
            for ($i = 0; $cursor && $i <= 10; $i++) {
                if ($cursor->id === $existing->id) {
                    throw new RowImportException(__("parent_code ':parent' is ':code' itself or one of its own subcategories / product groups", ['parent' => $parent->code, 'code' => $code]));
                }
                $cursor = $cursor->parent_id ? Category::find($cursor->parent_id) : null;
            }
        }

        if ($parent && $depth > self::MAX_DEPTH) {
            throw new RowImportException(__("parent_code ':parent' is a Product Group — a Product Group can't have children (Category > Subcategory > Product Group, 3 levels at most)", ['parent' => $parent->code]));
        }

        if ($existing) {
            $height = 0;
            $ids = [$existing->id];
            while ($height <= self::MAX_DEPTH && ($ids = Category::whereIn('parent_id', $ids)->pluck('id')->all()) !== []) {
                $height++;
            }
            if ($depth + $height > self::MAX_DEPTH) {
                throw new RowImportException(__("Moving ':code' under ':parent' would push its subcategories / product groups past 3 levels (Category > Subcategory > Product Group)", ['code' => $code, 'parent' => $parent?->code ?? '-']));
            }
        }
    }
}
