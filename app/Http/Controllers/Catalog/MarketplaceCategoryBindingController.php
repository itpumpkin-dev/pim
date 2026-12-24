<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\LazadaCategory;
use App\Models\ShopeeCategory;
use App\Models\TikTokCategory;
use App\Models\User;
use App\Models\WooCommerceCategory;
use App\Services\Marketplace\CategoryAttributeSync;
use App\Services\Marketplace\CategorySuggestions;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ผูกหมวดหมู่สินค้า: every PIM product group (กลุ่มสินค้า — the leaf level of the categories tree,
 * see ProductGroupController) with the category it goes up with on each marketplace
 * (categories.{platform}_category_id, the same columns the product group's edit page sets), and
 * a dialog binding one group to one platform's leaf category.
 *
 * แก้ไขล่าสุดเมื่อ / โดย is the latest change of those columns (the Auditable "updated" log of the
 * group that carries one of them), whichever page made it.
 */
class MarketplaceCategoryBindingController extends Controller
{
    /** the platforms of the table, with their category column and tree */
    public const PLATFORMS = [
        'lazada' => ['label' => 'Lazada', 'column' => 'lazada_category_id', 'model' => LazadaCategory::class, 'relation' => 'lazadaCategory'],
        'shopee' => ['label' => 'Shopee', 'column' => 'shopee_category_id', 'model' => ShopeeCategory::class, 'relation' => 'shopeeCategory'],
        'tiktok' => ['label' => 'TikTok', 'column' => 'tiktok_category_id', 'model' => TikTokCategory::class, 'relation' => 'tiktokCategory'],
        // the primary site's column (WooCommerceSiteMappings keeps the other sites' apart)
        'woocommerce' => ['label' => 'WooCommerce', 'column' => 'woocommerce_category_id', 'model' => WooCommerceCategory::class, 'relation' => 'woocommerceCategory'],
    ];

    public const MAPPED = 'mapped';

    public const UNMAPPED = 'unmapped';

    /** who made the latest change (users as mapper) */
    private const MAPPER_NAME = "coalesce(nullif(trim(concat_ws(' ', mapper.first_name, mapper.last_name)), ''), mapper.username)";

    public function index(Request $request): Response
    {
        $perPage = (int) $request->input('per_page', 50);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 50;
        }

        $mappedFilter = fn (string $column) => function ($query, string $value) use ($column) {
            match ($value) {
                self::MAPPED, TableColumn::FILLED => $query->whereNotNull("categories.{$column}"),
                self::UNMAPPED, TableColumn::EMPTY => $query->whereNull("categories.{$column}"),
                default => null,
            };
        };
        $userName = self::MAPPER_NAME;

        $table = TableQuery::make($request, [
            'name' => TableColumn::text('categories.name')->orTranslation(),
            'code' => TableColumn::text('categories.code'),
            'category' => TableColumn::text('root.name'),
            'subcategory' => TableColumn::text('sub.name'),
            ...collect(self::PLATFORMS)->mapWithKeys(fn (array $p, string $key) => [
                // แมพแล้ว first when sorted ascending
                $key => TableColumn::option("categories.{$p['column']}")
                    ->filterUsing($mappedFilter($p['column']))
                    ->sortBy(DB::raw("(categories.{$p['column']} is null)")),
            ])->all(),
            'updated_at' => TableColumn::date('last_change.created_at'),
            'updated_by' => TableColumn::text(DB::raw($userName)),
        ]);

        $search = trim((string) $request->input('search', ''));
        $groups = $this->rowsQuery()
            ->when($search !== '', fn ($q) => $q->where(fn ($qq) => $qq
                ->where('categories.code', 'ilike', "%{$search}%")
                ->orWhere('categories.name', 'ilike', "%{$search}%")
                ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"))))
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('root.name')->orderBy('sub.name')->orderBy('categories.name')))
            ->paginate($perPage)
            ->withQueryString();

        $groups->getCollection()->transform(fn (Category $group) => $this->row($group));

        $user = $request->user();

        return Inertia::render('catalog/marketplace/category-binding', [
            'groups' => $groups,
            'platforms' => collect(self::PLATFORMS)->map(fn (array $p, string $key) => [
                'value' => $key,
                'label' => $p['label'],
                'can_edit' => $this->mayEdit($user, $key),
            ])->values(),
            'filters' => ['search' => $search, 'per_page' => $perPage, ...$table->props()],
        ]);
    }

    /**
     * binds the product group to a leaf category of the platform, or clears it (null) — a new
     * Lazada / Shopee / TikTok category then has its attributes fetched (attributes_sync; a failed
     * fetch leaves the binding saved)
     */
    public function update(Request $request, Category $category, CategoryAttributeSync $attributeSync): JsonResponse
    {
        $validated = $request->validate([
            'platform' => ['required', 'string', 'in:'.implode(',', array_keys(self::PLATFORMS))],
            'platform_category_id' => ['nullable', 'integer'],
        ]);
        $platform = $validated['platform'];
        abort_unless($this->mayEdit($request->user(), $platform), 403);
        abort_unless($this->groupsQuery()->where('categories.id', $category->id)->exists(), 404);

        $config = self::PLATFORMS[$platform];
        $newId = isset($validated['platform_category_id']) ? (int) $validated['platform_category_id'] : null;
        if ($newId !== null && ! $config['model']::whereKey($newId)->where('is_leaf', true)->exists()) {
            return response()->json(['message' => 'เลือกหมวดหมู่ย่อยสุดของ '.$config['label'].' เท่านั้น'], 422);
        }

        $oldId = $category->{$config['column']} !== null ? (int) $category->{$config['column']} : null;
        $sync = null;
        if ($oldId !== $newId) {
            // the Auditable "updated" log of this change is what แก้ไขล่าสุด reads
            $category->update([$config['column'] => $newId, 'updated_by' => $request->user()?->id]);
            AuditLog::record("{$platform}_category_mapped", $category, [$config['column'] => $oldId], [$config['column'] => $newId]);
            Category::bumpTreeCacheVersion();
            if ($newId !== null && CategoryAttributeSync::supports($platform)) {
                $sync = $attributeSync->sync($platform, $newId, $request->user());
            }
        }

        $group = $this->rowsQuery()
            ->where('categories.id', $category->id)
            ->firstOrFail();

        return response()->json(['group' => $this->row($group), 'attributes_sync' => $sync]);
    }

    /** ดึงแอตทริบิวต์ of one platform category again (the dialogs' ดึงอีกครั้ง) */
    public function syncAttributes(Request $request, string $platform, CategoryAttributeSync $attributeSync): JsonResponse
    {
        abort_unless(CategoryAttributeSync::supports($platform), 404);
        $validated = $request->validate(['platform_category_id' => ['required', 'integer']]);
        abort_unless(self::PLATFORMS[$platform]['model']::whereKey($validated['platform_category_id'])->exists(), 404);

        $result = $attributeSync->sync($platform, (int) $validated['platform_category_id'], $request->user());

        return response()->json($result, $result['ok'] ? 200 : 422);
    }

    /** แนะนำหมวดหมู่: the platform's suggestions for a few of the group's products, most agreed first */
    public function suggestions(Request $request, Category $category, string $platform, CategorySuggestions $suggestions): JsonResponse
    {
        abort_unless(CategorySuggestions::supports($platform), 404);
        abort_unless($this->mayEdit($request->user(), $platform), 403);
        abort_unless($this->groupsQuery()->where('categories.id', $category->id)->exists(), 404);

        $result = $suggestions->forGroup($platform, $category);

        return response()->json($result, $result['data'] === [] && $result['answered'] === 0 ? 422 : 200);
    }

    public function mayEdit(?User $user, string $platform): bool
    {
        return (bool) $user?->hasPermission("marketplace_{$platform}", "edit_category_mapping_{$platform}");
    }

    /** the product groups: exactly depth 3 (a root → a subcategory → the group) */
    private function groupsQuery(): EloquentBuilder
    {
        return Category::query()
            ->select('categories.*', 'root.name as category_name', 'sub.name as subcategory_name')
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id');
    }

    /** the rows of the table: the groups with their bound categories and the latest change */
    private function rowsQuery(): EloquentBuilder
    {
        return $this->groupsQuery()
            ->addSelect(['last_change.created_at as mapping_updated_at', DB::raw(self::MAPPER_NAME.' as mapping_updated_by')])
            ->leftJoinLateral($this->lastChange(), 'last_change')
            ->leftJoin('users as mapper', 'mapper.id', '=', 'last_change.user_id')
            ->with(collect(self::PLATFORMS)->map(fn (array $p) => "{$p['relation']}:id,name")->values()->all())
            ->withCount('products');
    }

    /** the group's latest change of a platform category column */
    private function lastChange(): Builder
    {
        $keys = collect(self::PLATFORMS)->pluck('column')->map(fn (string $c) => "'{$c}'")->implode(',');

        return DB::table('audit_logs')
            ->select('created_at', 'user_id')
            ->where('auditable_type', (new Category)->getMorphClass())
            ->whereColumn('auditable_id', 'categories.id')
            ->where('event', 'updated')
            ->whereRaw("jsonb_exists_any(new_values::jsonb, array[{$keys}])")
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(1);
    }

    /** @return array<string, mixed> */
    private function row(Category $group): array
    {
        return [
            'id' => $group->id,
            'code' => $group->code,
            'name' => $group->name,
            'category' => $group->category_name,
            'subcategory' => $group->subcategory_name,
            'products_count' => (int) $group->products_count,
            'is_active' => (bool) $group->is_active,
            // per platform: the bound category (id / name), null when not bound
            'bindings' => collect(self::PLATFORMS)->map(function (array $p) use ($group) {
                $id = $group->{$p['column']};

                return $id ? ['id' => (int) $id, 'name' => $group->{$p['relation']}?->name] : null;
            })->all(),
            'updated_at' => $group->mapping_updated_at ? Carbon::parse($group->mapping_updated_at)->toIso8601String() : null,
            'updated_by' => $group->mapping_updated_by,
        ];
    }
}
