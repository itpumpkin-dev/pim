<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AttributeFamily;
use App\Models\Category;
use App\Services\Catalog\ProductGroupFamilyBinder;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ตั้งค่าผูกตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" — หนึ่งรายการ = หนึ่งกลุ่มสินค้ากับตระกูล
 * แอตทริบิวต์ที่ผูกไว้ตามลำดับ (category_attribute_family) ลำดับมีผลกับหน้าแก้ไข
 * สินค้า: ส่วนของตระกูลแสดงตามลำดับนี้ และตัวแรกคือตระกูลเริ่มต้นตอนสร้างสินค้าใหม่
 * (ดู ProductGroupFamilyBinder) — เป็นข้อมูลชุดเดียวกับส่วน "ตระกูลแอตทริบิวต์" ในหน้า
 * แก้ไขกลุ่มสินค้า แค่จัดการรวมไว้ที่เดียว
 */
class FamilyBindingController extends Controller
{
    private const PER_PAGE = [10, 15, 25, 50];

    /** bound = has at least one family (the default), unbound = has none yet, all = every product group */
    private const STATUSES = ['bound', 'unbound', 'all'];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));
        $categoryId = $request->integer('category') ?: null;
        $subcategoryId = $request->integer('subcategory') ?: null;
        $familyId = $request->integer('family') ?: null;
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, self::PER_PAGE, true)) {
            $perPage = 15;
        }

        $status = (string) $request->input('status', 'bound');
        if (! in_array($status, self::STATUSES, true)) {
            $status = 'bound';
        }

        // the column header filters and sort (TableQuery)
        $boundFamily = fn (string $match) => fn ($q, string $value) => $value === TableColumn::EMPTY || $value === TableColumn::FILLED
            ? $q->{$value === TableColumn::EMPTY ? 'whereNotExists' : 'whereExists'}(fn ($e) => $e->from('category_attribute_family as cf')
                ->whereColumn('cf.category_id', 'categories.id'))
            : $q->whereExists(fn ($e) => $e->from('category_attribute_family as cf')
                ->join('attribute_families as f', 'f.id', '=', 'cf.family_id')
                ->whereColumn('cf.category_id', 'categories.id')
                ->where(fn ($w) => $match === 'code'
                    ? $w->where('f.code', 'ilike', '%'.TableQuery::escapeLike($value).'%')
                    : $w->where('f.name', 'ilike', '%'.TableQuery::escapeLike($value).'%')
                        ->orWhereExists(fn ($t) => $t->from('attribute_family_translations as ft')
                            ->whereColumn('ft.attribute_family_id', 'f.id')
                            ->where('ft.label', 'ilike', '%'.TableQuery::escapeLike($value).'%'))));
        $table = TableQuery::make($request, [
            'code' => TableColumn::text('categories.code'),
            'group' => TableColumn::text('categories.name')->orTranslation(),
            'families' => TableColumn::text()->filterUsing($boundFamily('name'))->sortBy(false),
            'family_codes' => TableColumn::text()->filterUsing($boundFamily('code'))->sortBy(false),
            'products_count' => TableColumn::sortOnly(),
        ]);

        // product groups under the category / subcategory / search / column filters, before the binding status
        $base = $this->productGroupQuery()
            ->when($categoryId, fn ($q, $id) => $q->where('root.id', $id))
            ->when($subcategoryId, fn ($q, $id) => $q->where('sub.id', $id))
            ->when($search !== '', function ($q) use ($search) {
                $like = "%{$search}%";
                $q->where(function ($qq) use ($like) {
                    $qq->where('categories.code', 'ilike', $like)
                        ->orWhere('categories.name', 'ilike', $like)
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', $like))
                        // ...or one of its bound families
                        ->orWhereExists(fn ($eq) => $eq->from('category_attribute_family as caf2')
                            ->join('attribute_families as af', 'af.id', '=', 'caf2.family_id')
                            ->whereColumn('caf2.category_id', 'categories.id')
                            ->where(fn ($fq) => $fq->where('af.code', 'ilike', $like)
                                ->orWhere('af.name', 'ilike', $like)
                                ->orWhereExists(fn ($tq) => $tq->from('attribute_family_translations as aft')
                                    ->whereColumn('aft.attribute_family_id', 'af.id')
                                    ->where('aft.label', 'ilike', $like))));
                });
            });
        $table->filter($base);

        $hasBinding = fn ($q) => $q->from('category_attribute_family as caf')
            ->whereColumn('caf.category_id', 'categories.id')
            ->when($familyId, fn ($qq, $id) => $qq->where('caf.family_id', $id));
        $counts = [
            'bound' => (clone $base)->whereExists($hasBinding)->count(),
            // the family filter doesn't apply to groups with nothing bound
            'unbound' => (clone $base)->whereNotExists(fn ($q) => $q->from('category_attribute_family as caf')
                ->whereColumn('caf.category_id', 'categories.id'))->count(),
        ];
        // with a family chosen, "all" lists only the groups that have it (= bound)
        $counts['all'] = $familyId ? $counts['bound'] : $counts['bound'] + $counts['unbound'];

        $groups = $base
            ->when($status === 'bound', fn ($q) => $q->whereExists($hasBinding))
            ->when($status === 'unbound', fn ($q) => $q->whereNotExists(fn ($qq) => $qq->from('category_attribute_family as caf')
                ->whereColumn('caf.category_id', 'categories.id')))
            ->when($status === 'all' && $familyId, fn ($q) => $q->whereExists($hasBinding))
            ->with(['parent:id,name,parent_id', 'parent.parent:id,name'])
            ->withCount('products')
            ->tap(fn ($q) => $table->sort($q) || $q->orderBy('root.code')->orderBy('sub.code')->orderBy('categories.code'))
            ->paginate($perPage)
            ->withQueryString();

        $familiesByGroup = $this->boundFamilies($groups->getCollection()->pluck('id')->all());

        $groups->getCollection()->transform(fn (Category $group) => [
            'id' => $group->id,
            'code' => $group->code,
            'name' => $group->name,
            'subcategory_name' => $group->parent?->name,
            'category_name' => $group->parent?->parent?->name,
            'products_count' => (int) $group->products_count,
            'families' => $familiesByGroup->get($group->id, []),
        ]);

        return Inertia::render('catalog/family-bindings/index', [
            'bindings' => $groups,
            'categories' => Category::whereNull('parent_id')->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name]),
            'subcategories' => $this->subcategoryOptions(),
            'families' => $this->familyOptions(),
            'statusCounts' => $counts,
            'filters' => [
                'status' => $status,
                'search' => $search,
                'category' => $categoryId ?? '',
                'subcategory' => $subcategoryId ?? '',
                'family' => $familyId ?? '',
                ...$table->props(),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('catalog/family-bindings/form', [
            'group' => null,
            'groupOptions' => $this->groupOptions(),
            'families' => $this->familyOptions(),
            'preselectedGroupId' => $request->integer('group') ?: null,
        ]);
    }

    /**
     * สร้าง = บันทึกชุดตระกูลของกลุ่มที่เลือก ถ้ากลุ่มนั้นผูกไว้แล้ว ฟอร์มโหลดชุดเดิมมาให้แก้ต่อ
     * (ดู groupOptions()) จึงเป็นการแทนที่ชุดเดิมด้วยลำดับใหม่ ไม่ใช่สร้างซ้ำ
     */
    public function store(Request $request, ProductGroupFamilyBinder $binder): RedirectResponse
    {
        $validated = $this->validatePayload($request, true);
        $group = Category::findOrFail($validated['group_id']);
        abort_unless($this->isProductGroup($group), 422);

        $binder->sync($group, $validated['family_ids']);

        return to_route('catalog.familyBindings.index')->with('success', 'Attribute families bound to the product group.');
    }

    public function edit(Category $category): Response
    {
        abort_unless($this->isProductGroup($category), 404);
        $category->loadMissing(['parent:id,name,parent_id', 'parent.parent:id,name']);

        return Inertia::render('catalog/family-bindings/form', [
            'group' => [
                'id' => $category->id,
                'code' => $category->code,
                'name' => $category->name,
                'path' => $this->pathOf($category),
                'family_ids' => $category->attributeFamilies()->pluck('attribute_families.id')->map(fn ($id) => (int) $id)->all(),
            ],
            'groupOptions' => [],
            'families' => $this->familyOptions(),
            'preselectedGroupId' => null,
        ]);
    }

    public function update(Request $request, Category $category, ProductGroupFamilyBinder $binder): RedirectResponse
    {
        abort_unless($this->isProductGroup($category), 404);
        $validated = $this->validatePayload($request, false);

        $binder->sync($category, $validated['family_ids']);

        return to_route('catalog.familyBindings.index')->with('success', 'Attribute family binding updated.');
    }

    /** ลบรายการ = ถอดตระกูลทั้งหมดออกจากกลุ่มสินค้านี้ (กลุ่มสินค้าเองไม่ถูกลบ) */
    public function destroy(Category $category, ProductGroupFamilyBinder $binder): RedirectResponse
    {
        abort_unless($this->isProductGroup($category), 404);

        $binder->sync($category, []);

        return to_route('catalog.familyBindings.index')->with('success', 'Attribute family binding removed.');
    }

    /** @return array{group_id?: int, family_ids: array<int, int>} */
    private function validatePayload(Request $request, bool $withGroup): array
    {
        return $request->validate([
            ...($withGroup ? ['group_id' => ['required', 'integer', 'exists:categories,id']] : []),
            'family_ids' => ['required', 'array', 'min:1'],
            'family_ids.*' => ['integer', 'distinct', 'exists:attribute_families,id'],
        ]);
    }

    /** product groups = depth-3 categories (root → subcategory → group) */
    private function productGroupQuery(): Builder
    {
        return Category::query()
            ->select('categories.*')
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id');
    }

    private function isProductGroup(Category $category): bool
    {
        return $this->productGroupQuery()->where('categories.id', $category->id)->exists();
    }

    /**
     * ตระกูลที่ผูกของแต่ละกลุ่ม เรียงตาม sort_order
     *
     * @param  array<int, int>  $groupIds
     * @return Collection<int, array<int, array{id: int, code: string, name: string}>>
     */
    private function boundFamilies(array $groupIds): Collection
    {
        if ($groupIds === []) {
            return collect();
        }

        $pivot = DB::table('category_attribute_family')
            ->whereIn('category_id', $groupIds)
            ->orderBy('sort_order')
            ->orderBy('family_id')
            ->get(['category_id', 'family_id']);
        $families = AttributeFamily::whereIn('id', $pivot->pluck('family_id')->unique())->get()->keyBy('id');

        return $pivot->groupBy('category_id')->map(fn (Collection $rows) => $rows
            ->map(fn ($row) => $families->get($row->family_id))
            ->filter()
            ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name])
            ->values()
            ->all());
    }

    /** every product group for the create picker, with the families it already has (in order) */
    private function groupOptions(): array
    {
        $groups = $this->productGroupQuery()
            ->with(['parent:id,name,parent_id', 'parent.parent:id,name'])
            ->orderBy('root.code')
            ->orderBy('sub.code')
            ->orderBy('categories.code')
            ->get();

        $bound = DB::table('category_attribute_family')
            ->whereIn('category_id', $groups->pluck('id'))
            ->orderBy('sort_order')
            ->orderBy('family_id')
            ->get(['category_id', 'family_id'])
            ->groupBy('category_id');

        return $groups->map(fn (Category $g) => [
            'id' => $g->id,
            'code' => $g->code,
            'name' => $g->name,
            'path' => $this->pathOf($g),
            'family_ids' => $bound->get($g->id, collect())->pluck('family_id')->map(fn ($id) => (int) $id)->values()->all(),
        ])->values()->all();
    }

    private function pathOf(Category $group): string
    {
        return collect([$group->parent?->parent?->name, $group->parent?->name])->filter()->implode(' › ');
    }

    private function familyOptions(): array
    {
        return AttributeFamily::orderBy('code')->get()
            ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name])
            ->values()
            ->all();
    }

    private function subcategoryOptions(): array
    {
        return Category::whereNotNull('parent_id')
            ->whereHas('parent', fn ($q) => $q->whereNull('parent_id'))
            ->orderBy('code')
            ->get(['id', 'code', 'name', 'parent_id'])
            ->map(fn (Category $c) => ['id' => $c->id, 'name' => $c->name, 'parent_id' => $c->parent_id])
            ->values()
            ->all();
    }
}
