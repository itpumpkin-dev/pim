<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AttributeFamily;
use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "รายการตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" — the attribute families made for one product group each
 * (attribute_families.product_group_id, set by AttributeFamilyBulkGenerator). Its create page posts to
 * AttributeFamilyController::bulkGenerate (product group picker: productGroupsForBulkGenerate); edit /
 * delete go to the attribute family's own routes.
 */
class ProductGroupFamilyController extends Controller
{
    private const PER_PAGE = [10, 15, 25, 50];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));
        $categoryId = $request->integer('category') ?: null;
        $subcategoryId = $request->integer('subcategory') ?: null;
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, self::PER_PAGE, true)) {
            $perPage = 15;
        }

        $families = AttributeFamily::query()
            ->select('attribute_families.*')
            ->join('categories as grp', 'grp.id', '=', 'attribute_families.product_group_id')
            ->leftJoin('categories as sub', 'sub.id', '=', 'grp.parent_id')
            ->leftJoin('categories as root', 'root.id', '=', 'sub.parent_id')
            ->when($categoryId, fn ($q, $id) => $q->where('root.id', $id))
            ->when($subcategoryId, fn ($q, $id) => $q->where('sub.id', $id))
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where(fn ($qq) => $qq->where('attribute_families.code', 'ilike', $like)
                    ->orWhere('attribute_families.name', 'ilike', $like)
                    ->orWhereExists(fn ($tq) => $tq->from('attribute_family_translations as aft')
                        ->whereColumn('aft.attribute_family_id', 'attribute_families.id')
                        ->where('aft.label', 'ilike', $like))
                    ->orWhere('grp.code', 'ilike', $like)
                    ->orWhere('grp.name', 'ilike', $like));
            })
            ->with(['productGroup:id,code,name,parent_id', 'productGroup.parent:id,name,parent_id', 'productGroup.parent.parent:id,name'])
            ->orderBy('root.code')
            ->orderBy('sub.code')
            ->orderBy('grp.code')
            ->orderBy('attribute_families.code')
            ->paginate($perPage)
            ->withQueryString();

        $familyIds = $families->getCollection()->pluck('id')->all();
        $attributeCounts = DB::table('family_attributes')
            ->whereIn('family_id', $familyIds)
            ->select('family_id', DB::raw('count(distinct attribute_id) as total'))
            ->groupBy('family_id')
            ->pluck('total', 'family_id');
        // is the family still bound to the group it was made for (the family bindings page can remove it)
        $bound = DB::table('category_attribute_family')
            ->whereIn('family_id', $familyIds)
            ->get(['family_id', 'category_id'])
            ->map(fn ($row) => $row->family_id.':'.$row->category_id)
            ->flip();

        $families->getCollection()->transform(fn (AttributeFamily $family) => [
            'id' => $family->id,
            'code' => $family->code,
            'name' => $family->name,
            'group_id' => $family->productGroup?->id,
            'group_code' => $family->productGroup?->code,
            'group_name' => $family->productGroup?->name,
            'subcategory_name' => $family->productGroup?->parent?->name,
            'category_name' => $family->productGroup?->parent?->parent?->name,
            'attributes_count' => (int) ($attributeCounts[$family->id] ?? 0),
            'bound' => $bound->has($family->id.':'.$family->product_group_id),
        ]);

        return Inertia::render('catalog/product-group-families/index', [
            'families' => $families,
            'categories' => Category::whereNull('parent_id')->orderBy('code')->get(['id', 'name'])
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name]),
            'subcategories' => Category::whereNotNull('parent_id')
                ->whereHas('parent', fn ($q) => $q->whereNull('parent_id'))
                ->orderBy('code')
                ->get(['id', 'name', 'parent_id'])
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name, 'parent_id' => $c->parent_id]),
            'filters' => [
                'search' => $search,
                'category' => $categoryId ?? '',
                'subcategory' => $subcategoryId ?? '',
            ],
        ]);
    }

    /** the create page: name pattern + template, then the product groups to make a family for */
    public function create(): Response
    {
        return Inertia::render('catalog/product-group-families/create', [
            'templateFamilies' => AttributeFamily::select('id', 'code', 'name')->orderBy('name')->get()
                ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name])
                ->values()
                ->all(),
        ]);
    }
}
