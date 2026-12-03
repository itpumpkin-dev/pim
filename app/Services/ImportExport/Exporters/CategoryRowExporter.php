<?php

namespace App\Services\ImportExport\Exporters;

use App\Models\Category;
use App\Models\ExportConfig;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\ImportExport\Importers\CategoryRowImporter;

class CategoryRowExporter implements RowExporterInterface
{
    public function columns(): array
    {
        return ['code', 'name', 'slug', 'description', 'parent_code', 'level', 'display_type', 'thumbnail', 'is_active'];
    }

    public function rows(ExportConfig $config): \Generator
    {
        // lazyById (not cursor) so the parent chain is really eager-loaded
        foreach (Category::with('parent.parent.parent')->lazyById(500) as $category) {
            yield [
                'code' => $category->code,
                'name' => $category->name,
                'slug' => $category->slug ?? '',
                'description' => $category->description ?? '',
                'parent_code' => $category->parent?->code ?? '',
                'level' => self::levelLabel($category),
                'display_type' => $category->display_type,
                // Resolved to a real, usable URL (same as CategoryRowImporter
                // expects on read) rather than the raw local storage path —
                // see AttributeValueFormatter::resolveStorageUrl()'s
                // already-absolute-URL passthrough for imported thumbnails.
                'thumbnail' => AttributeValueFormatter::resolveStorageUrl($category->thumbnail) ?? '',
                'is_active' => $category->is_active ? '1' : '0',
            ];
        }
    }

    /** หมวดหมู่ / หมวดหมู่ย่อย / กลุ่มสินค้า from the eager-loaded parent chain. */
    private static function levelLabel(Category $category): string
    {
        $depth = 0;
        for ($node = $category->parent; $node !== null && $depth < 3; $node = $node->parent) {
            $depth++;
        }
        $key = CategoryRowImporter::LEVEL_KEYS[$depth] ?? null;

        return $key ? __("import.levels.{$key}") : (string) ($depth + 1);
    }
}
