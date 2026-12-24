<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AttributeFamily;
use App\Models\Category;
use App\Services\ImportExport\SpreadsheetWriter;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

        $table = $this->tableQuery($request);
        $families = $this->listQuery($search, $categoryId, $subcategoryId, $table)
            ->paginate($perPage)
            ->withQueryString();

        $families->setCollection($this->rows($families->getCollection()));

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
                ...$table->props(),
            ],
        ]);
    }

    /**
     * The list as an Excel / CSV file: every row the list's search and category / subcategory
     * filters show (all pages), in the list's order.
     */
    public function export(Request $request): BinaryFileResponse
    {
        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['xlsx', 'csv'])],
            'locale' => ['nullable', 'string', Rule::exists('locales', 'code')->where('enabled', true)],
        ]);
        $format = $validated['format'] ?? 'xlsx';
        // the headers and yes / no in the language the page is shown in
        if (! empty($validated['locale'])) {
            app()->setLocale($validated['locale']);
        }

        $query = $this->listQuery(
            trim((string) $request->input('search', '')),
            $request->integer('category') ?: null,
            $request->integer('subcategory') ?: null,
            $this->tableQuery($request),
        );
        $columns = ['category_name', 'subcategory_name', 'group_code', 'group_name', 'code', 'name', 'attributes_count', 'bound'];
        $headers = [__('Category'), __('Subcategory'), __('Product group code'), __('Product group'), __('Attribute family code'), __('Attribute family'), __('Attribute count'), __('Bound to its product group')];

        $rows = (function () use ($query) {
            foreach ($query->lazy(500)->chunk(500) as $chunk) {
                foreach ($this->rows($chunk->collect()->values()) as $row) {
                    $row['bound'] = $row['bound'] ? __('Yes') : __('No');

                    yield $row;
                }
            }
        })();

        $path = sys_get_temp_dir().'/product_group_families_'.Str::uuid().'.'.$format;
        SpreadsheetWriter::write($path, $format, $columns, $rows, ',', $headers);

        return response()
            ->download($path, 'product_group_families_'.now()->format('Ymd_His').'.'.$format)
            ->deleteFileAfterSend(true);
    }

    /** the list's column header filters and sort */
    private function tableQuery(Request $request): TableQuery
    {
        return TableQuery::make($request, [
            'code' => TableColumn::text('attribute_families.code'),
            'name' => TableColumn::text('attribute_families.name')->orTranslation(),
            'group' => TableColumn::text(DB::raw("concat_ws(' ', grp.name, grp.code)"))->sortBy('grp.name'),
            'bound' => TableColumn::boolean(DB::raw('exists (select 1 from category_attribute_family as caf'
                .' where caf.family_id = attribute_families.id and caf.category_id = attribute_families.product_group_id)')),
            'attributes_count' => TableColumn::sortOnly(DB::raw('(select count(distinct fa.attribute_id) from family_attributes as fa where fa.family_id = attribute_families.id)')),
        ]);
    }

    /** the families made for a product group, with the list's search / filters, in the list's order */
    private function listQuery(string $search, ?int $categoryId, ?int $subcategoryId, TableQuery $table): Builder
    {
        $query = AttributeFamily::query()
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
            ->with(['productGroup:id,code,name,parent_id', 'productGroup.parent:id,name,parent_id', 'productGroup.parent.parent:id,name']);
        $table->filter($query);
        if (! $table->sort($query)) {
            $query->orderBy('root.code')
                ->orderBy('sub.code')
                ->orderBy('grp.code')
                ->orderBy('attribute_families.code');
        }

        // a stable order for paging / chunking (codes may repeat across groups)
        return $query->orderBy('attribute_families.id');
    }

    /**
     * A page (or chunk) of families as the list's rows.
     *
     * @param  Collection<int, AttributeFamily>  $families
     * @return Collection<int, array<string, mixed>>
     */
    private function rows(Collection $families): Collection
    {
        $familyIds = $families->pluck('id')->all();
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

        return $families->map(fn (AttributeFamily $family) => [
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
