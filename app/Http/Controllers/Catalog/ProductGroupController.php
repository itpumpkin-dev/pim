<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Concerns\HasVersionHistory;
use App\Http\Controllers\Controller;
use App\Models\AttributeFamily;
use App\Models\AuditLog;
use App\Models\BusinessType;
use App\Models\Category;
use App\Models\CategoryTranslation;
use App\Models\Locale;
use App\Rules\UniqueCategoryCode;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\CategoryCodeRenamer;
use App\Services\Catalog\ProductGroupFamilyBinder;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\WooCommerce\WooCommerceSiteContext;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use App\Support\TranslationTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Product Groups (กลุ่มสินค้า) are the leaf level of the shared `categories`
 * tree: a category whose parent is a subcategory, whose parent is a root.
 * They get their own admin page (Category + Subcategory pickers instead of a
 * free tree parent) but are plain `categories` rows, so products, the
 * storefront and imports keep working with no extra mapping. Everything here
 * mirrors CategoryController's translation / auto-translate / thumbnail
 * handling.
 */
class ProductGroupController extends Controller
{
    use HasVersionHistory;

    public function index(Request $request): Response
    {
        $search = $request->input('search');
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        // the column header filters and sort (TableQuery)
        $table = TableQuery::make($request, [
            'code' => TableColumn::text('categories.code'),
            'name' => TableColumn::text('categories.name')->orTranslation(),
            'category' => TableColumn::text('root.name'),
            'subcategory' => TableColumn::text('sub.name'),
            'products_count' => TableColumn::sortOnly(),
            'status' => TableColumn::boolean('categories.is_active'),
        ]);

        // The joins to `sub` then `root` (a real root — parent_id null)
        // constrain rows to exactly depth 3, and give us the columns to sort
        // by category → subcategory → name.
        $query = Category::query()
            ->select('categories.*')
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->with(['parent:id,name,parent_id', 'parent.parent:id,name'])
            ->withCount('products')
            ->when($search, function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('categories.code', 'ilike', "%{$search}%")
                        ->orWhere('categories.name', 'ilike', "%{$search}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"));
                });
            })
            ->when($request->integer('category') ?: null, fn ($q, $id) => $q->where('root.id', $id))
            ->when($request->integer('subcategory') ?: null, fn ($q, $id) => $q->where('sub.id', $id))
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('root.name')->orderBy('sub.name')->orderBy('categories.name')));

        // Marketplace-mapping filter (moved here from the Categories page —
        // mapping is done per product group now). Values: a platform name,
        // 'mapped' (any), 'unmapped' (none).
        $platformColumns = [
            'lazada' => 'categories.lazada_category_id',
            'shopee' => 'categories.shopee_category_id',
            'tiktok' => 'categories.tiktok_category_id',
            'woocommerce' => 'categories.woocommerce_category_id',
        ];
        $platform = $request->input('platform');
        $query->when($platform, function ($q) use ($platform, $platformColumns) {
            if ($platform === 'unmapped') {
                foreach ($platformColumns as $col) {
                    $q->whereNull($col);
                }
            } elseif ($platform === 'mapped') {
                $q->where(function ($qq) use ($platformColumns) {
                    foreach ($platformColumns as $col) {
                        $qq->orWhereNotNull($col);
                    }
                });
            } elseif (isset($platformColumns[$platform])) {
                $q->whereNotNull($platformColumns[$platform]);
            }
        });

        $groups = $query->paginate($perPage)->withQueryString();

        $groups->getCollection()->transform(function (Category $group) {
            $group->thumbnail_url = AttributeValueFormatter::resolveStorageUrl($group->thumbnail);
            $group->subcategory_name = $group->parent?->name;
            $group->category_name = $group->parent?->parent?->name;
            // Marketplace category mapping now lives at this (product group)
            // level — surface which platforms each row is mapped to.
            $group->mapped_platforms = collect([
                'lazada' => $group->lazada_category_id,
                'shopee' => $group->shopee_category_id,
                'tiktok' => $group->tiktok_category_id,
                'woocommerce' => $group->woocommerce_category_id,
            ])->filter()->keys()->values()->all();

            return $group;
        });

        return Inertia::render('catalog/product-groups/index', [
            'groups' => $groups,
            'categories' => Category::whereNull('parent_id')->orderBy('name')->get(['id', 'name']),
            'filters' => [
                'search' => $request->input('search', ''),
                'category' => $request->integer('category') ?: '',
                'subcategory' => $request->integer('subcategory') ?: '',
                'platform' => $platform ?? '',
                ...$table->props(),
            ],
        ]);
    }

    public function create(Request $request): Response
    {
        return Inertia::render('catalog/product-groups/create', [
            'categories' => Category::whereNull('parent_id')->orderBy('name')->get(['id', 'name']),
            'subcategories' => $this->subcategoryOptions(),
            'businessTypes' => BusinessType::orderBy('name')->get(['id', 'name']),
            'defaultCategoryId' => $request->integer('category') ?: null,
            'defaultSubcategoryId' => $request->integer('subcategory') ?: null,
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayload($request);
        $this->assertSubcategoryUnderCategory($validated['subcategory_id'], $validated['category_id']);

        $translations = $validated['translations'] ?? [];
        $typedCode = trim((string) ($validated['code'] ?? ''));
        $thumbnailPath = $request->hasFile('thumbnail')
            ? $request->file('thumbnail')->store('category-thumbnails', 'public')
            : null;

        $attributes = fn (string $code) => [
            'code' => $code,
            'name' => $this->resolveName($translations, $validated['name'] ?? null, $code),
            'parent_id' => $validated['subcategory_id'],
            'business_type_id' => $validated['business_type_id'] ?? null,
            'thumbnail' => $thumbnailPath,
            'description' => $validated['description'] ?? null,
            'is_active' => $request->boolean('is_active', true),
            'is_ai_translate' => $request->boolean('is_ai_translate'),
            ...$this->marketplaceMapping($validated),
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ];

        $group = $typedCode !== ''
            ? Category::create($attributes($typedCode))
            : CodeGenerator::createWithRetry('categories', 'group', fn ($code) => Category::create($attributes($code)));

        $this->syncTranslations($group, $translations);
        $this->autoTranslate($group, $translations);

        $newTranslations = $this->currentTranslations($group);
        if (! empty($newTranslations)) {
            AuditLog::record('labels_set', $group, null, $newTranslations);
        }

        Category::bumpTreeCacheVersion();

        return to_route('catalog.productGroups.index')->with('success', 'Product group created successfully.');
    }

    public function edit(Category $category): Response
    {
        abort_unless($this->isProductGroup($category), 404);

        $category->load([
            'lazadaCategory:id,name,parent_id',
            'shopeeCategory:id,name,name_th,parent_id',
            'tiktokCategory:id,name,name_th,parent_id',
            'woocommerceCategory:id,name,parent_id',
            'attributeFamilies',
        ]);

        $translations = $this->currentTranslations($category);
        $activeLocaleId = Locale::idForCode(app()->getLocale());
        if ($activeLocaleId && trim((string) ($translations[$activeLocaleId] ?? '')) === '') {
            $rawName = trim((string) $category->getRawOriginal('name'));
            if ($rawName !== '') {
                $translations[$activeLocaleId] = $rawName;
            }
        }

        return Inertia::render('catalog/product-groups/edit', [
            'group' => [
                'id' => $category->id,
                'code' => $category->code,
                'description' => $category->description,
                'is_active' => (bool) $category->is_active,
                'is_ai_translate' => (bool) $category->is_ai_translate,
                'subcategory_id' => $category->parent_id,
                'category_id' => $category->parent?->parent_id,
                'business_type_id' => $category->business_type_id,
                'lazada_category_id' => $category->lazada_category_id,
                'lazada_category' => $category->lazadaCategory,
                'shopee_category_id' => $category->shopee_category_id,
                'shopee_category' => $category->shopeeCategory,
                'tiktok_category_id' => $category->tiktok_category_id,
                'tiktok_category' => $category->tiktokCategory,
                'woocommerce_category_id' => $category->woocommerce_category_id,
                'woocommerce_category' => $category->woocommerceCategory,
                // เรียงตาม sort_order มาแล้วจาก Category::attributeFamilies() —
                // ตัวแรกในลิสต์นี้คือตระกูล "เริ่มต้น" ของกลุ่มสินค้านี้
                'attribute_families' => $category->attributeFamilies->map(fn (AttributeFamily $f) => [
                    'id' => $f->id,
                    'name' => $f->name,
                ])->values(),
            ],
            'thumbnailUrl' => AttributeValueFormatter::resolveStorageUrl($category->thumbnail),
            'translations' => $translations,
            'categories' => Category::whereNull('parent_id')->orderBy('name')->get(['id', 'name']),
            'subcategories' => $this->subcategoryOptions(),
            'businessTypes' => BusinessType::orderBy('name')->get(['id', 'name']),
            // id/code/name only — the models would also carry every locale's translations (~1.2 MB)
            'availableFamilies' => AttributeFamily::orderBy('name')->get(['id', 'code', 'name'])
                ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name]),
            'canViewHistory' => auth()->user()?->hasPermission('product_groups', 'view_history') ?? false,
            'canEditCode' => CodeRenameGuard::canEdit('product_groups', $category->code, CategoryCodeRenamer::lockedCodes()),
            'codeLocked' => CodeRenameGuard::isLocked($category->code, CategoryCodeRenamer::lockedCodes()),
        ]);
    }

    public function update(Request $request, Category $category): RedirectResponse
    {
        abort_unless($this->isProductGroup($category), 404);

        $newCode = app(CategoryCodeRenamer::class)->resolve($request, $category, 'product_groups');

        $validated = $this->validatePayload($request, $category);
        $this->assertSubcategoryUnderCategory($validated['subcategory_id'], $validated['category_id']);

        $translations = $validated['translations'] ?? [];
        $oldTranslations = $this->currentTranslations($category);
        $thumbnailPath = $request->hasFile('thumbnail')
            ? $request->file('thumbnail')->store('category-thumbnails', 'public')
            : $category->thumbnail;

        // rename + update together: CategoryCodeRenamer re-prefixes the subtree and
        // rewrites the mirrored option / product value copies of the old code
        DB::transaction(function () use ($category, $newCode, $translations, $validated, $thumbnailPath, $request) {
            if ($newCode !== null) {
                app(CategoryCodeRenamer::class)->rename($category, $newCode);
            }

            $category->update([
                'code' => $newCode ?? $category->code,
                'name' => $this->resolveName($translations, $validated['name'] ?? null, $newCode ?? $category->code),
                'parent_id' => $validated['subcategory_id'],
                'business_type_id' => $validated['business_type_id'] ?? null,
                'thumbnail' => $thumbnailPath,
                'description' => $validated['description'] ?? null,
                'is_active' => $request->boolean('is_active', true),
                'is_ai_translate' => $request->boolean('is_ai_translate'),
                ...$this->marketplaceMapping($validated),
                'updated_by' => $request->user()?->id,
            ]);
        });

        $this->syncTranslations($category, $translations);
        $this->autoTranslate($category, $translations);
        $this->syncAttributeFamilies($category, $validated['family_ids'] ?? []);

        $newTranslations = $this->currentTranslations($category);
        if ($oldTranslations !== $newTranslations) {
            AuditLog::record('labels_updated', $category, $oldTranslations, $newTranslations);
        }

        Category::bumpTreeCacheVersion();

        return to_route('catalog.productGroups.index')->with('success', 'Product group updated successfully.');
    }

    /**
     * เก็บลำดับที่ user จัดไว้ในหน้าแก้ไข (ลาก/กดปุ่มเลื่อนบน-ล่าง) ลง sort_order
     * ตรงๆ — ตัวแรกในลิสต์ (sort_order = 0) คือตระกูล "เริ่มต้น" ของกลุ่มสินค้านี้
     * ที่ ProductController::attributeFamiliesForCategory() จะหยิบไปเดา family_id
     * เริ่มต้นให้ตอนสร้างสินค้าใหม่ ส่วนตอนแก้ไขสินค้าที่มีอยู่แล้ว
     * effectiveFamilyIds() จะเอา "ทุก" ตัวในลิสต์นี้ไปรวมกัน ไม่ใช่แค่ตัวแรก
     *
     * @param  array<int, int>  $familyIds
     */
    private function syncAttributeFamilies(Category $category, array $familyIds): void
    {
        // shared with the "family bindings by product group" page (logs the ordered list)
        app(ProductGroupFamilyBinder::class)->sync($category, $familyIds);
    }

    public function destroy(Category $category): RedirectResponse
    {
        abort_unless($this->isProductGroup($category), 404);

        $category->delete();
        Category::bumpTreeCacheVersion();

        return to_route('catalog.productGroups.index')->with('success', 'Product group deleted successfully.');
    }

    public function history(Category $category): JsonResponse
    {
        abort_unless($this->isProductGroup($category), 404);

        return response()->json(['history' => $this->versionHistoryFor($category)]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?Category $category = null): array
    {
        $rules = [
            'name' => ['nullable', 'string', 'max:255'],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string'],
            'thumbnail' => ['nullable', 'image', 'max:4096'],
            'is_ai_translate' => ['boolean'],
            'is_active' => ['boolean'],
            'category_id' => ['required', Rule::exists('categories', 'id')->whereNull('parent_id')],
            'subcategory_id' => ['required', Rule::exists('categories', 'id')->whereNotNull('parent_id')],
            'business_type_id' => ['nullable', 'exists:business_types,id'],
            'family_ids' => ['nullable', 'array'],
            'family_ids.*' => ['integer', 'distinct', 'exists:attribute_families,id'],
            'lazada_category_id' => ['nullable', 'exists:lazada_categories,id'],
            'shopee_category_id' => ['nullable', 'exists:shopee_categories,id'],
            'tiktok_category_id' => ['nullable', 'exists:tiktok_categories,id'],
            'woocommerce_category_id' => ['nullable', Rule::exists('woocommerce_categories', 'id')->where('woocommerce_site_id', WooCommerceSiteContext::current()->primaryId() ?? 0)], // primary site's column
        ];

        // `code` is accepted only when creating — it is fixed afterwards.
        if (! $category) {
            $rules['code'] = ['nullable', 'string', 'max:100', new UniqueCategoryCode];
        }

        return $request->validate($rules);
    }

    /**
     * The four nullable marketplace-category FK columns, pulled from a
     * validated payload — mapping happens at the product-group level.
     *
     * @param  array<string, mixed>  $validated
     * @return array<string, int|null>
     */
    private function marketplaceMapping(array $validated): array
    {
        return [
            'lazada_category_id' => $validated['lazada_category_id'] ?? null,
            'shopee_category_id' => $validated['shopee_category_id'] ?? null,
            'tiktok_category_id' => $validated['tiktok_category_id'] ?? null,
            'woocommerce_category_id' => $validated['woocommerce_category_id'] ?? null,
        ];
    }

    private function assertSubcategoryUnderCategory(int $subcategoryId, int $categoryId): void
    {
        $ok = Category::where('id', $subcategoryId)->where('parent_id', $categoryId)->exists();

        abort_unless($ok, 422, 'The selected subcategory does not belong to the selected category.');
    }

    private function isProductGroup(Category $category): bool
    {
        if ($category->parent_id === null) {
            return false;
        }

        // parent must be a subcategory whose own parent is a real root.
        return Category::where('id', $category->parent_id)
            ->whereHas('parent', fn ($q) => $q->whereNull('parent_id'))
            ->exists();
    }

    /**
     * All level-2 categories (id, name, parent_id) for the dependent
     * Category → Subcategory dropdown on the form.
     */
    private function subcategoryOptions()
    {
        return Category::whereNotNull('parent_id')
            ->whereHas('parent', fn ($q) => $q->whereNull('parent_id'))
            ->orderBy('name')
            ->get(['id', 'name', 'parent_id']);
    }

    private function currentTranslations(Category $category): array
    {
        return $category->translations()->get()
            ->mapWithKeys(fn (CategoryTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();
    }

    private function resolveName(array $translations, ?string $name, ?string $code = null): string
    {
        $defaultLocaleId = Locale::where('code', config('app.locale'))->value('id');

        if ($defaultLocaleId !== null && ! empty(trim((string) ($translations[$defaultLocaleId] ?? '')))) {
            return trim($translations[$defaultLocaleId]);
        }

        $firstNonEmpty = collect($translations)->first(fn ($label) => is_string($label) && trim($label) !== '');
        if ($firstNonEmpty !== null) {
            return trim($firstNonEmpty);
        }

        return $name ?? ($code !== null ? ucfirst($code) : 'Product Group');
    }

    private function syncTranslations(Category $category, array $translations): void
    {
        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';

            if ($label === '') {
                CategoryTranslation::where('category_id', $category->id)
                    ->where('locale_id', $localeId)
                    ->delete();

                continue;
            }

            CategoryTranslation::updateOrCreate(
                ['category_id' => $category->id, 'locale_id' => $localeId],
                ['label' => $label]
            );
        }
    }

    private function autoTranslate(Category $category, array $translations): void
    {
        if (! $category->is_ai_translate) {
            return;
        }

        [$sourceLocaleId, $sourceLabel] = $this->resolveAutoTranslateSource($translations);

        if ($sourceLocaleId === null || $sourceLabel === '') {
            return;
        }

        TranslationTracking::dispatchLabels(
            CategoryTranslation::class,
            'category_id',
            $category->id,
            $sourceLocaleId,
            $sourceLabel,
            'product_groups',
            $category->code,
            auth()->id(),
        );
    }

    /**
     * @param  array<int|string, mixed>  $translations
     * @return array{0: int|null, 1: string}
     */
    private function resolveAutoTranslateSource(array $translations): array
    {
        $defaultLocaleId = Locale::idForCode(config('app.locale'));
        $defaultLabel = trim((string) ($translations[$defaultLocaleId] ?? ''));

        if ($defaultLocaleId !== null && $defaultLabel !== '') {
            return [$defaultLocaleId, $defaultLabel];
        }

        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';
            if ($label !== '') {
                return [(int) $localeId, $label];
            }
        }

        return [null, ''];
    }
}
