<?php

namespace App\Http\Controllers\ImportExport;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeOption;
use App\Models\Category;
use App\Services\ImportExport\ImportExportRegistry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The product import's "เคล็ดลับ" pages (like Shopee's mass-upload tips): the codes a product
 * file is filled with, read-only —
 *  - the category tree: the codes of pcatname / psubcatname / productgroupname
 *  - brands: the codes of the pbrand column
 *  - a product group's select / multiselect attributes and their option codes
 * Under import_configs (list) so import-only roles, without the catalog pages, can open them.
 */
class ImportReferenceController extends Controller
{
    /** the brand column of a product file — the Brands master page's attribute (BrandController) */
    private const BRAND_ATTRIBUTE = 'pbrand';

    public function categories(): Response
    {
        return Inertia::render('import-export/imports/reference/categories', [
            'rows' => $this->categoryPaths(leavesOnly: false),
        ]);
    }

    public function brands(): Response
    {
        $attribute = Attribute::where('code', self::BRAND_ATTRIBUTE)->first();
        $brands = $attribute
            ? AttributeOption::where('attribute_id', $attribute->id)->where('is_active', true)->with('translations')
                ->orderBy('sort_order')->orderBy('code')->get()
                ->map(fn (AttributeOption $option) => ['code' => $option->code, 'name' => $option->admin_label])
                ->sortBy(fn ($brand) => mb_strtolower((string) $brand['name']))->values()->all()
            : [];

        return Inertia::render('import-export/imports/reference/brands', [
            'column' => self::BRAND_ATTRIBUTE,
            'brands' => $brands,
        ]);
    }

    /**
     * A product group's (leaf category's) select / multiselect columns and their option codes —
     * only the columns this user may import (ProductRowImporter's per-attribute permissions).
     */
    public function options(Request $request): Response
    {
        $groups = collect($this->categoryPaths(leavesOnly: true))->map(fn ($row) => [
            'id' => $row['id'],
            'label' => collect($row['levels'])->pluck('name')->implode(' > '),
            'code' => end($row['levels'])['code'],
        ])->values()->all();

        $categoryId = $request->integer('category') ?: null;
        $rows = [];
        if ($categoryId !== null && collect($groups)->contains('id', $categoryId)) {
            $familyCodes = AttributeFamily::whereIn('id', DB::table('category_attribute_family')->where('category_id', $categoryId)->select('family_id'))
                ->pluck('code')->all();
            if ($familyCodes !== []) {
                $importer = ImportExportRegistry::importer('products', $request->user(), null, implode(',', $familyCodes));
                $labels = $importer->columnLabels();
                $attributes = Attribute::whereIn('code', $importer->columns())->whereIn('type', ['select', 'multiselect'])
                    ->with(['options' => fn ($q) => $q->where('is_active', true)->with('translations')->orderBy('sort_order')->orderBy('code')])
                    ->get()->sortBy(fn (Attribute $attribute) => mb_strtolower($labels[$attribute->code] ?? $attribute->code));
                foreach ($attributes as $attribute) {
                    foreach ($attribute->options as $option) {
                        $rows[] = [
                            'attribute' => $labels[$attribute->code] ?? $attribute->code,
                            'column' => $attribute->code,
                            'multiple' => $attribute->type === 'multiselect',
                            'option' => $option->admin_label,
                            'code' => $option->code,
                        ];
                    }
                }
            }
        }

        return Inertia::render('import-export/imports/reference/options', [
            'groups' => $groups,
            'category' => $categoryId,
            'rows' => $rows,
        ]);
    }

    /**
     * Every category as its root-to-node path, in tree order (Category::treeArray(), cached, in
     * the current locale).
     *
     * @return list<array{id: int, levels: list<array{code: string, name: string}>}>
     */
    private function categoryPaths(bool $leavesOnly): array
    {
        $rows = [];
        $walk = function ($nodes, array $ancestors) use (&$walk, &$rows, $leavesOnly) {
            foreach ($nodes as $node) {
                $levels = [...$ancestors, ['code' => (string) $node['code'], 'name' => (string) $node['name']]];
                $children = collect($node['children'] ?? []);
                if (! $leavesOnly || $children->isEmpty()) {
                    $rows[] = ['id' => (int) $node['id'], 'levels' => $levels];
                }
                $walk($children, $levels);
            }
        };
        $walk(Category::treeArray(), []);

        return $rows;
    }
}
