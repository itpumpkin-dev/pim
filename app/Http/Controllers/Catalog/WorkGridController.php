<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeGroup;
use App\Models\AttributeOption;
use App\Models\Category;
use App\Models\Locale;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\ProductValue;
use App\Models\Role;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WorkGridRole;
use App\Models\WorkGridView;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\EcommercePush;
use App\Services\Catalog\LocaleFallback;
use App\Services\Catalog\WorkGridColumnQuery;
use App\Services\Catalog\WorkGridCompletions;
use App\Services\Catalog\WorkGridListings;
use App\Services\Catalog\WorkGridPermissionLog;
use App\Services\Catalog\WorkGridService;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use App\Services\Marketplace\Listings\PushProblemTranslator;
use App\Services\SessionInvalidator;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ตารางงานแผนก" (/catalog/work-grids): Lark-Base-like grid views over the products — one tab per
 * grid, each showing its own attribute columns (Customize Field), reached by role
 * (Advanced permissions), with a work status per product (WorkGridService). Columns a user's role can't view
 * (AttributeAccessPolicy) are left out of what they see.
 *
 * An E-Commerce grid lists marketplace listings whose binding to PIM is complete, one row each,
 * with its work status per listing (WorkGridListings).
 */
class WorkGridController extends Controller
{
    private const PER_PAGE = [25, 50, 100];

    private const STATUS_FILTERS = ['all', 'not_started', 'in_progress', 'done'];

    /** a grid's columns at most — room for every attribute of a whole catalog (Customize Field "add all") */
    private const MAX_COLUMNS = 2000;

    /** attribute columns a user sees of a grid until they pick others with the column filter */
    public const DEFAULT_SHOWN = 20;

    private const PLATFORM_LABEL = ['lazada' => 'Lazada', 'shopee' => 'Shopee', 'tiktok' => 'TikTok', 'woocommerce' => 'WooCommerce'];

    private const PLATFORMS = ['lazada', 'shopee', 'tiktok', 'woocommerce'];

    public function __construct(private WorkGridService $grids, private AttributeAccessPolicy $access, private WorkGridListings $listings, private WorkGridColumnQuery $columnQuery) {}

    public function index(Request $request): Response
    {
        $user = $request->user();
        $views = $this->grids->visibleTo($user);
        $current = $views->firstWhere('id', $request->integer('view')) ?? $views->first();

        $search = trim((string) $request->input('search', ''));
        $status = in_array($request->input('status'), self::STATUS_FILTERS, true) ? $request->input('status') : 'all';
        $perPage = in_array($request->integer('per_page'), self::PER_PAGE, true) ? $request->integer('per_page') : 25;
        $platform = in_array($request->input('platform'), self::PLATFORMS, true) ? $request->input('platform') : null;
        $shopId = $request->integer('shop') ?: null;

        $access = $current ? $current->getAttribute('access') : 'none';
        $manages = $access === 'manage';
        // E-Commerce grid: pushing / creating on a store needs the grid at Edit or up, besides the platform's push permission
        $writes = WorkGridService::LEVELS[$access] >= WorkGridService::LEVELS['edit'];

        // Advanced permissions: every grid, custom roles
        $canPermissions = $this->grids->managesAll($user) || $views->contains(fn (WorkGridView $v) => $v->getAttribute('access') === 'manage');
        // the attribute lists the Customize Field / Advanced permissions dialogs pick from
        $pickLists = $manages || $canPermissions;

        $props = [
            'views' => $views->map(fn (WorkGridView $v) => ['id' => $v->id, 'name' => $v->name, 'is_ecommerce' => (bool) $v->is_ecommerce, 'access' => $v->getAttribute('access')])->values(),
            'current' => null,
            'rows' => null,
            'counts' => null,
            // columns / sort / dir: the column header filters and sorting (WorkGridColumnQuery), set below
            'filters' => ['search' => $search, 'status' => $status, 'per_page' => $perPage, 'platform' => $platform ?? 'all', 'shop' => $shopId, 'columns' => (object) [], 'sort' => null, 'dir' => 'asc'],
            // E-Commerce grid: rows per platform (searched, any status)
            'platformCounts' => null,
            // E-Commerce grid: the shops with rows on the platform picked (searched, any status)
            'shopOptions' => null,
            'can' => [
                'create' => $user->hasPermission('work_grids', 'create_work_grids'),
                // Can manage: Customize Field, rename this grid
                'edit' => $manages,
                'permissions' => $canPermissions,
                'delete' => $user->hasPermission('work_grids', 'delete_work_grids'),
                // drag the tabs into another order — one order for everyone
                'reorder' => $this->grids->managesAll($user),
                'setStatus' => $current ? $this->grids->canSetStatus($user, $current) : false,
                // the SKU opens the product page only for those who may edit products
                'openProduct' => $user->hasPermission('products', 'list_products') || $user->hasPermission('work_grids', 'view_products'),
                // E-Commerce grid: the "จัดการ" dialog (listing search's), and "ส่งอัปเดต"
                'manageListing' => $user->hasPermission('marketplace', 'list_marketplace'),
                'push' => $writes && collect(['lazada', 'shopee', 'woocommerce'])->contains(fn ($p) => $user->hasPermission("marketplace_{$p}", "push_products_{$p}")),
                // E-Commerce grid "สร้างสินค้า": a new product's draft on a shop (OnlineProductCreateController checks the shop)
                'createListing' => $writes && collect(['lazada', 'shopee', 'tiktok', 'woocommerce'])->contains(fn ($p) => $user->hasPermission("marketplace_{$p}", "push_products_{$p}")),
            ],
            // for the Customize Field / Advanced permissions dialogs: sent only when one opens (a
            // partial reload asks for them), not on every tab — together some 230 KB
            'attributeOptions' => Inertia::optional(fn () => $pickLists ? Attribute::orderBy('code')->get(['id', 'code', 'name', 'type'])
                ->map(fn (Attribute $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name ?: $a->code])->values() : []),
            // Customize Field by attribute family: the families, their groups fetched on pick (family())
            'attributeFamilies' => Inertia::optional(fn () => $pickLists ? AttributeFamily::cachedList()
                ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name ?: $f->code])->values() : []),
        ];

        if ($current) {
            $columnIds = $current->columnIds();
            $attributes = Attribute::whereIn('id', $columnIds)->get()->keyBy('id');
            $ordered = collect($columnIds)->map(fn ($id) => $attributes->get($id))->filter()->values();
            // the grid's field permissions for the user's roles, then the roles' Attribute Access
            $fieldAccess = $this->grids->fieldAccess($user, $current, $ordered->pluck('id')->all());
            $visible = $this->access->filterAttributes($user, $ordered->filter(fn (Attribute $a) => $fieldAccess[$a->id]['view']), 'view')->values();
            $editable = $this->access->filterAttributes($user, $visible, 'edit')->pluck('id')->flip();

            $shownIds = $this->shownColumnIds($user->id, $current, $visible->pluck('id')->all());
            $shownSet = array_flip($shownIds);
            $shownColumns = $visible->filter(fn (Attribute $a) => isset($shownSet[$a->id]))->values();

            // column header filters and sorting: the grid's own columns, and the attribute columns shown
            $filterable = $shownColumns->keyBy('id');
            $attrKeys = $filterable->keys()->map(fn ($id) => "attr_{$id}")->all();
            // the "ALL" grid: a column of each other grid's status, of the grids the user sees, and
            // their overall status. An E-Commerce grid's rows are listings: its status of a product
            // sums up the product's listings the user sees there (on the shops they can access)
            $statusGrids = $current->isAll()
                ? $views->filter(fn (WorkGridView $v) => $v->id !== $current->id)->values()
                : collect();
            $statusSqlOf = fn (WorkGridView $v, string $productId) => $v->is_ecommerce
                ? $this->grids->ecommerceStatusSql($v, $productId, $this->listings->completeListingIds($user))
                : $this->grids->statusSql($v, $productId);
            $fixedFilters = $current->is_ecommerce ? $this->listingFilters() : $this->productFilters($statusGrids, $statusSqlOf);
            $columnFilters = WorkGridColumnQuery::requested($request->input('f'), [...array_keys($fixedFilters), ...$attrKeys]);
            $narrow = $columnFilters === [] ? null
                : fn ($q) => $this->columnQuery->filter($q, $columnFilters, $filterable, $current->is_ecommerce ? 'l.product_id' : 'p.id', $fixedFilters);
            $sortKey = is_string($request->input('sort')) ? $request->input('sort') : null;
            $sortDir = $request->input('dir') === 'desc' ? 'desc' : 'asc';
            // sorted by a column: the rows as `r`, ordered by it, then the grid's own order. Whether the
            // key sorts is worked out here (on a query never run): the rows are only built when sent
            $sortProductId = $current->is_ecommerce ? 'r.product_id' : 'r.id';
            $sortApplied = $sortKey !== null && $this->sortBy(DB::query(), $sortKey, $sortDir, $filterable, $sortProductId, $current->is_ecommerce, $statusGrids, $statusSqlOf);
            $sorted = function ($query, array $then) use ($sortKey, $sortDir, $filterable, $current, $sortApplied, $sortProductId, $statusGrids, $statusSqlOf) {
                if ($sortApplied) {
                    $this->sortBy($query, $sortKey, $sortDir, $filterable, $sortProductId, $current->is_ecommerce, $statusGrids, $statusSqlOf);
                }
                foreach ($then as $column) {
                    $query->orderBy($column);
                }

                return $query;
            };

            if ($current->is_ecommerce) {
                // every row's worked-out status is done (WorkGridListings::readiness()); what a push needs only for the page's rows
                $statuses = null;
                $statusesOf = function () use (&$statuses, $user) {
                    return $statuses ??= array_fill_keys($this->listings->completeListingIds($user), ['status' => 'done']);
                };
                $rows = function () use ($current, $statusesOf, $search, $platform, $shopId, $narrow, $status, $sorted, $perPage, $shownColumns, $user) {
                    $query = DB::query()->fromSub($this->listings->rows($current, $statusesOf(), $search, $platform, $shopId, $narrow), 'r')->select('r.*');
                    if ($status !== 'all') {
                        $query->where('work_status', $status);
                    }
                    $page = $sorted($query, ['r.platform', 'r.sales_platform_shop_id', 'r.item_id', 'r.variant_id', 'r.id'])
                        ->paginate($perPage)->withQueryString();
                    $readiness = $this->listings->readiness($current, collect($page->items())->pluck('id')->map(fn ($id) => (int) $id)->all());

                    return $page->setCollection($this->listingPageRows(collect($page->items()), $current, $shownColumns, $readiness, $user));
                };
                $counts = fn () => $this->listings->counts($current, $statusesOf(), $search, $platform, $shopId, $narrow);
                $props['platformCounts'] = function () use ($current, $statusesOf, $search, $narrow) {
                    $byPlatform = $this->listings->platformCounts($current, $statusesOf(), $search, $narrow);

                    return collect(self::PLATFORMS)->mapWithKeys(fn ($p) => [$p => $byPlatform[$p] ?? 0])->put('all', array_sum($byPlatform))->all();
                };
                $props['shopOptions'] = fn () => $this->shopOptions($this->listings->shopCounts($current, $statusesOf(), $search, $platform, $narrow), $shopId, $user);
            } else {
                $rows = function () use ($current, $search, $narrow, $status, $sorted, $perPage, $shownColumns, $statusGrids, $user) {
                    $query = DB::query()->fromSub($this->grids->rows($current, $search, $narrow), 'r')->select('r.*');
                    if ($status !== 'all') {
                        $query->where('work_status', $status);
                    }
                    $page = $sorted($query, ['r.sku', 'r.id'])->paginate($perPage)->withQueryString();

                    $pageIds = collect($page->items())->pluck('id')->all();
                    // only the columns the user shows: a grid can have hundreds
                    $cells = $this->cells($pageIds, $shownColumns);
                    $history = $this->history($pageIds, $current);
                    // "CompleteOn": when each grid's status became done (shown while it is done)
                    $dates = app(WorkGridCompletions::class)->datesFor($statusGrids->pluck('id')->all(), $pageIds);
                    $gridStatuses = $statusGrids->mapWithKeys(fn (WorkGridView $v) => [$v->id => $v->is_ecommerce
                        ? $this->grids->ecommerceStatusesFor($v, $pageIds, $this->listings->completeListingIds($user))
                        : $this->grids->statusesFor($v, $pageIds)]);
                    $page->setCollection(collect($page->items())->map(fn ($row) => [
                        'id' => $row->id,
                        'sku' => $row->sku,
                        'product_status' => $row->status,
                        'name' => $cells['names'][$row->id] ?? null,
                        'image' => $cells['images'][$row->id] ?? null,
                        'filled' => (int) $row->filled,
                        'work_status' => $row->work_status,
                        'manual' => $row->manual_status !== null,
                        'cells' => (object) ($cells['values'][$row->id] ?? []),
                        // "ALL": each other grid's status of the product, by grid id
                        'grid_statuses' => (object) $gridStatuses->map(fn (array $byProduct) => $byProduct[$row->id] ?? null)->all(),
                        // "ALL": their overall status (overallStatusSql()'s rule)
                        'all_status' => $statusGrids->isEmpty() ? null
                            : WorkGridService::overallStatus($gridStatuses->map(fn (array $byProduct) => $byProduct[$row->id]['status'] ?? 'not_started')->all()),
                        ...$this->completedOn($row->id, $statusGrids, $gridStatuses, $dates),
                        ...$history($row),
                    ]));

                    return $page;
                };
                $counts = fn () => $this->grids->counts($current, $search, $narrow);
            }

            $props['filters']['columns'] = (object) $columnFilters;
            $props['filters']['sort'] = $sortApplied ? $sortKey : null;
            $props['filters']['dir'] = $sortDir;

            $props['current'] = [
                'id' => $current->id,
                'name' => $current->name,
                'is_ecommerce' => (bool) $current->is_ecommerce,
                'access' => $access,
                'column_ids' => $ordered->pluck('id')->values(),
                'columns' => $visible->map(fn (Attribute $a) => [
                    'id' => $a->id,
                    'code' => $a->code,
                    'name' => $a->name ?: $a->code,
                    'type' => $a->type,
                    // its header filter: text / option / boolean / presence (WorkGridColumnQuery), and whether it sorts
                    'filter' => WorkGridColumnQuery::filterType($a),
                    'sortable' => WorkGridColumnQuery::sortable($a),
                    // for editing in the grid: fill an empty value / change a filled one
                    'can_add' => $fieldAccess[$a->id]['add'] && $editable->has($a->id),
                    'can_edit' => $fieldAccess[$a->id]['edit'] && $editable->has($a->id),
                ])->values(),
                // the column filter: which of `columns` the page shows (and gets cells for)
                'shown_ids' => $shownIds,
                // "ALL": the other grids whose status it shows, in the tabs' order
                'status_grids' => $statusGrids->map(fn (WorkGridView $v) => ['id' => $v->id, 'name' => $v->name, 'is_ecommerce' => (bool) $v->is_ecommerce])->values(),
                'total_columns' => $ordered->count(),
                'hidden_columns' => $ordered->count() - $visible->count(),
            ];
            // built only when sent: a deferred request for the counts doesn't build the rows again
            $props['rows'] = $rows;
            // the status counts count every row (slow on a big grid): after the page shows
            $props['counts'] = Inertia::defer($counts);
        }

        return Inertia::render('catalog/work-grids/index', $props);
    }

    /**
     * The options of a select / multiselect column, for its header filter: fetched when the filter
     * opens (a grid can have hundreds of such columns). Only a column of the grid the user sees.
     */
    public function filterOptions(Request $request, WorkGridView $workGridView, Attribute $attribute): JsonResponse
    {
        $this->authorizeLevel($request, $workGridView, 'view');
        $user = $request->user();
        abort_unless(in_array($attribute->id, $workGridView->columnIds(), true), 404);
        $fieldAccess = $this->grids->fieldAccess($user, $workGridView, [$attribute->id]);
        abort_unless(($fieldAccess[$attribute->id]['view'] ?? false) && $this->access->filterAttributes($user, collect([$attribute]), 'view')->isNotEmpty(), 403);

        return response()->json(['options' => $this->columnQuery->options(collect([$attribute]))[$attribute->id] ?? []]);
    }

    /** Customize Field by product group: the product groups bound to attribute families, with those families. */
    public function productGroups(): JsonResponse
    {
        $bindings = DB::table('category_attribute_family')->orderBy('family_id')->get(['category_id', 'family_id'])->groupBy('category_id');

        return response()->json([
            'groups' => Category::whereIn('id', $bindings->keys())->orderBy('code')->get(['id', 'code', 'name'])
                ->map(fn (Category $c) => [
                    'id' => $c->id,
                    'code' => $c->code,
                    'name' => $c->name ?: $c->code,
                    'family_ids' => $bindings->get($c->id)->pluck('family_id')->map(fn ($id) => (int) $id)->unique()->values(),
                ])->values(),
        ]);
    }

    /**
     * Customize Field: the attribute groups of the families asked for (`ids`, many at once for
     * Select All), each with its attribute ids in the family's order.
     */
    public function familyGroups(Request $request): JsonResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:2000'],
            'ids.*' => ['integer'],
        ])['ids'];

        $rows = DB::table('family_attributes as fa')
            ->leftJoin('attribute_groups as g', 'g.id', '=', 'fa.attribute_group_id')
            ->whereIn('fa.family_id', $ids)
            ->orderBy('fa.family_id')
            ->orderByRaw('g.id is null')
            ->orderBy('g.code')
            ->orderBy('fa.sort_order')
            ->orderBy('fa.attribute_id')
            ->get(['fa.family_id', 'fa.attribute_id', 'fa.attribute_group_id']);
        $groups = AttributeGroup::whereIn('id', $rows->pluck('attribute_group_id')->filter()->unique())->get()->keyBy('id');
        $byFamily = $rows->groupBy('family_id');

        return response()->json([
            // every family asked for, an empty list for one with no attributes
            'families' => (object) collect($ids)->unique()->mapWithKeys(fn ($familyId) => [
                (int) $familyId => $byFamily->get($familyId, collect())->groupBy(fn ($r) => (int) $r->attribute_group_id)
                    ->map(fn ($items, $groupId) => [
                        'id' => $groupId ?: null,
                        'code' => $groups->get($groupId)?->code,
                        'name' => $groups->get($groupId)?->name ?: $groups->get($groupId)?->code,
                        'attribute_ids' => $items->pluck('attribute_id')->map(fn ($id) => (int) $id)->unique()->values(),
                    ])->values(),
            ])->all(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateView($request);
        $view = DB::transaction(function () use ($data, $request) {
            $view = WorkGridView::create([
                'name' => $data['name'],
                // what the rows are is fixed when the grid is made
                'is_ecommerce' => (bool) $request->boolean('is_ecommerce'),
                'columns' => $data['columns'] ?? [],
                'position' => (int) WorkGridView::max('position') + 1,
                'created_by' => $request->user()->id,
                'updated_by' => $request->user()->id,
            ]);
            // Advanced permissions › history
            app(WorkGridPermissionLog::class)->gridCreated($view);

            return $view;
        });

        return redirect()->route('catalog.workGrids.index', ['view' => $view->id])
            ->with('success', __("Grid ':name' created.", ['name' => $view->name]));
    }

    public function update(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        $this->authorizeLevel($request, $workGridView, 'manage');
        $data = $this->validateView($request);
        $oldName = $workGridView->name;
        $workGridView->update(['name' => $data['name'], 'updated_by' => $request->user()->id]);
        app(WorkGridPermissionLog::class)->gridRenamed($workGridView, $oldName);

        return back()->with('success', __("Grid ':name' saved.", ['name' => $workGridView->name]));
    }

    /** Customize Field: the grid's attribute columns, in order. */
    public function updateColumns(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        $this->authorizeLevel($request, $workGridView, 'manage');
        $data = $request->validate([
            'columns' => ['present', 'array', 'max:'.self::MAX_COLUMNS],
            'columns.*' => ['integer', 'distinct', 'exists:attributes,id'],
        ]);
        $old = $workGridView->columnIds();
        $workGridView->update(['columns' => array_values(array_map('intval', $data['columns'])), 'updated_by' => $request->user()->id]);
        // Advanced permissions › history
        app(WorkGridPermissionLog::class)->columns($workGridView, $old, $workGridView->columnIds());

        return back()->with('success', __("Grid ':name' saved.", ['name' => $workGridView->name]));
    }

    /** The column filter: the columns this user shows of a grid. */
    public function updateShownColumns(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        $this->authorizeLevel($request, $workGridView, 'view');
        $data = $request->validate([
            'columns' => ['present', 'array', 'max:'.self::MAX_COLUMNS],
            'columns.*' => ['integer', 'distinct'],
        ]);
        DB::table('work_grid_user_columns')->updateOrInsert(
            ['user_id' => $request->user()->id, 'work_grid_view_id' => $workGridView->id],
            ['attribute_ids' => json_encode(array_values(array_map('intval', $data['columns']))), 'created_at' => now(), 'updated_at' => now()],
        );

        return back();
    }

    /**
     * The columns a user shows of a grid, in the grid's order: what they picked (columns gone
     * since drop out), or the grid's first DEFAULT_SHOWN.
     *
     * @param  list<int>  $visibleIds  the grid's columns the user may see, in order
     * @return list<int>
     */
    private function shownColumnIds(int $userId, WorkGridView $view, array $visibleIds): array
    {
        $saved = DB::table('work_grid_user_columns')->where('user_id', $userId)->where('work_grid_view_id', $view->id)->value('attribute_ids');
        if ($saved === null) {
            return array_slice($visibleIds, 0, self::DEFAULT_SHOWN);
        }
        $picked = array_flip(array_map('intval', json_decode($saved, true) ?: []));

        return array_values(array_filter($visibleIds, fn ($id) => isset($picked[$id])));
    }

    /**
     * The tabs dragged into another order: the grids the user sees, in $ids' order, take the
     * places they had among every grid (one the user doesn't see keeps its own); the order is
     * everyone's, so only who manages every grid sets it.
     */
    public function reorder(Request $request): RedirectResponse
    {
        abort_unless($this->grids->managesAll($request->user()), 403);
        $data = $request->validate([
            'ids' => ['required', 'array', 'max:200'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        DB::transaction(function () use ($data, $request) {
            $all = WorkGridView::orderBy('position')->orderBy('id')->lockForUpdate()->pluck('id')->map(fn ($id) => (int) $id)->all();
            $seen = $this->grids->visibleTo($request->user())->pluck('id')->map(fn ($id) => (int) $id)->all();
            // only grids the user sees, and all of them: a list of others or of some only is no order
            $moved = array_values(array_map('intval', $data['ids']));
            abort_unless(count($moved) === count($seen) && array_diff($moved, $seen) === [], 422, 'The tabs changed meanwhile: reload the page.');

            $slots = array_keys(array_filter($all, fn (int $id) => in_array($id, $seen, true)));
            foreach ($slots as $i => $slot) {
                $all[$slot] = $moved[$i];
            }
            foreach ($all as $position => $id) {
                WorkGridView::whereKey($id)->where('position', '!=', $position + 1)->update(['position' => $position + 1]);
            }
        });

        return back();
    }

    public function destroy(WorkGridView $workGridView): RedirectResponse
    {
        $name = $workGridView->name;
        // custom role members' menu comes from their levels on the grids (products: view / edit):
        // whoever it changes for signs in again, as after saving Advanced permissions
        $members = DB::table('work_grid_role_user')->distinct()->pluck('user_id')->map(fn ($id) => (int) $id);
        $before = $members->mapWithKeys(fn ($id) => [$id => WorkGridService::customPermissionsFor($id)]);
        // and the users of system roles narrowed to this grid (it may have been their only one)
        $scoped = Role::whereIn('id', DB::table('work_grid_role_scope_views')->where('work_grid_view_id', $workGridView->id)->pluck('role_id'))
            ->get()->flatMap(fn (Role $r) => SessionInvalidator::roleUserIds($r));
        DB::transaction(function () use ($workGridView) {
            app(WorkGridPermissionLog::class)->gridDeleted($workGridView);
            $workGridView->delete();
        });
        $changed = $members->filter(fn ($id) => WorkGridService::customPermissionsFor($id) !== $before[$id])
            ->merge($scoped)->map(fn ($id) => (int) $id)->unique();
        if ($changed->isNotEmpty()) {
            SessionInvalidator::usersExceptCurrentActor($changed->values());
        }

        return redirect()->route('catalog.workGrids.index')->with('success', __("Grid ':name' deleted.", ['name' => $name]));
    }

    /** Sets a product's status by hand, or `auto` to go back to the worked-out one. */
    public function setStatus(Request $request, WorkGridView $workGridView): RedirectResponse
    {
        abort_unless($this->grids->canSetStatus($request->user(), $workGridView), 403);
        if ($workGridView->is_ecommerce) {
            return $this->setListingStatus($request, $workGridView);
        }
        $data = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'status' => ['required', Rule::in(['auto', ...WorkGridView::STATUSES])],
        ]);

        if ($data['status'] === 'auto') {
            DB::table('work_grid_statuses')->where('work_grid_view_id', $workGridView->id)->where('product_id', $data['product_id'])->delete();
        } else {
            DB::table('work_grid_statuses')->updateOrInsert(
                ['work_grid_view_id' => $workGridView->id, 'product_id' => $data['product_id']],
                ['status' => $data['status'], 'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()],
            );
        }
        // its "CompleteOn" at once, not at the next scheduled record
        app(WorkGridCompletions::class)->record($workGridView, [(int) $data['product_id']]);

        return back();
    }

    /** setStatus() of an E-Commerce grid: per listing, one of the grid's rows. */
    /**
     * E-Commerce grid › "ส่งอัปเดต": queues a push of each listing's PIM product, as an update of
     * the listing that is there, stock and status left as they are (EcommercePush). Per listing:
     * the queued job, or why not.
     */
    public function push(Request $request, WorkGridView $workGridView): JsonResponse
    {
        $user = $request->user();
        // the grid at Edit or up (a View-only user sees it, doesn't push from it)
        abort_unless($workGridView->is_ecommerce && $this->grids->allows($user, $workGridView, 'edit'), 403);
        $data = $request->validate([
            'listing_ids' => ['required', 'array', 'min:1', 'max:'.EcommercePush::MAX_LISTINGS],
            'listing_ids.*' => ['integer', 'distinct'],
        ]);
        $ids = array_map('intval', $data['listing_ids']);
        $complete = $this->listings->completeListingIds($user);
        abort_unless(array_diff($ids, $complete) === [], 403);

        $readiness = $this->listings->readiness($workGridView, $ids);
        $results = app(EcommercePush::class)->push($user, $ids, $readiness);

        return response()->json([
            'results' => $results,
            'queued' => count(array_filter($results, fn ($r) => $r['job_id'] !== null)),
        ]);
    }

    /** E-Commerce grid: the pushes the page is waiting for (polled) */
    public function pushJobs(Request $request, WorkGridView $workGridView): JsonResponse
    {
        abort_unless($workGridView->is_ecommerce, 403);
        $ids = collect((array) $request->input('ids', []))->map(fn ($id) => (int) $id)->filter()->take(EcommercePush::MAX_LISTINGS)->all();
        $jobs = ProductMarketplaceSyncJob::whereIn('id', $ids)->where('user_id', $request->user()->id)->get(['id', 'status', 'message', 'updated_at']);

        return response()->json(['jobs' => $jobs->map(fn ($j) => $this->pushJob($j))->keyBy('id')]);
    }

    /**
     * The last push from the E-Commerce grid of each listing.
     *
     * @param  list<int>  $listingIds
     * @param  list<int>  $productIds  their products
     * @return array<int, array<string, mixed>>
     */
    private function lastListingPushes(array $listingIds, array $productIds): array
    {
        if ($listingIds === [] || $productIds === []) {
            return [];
        }

        // by product first (pmsj_product_shop_index), then the listing the push was for
        return ProductMarketplaceSyncJob::whereIn('product_id', $productIds)
            ->whereNotNull('options')
            ->whereIn(DB::raw("(options->>'listing_id')::bigint"), $listingIds)
            ->orderByDesc('id')
            ->get(['id', 'status', 'message', 'options', 'updated_at', 'user_id'])
            ->unique(fn ($j) => (int) $j->options['listing_id'])
            ->mapWithKeys(fn ($j) => [(int) $j->options['listing_id'] => $this->pushJob($j)])
            ->all();
    }

    /** @return array{id: int, status: string, message: string|null, at: string|null} */
    private function pushJob(ProductMarketplaceSyncJob $job): array
    {
        return [
            'id' => $job->id,
            'status' => $job->status,
            // a failure in Thai where it is one we know
            'message' => $job->status === 'failed' && $job->message ? PushProblemTranslator::th($job->message) : $job->message,
            'at' => $job->updated_at?->toIso8601String(),
        ];
    }

    private function setListingStatus(Request $request, WorkGridView $view): RedirectResponse
    {
        $data = $request->validate([
            'listing_id' => ['required', 'integer', 'exists:marketplace_listings,id'],
            'status' => ['required', Rule::in(['auto', ...WorkGridView::STATUSES])],
        ]);
        abort_unless(in_array((int) $data['listing_id'], $this->listings->completeListingIds($request->user()), true), 403);

        if ($data['status'] === 'auto') {
            DB::table('work_grid_listing_statuses')->where('work_grid_view_id', $view->id)->where('marketplace_listing_id', $data['listing_id'])->delete();
        } else {
            DB::table('work_grid_listing_statuses')->updateOrInsert(
                ['work_grid_view_id' => $view->id, 'marketplace_listing_id' => $data['listing_id']],
                ['status' => $data['status'], 'updated_by' => $request->user()->id, 'updated_at' => now(), 'created_at' => now()],
            );
        }
        // its products' "CompleteOn" at once (a bundle's: each product in it)
        $productIds = DB::table('marketplace_listings')->where('id', $data['listing_id'])->whereNotNull('product_id')->pluck('product_id')
            ->merge(DB::table('marketplace_listing_components')->where('marketplace_listing_id', $data['listing_id'])->pluck('product_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($productIds !== []) {
            app(WorkGridCompletions::class)->record($view, $productIds);
        }

        return back();
    }

    /**
     * The product grid's own columns' header filters, on `products as p`; on "ALL" also each
     * other grid's status (`grid_{id}`) and their overall status (`all_status`).
     *
     * @param  Collection<int, WorkGridView>  $statusGrids
     * @param  \Closure(WorkGridView, string): string  $statusSqlOf  a grid's status of a product, as SQL
     * @return array<string, \Closure(Builder, string): void>
     */
    private function productFilters(Collection $statusGrids, \Closure $statusSqlOf): array
    {
        $like = fn (string $v) => '%'.WorkGridColumnQuery::escapeLike($v).'%';
        $grids = $statusGrids->mapWithKeys(fn (WorkGridView $v) => ["grid_{$v->id}" => function ($q, $value) use ($v, $statusSqlOf) {
            if (in_array($value, WorkGridView::STATUSES, true)) {
                $q->whereRaw($statusSqlOf($v, 'p.id').' = ?', [$value]);
            }
        }])->all();
        // "CompleteOn": a date range over when each grid's status became done, and when all were
        foreach ($statusGrids as $v) {
            $grids["done_{$v->id}"] = fn ($q, $value) => WorkGridColumnQuery::whereDateRange($q, DB::raw(WorkGridCompletions::dateSql($v, 'p.id')), $value);
        }
        if ($statusGrids->isNotEmpty()) {
            $grids['all_done'] = fn ($q, $value) => WorkGridColumnQuery::whereDateRange($q, DB::raw(WorkGridCompletions::allDateSql($statusGrids->pluck('id')->all(), 'p.id')), $value);
            $grids['all_status'] = function ($q, $value) use ($statusGrids, $statusSqlOf) {
                if (in_array($value, WorkGridView::STATUSES, true)) {
                    $q->whereRaw($this->grids->overallStatusSql($statusGrids->map(fn (WorkGridView $v) => $statusSqlOf($v, 'p.id'))->all()).' = ?', [$value]);
                }
            };
        }

        return [
            ...$grids,
            'sku' => fn ($q, $v) => $q->where('p.sku', 'ilike', $like($v)),
            'name' => fn ($q, $v) => $q->whereExists(fn ($e) => $this->nameValues($e, 'p.id')->where('pv.value', 'ilike', $like($v))),
            'created_at' => fn ($q, $v) => WorkGridColumnQuery::whereDateRange($q, 'p.created_at', $v),
        ];
    }

    /**
     * "ALL" › "CompleteOn" of a product: when each grid's status became done (while it shows
     * done), and when all were — the latest of theirs, once every one shows done with a date.
     *
     * @param  Collection<int, WorkGridView>  $statusGrids
     * @param  Collection<int, array<int, array{status: string, manual: bool}>>  $gridStatuses  by grid id, then product id
     * @param  array<int, array<int, string>>  $dates  by grid id, then product id (WorkGridCompletions::datesFor())
     * @return array{grid_completed: object, all_completed_at: ?string}
     */
    private function completedOn(int $productId, Collection $statusGrids, Collection $gridStatuses, array $dates): array
    {
        $iso = fn (?string $at) => $at ? Carbon::parse($at)->toIso8601String() : null;
        $byGrid = $statusGrids->mapWithKeys(fn (WorkGridView $v) => [$v->id => ($gridStatuses[$v->id][$productId]['status'] ?? null) === 'done'
            ? $iso($dates[$v->id][$productId] ?? null) : null]);
        $all = $byGrid->isNotEmpty() && $byGrid->every(fn ($at) => $at !== null) ? $byGrid->max() : null;

        return ['grid_completed' => (object) $byGrid->all(), 'all_completed_at' => $all];
    }

    /**
     * The E-Commerce grid's own columns' header filters, on `marketplace_listings as l` / `products as p`.
     *
     * @return array<string, \Closure(Builder, string): void>
     */
    private function listingFilters(): array
    {
        $like = fn (string $v) => '%'.WorkGridColumnQuery::escapeLike($v).'%';

        return [
            // a bundle's SKU column lists its products
            'sku' => fn ($q, $v) => $q->where(fn ($w) => $w->where('p.sku', 'ilike', $like($v))
                ->orWhereExists(fn ($e) => $e->from('marketplace_listing_components as c')
                    ->join('products as cp', 'cp.id', '=', 'c.product_id')
                    ->whereColumn('c.marketplace_listing_id', 'l.id')
                    ->where('cp.sku', 'ilike', $like($v)))),
            // the PIM product's name, else the listing's
            'name' => fn ($q, $v) => $q->where(fn ($w) => $w->where('l.name', 'ilike', $like($v))
                ->orWhereExists(fn ($e) => $this->nameValues($e, 'l.product_id')->where('pv.value', 'ilike', $like($v)))),
            'item_id' => fn ($q, $v) => $q->where('l.item_id', 'ilike', $like($v)),
            'variant_id' => fn ($q, $v) => $q->where('l.variant_id', 'ilike', $like($v)),
            'listing_status' => fn ($q, $v) => in_array($v, ['active', 'inactive'], true) ? $q->where('l.is_active', $v === 'active') : null,
            // the item's category / brand on the platform (WorkGridListings::rows() joins its details as d)
            'category' => fn ($q, $v) => $this->presenceOrLike($q, 'd.category_name', $v),
            'brand' => fn ($q, $v) => $this->presenceOrLike($q, 'd.brand_name', $v),
        ];
    }

    /** (empty) / (not empty), else contains */
    private function presenceOrLike($query, string $column, string $value): void
    {
        match ($value) {
            WorkGridColumnQuery::EMPTY => $query->where(fn ($w) => $w->whereNull($column)->orWhereRaw("btrim({$column}) = ''")),
            WorkGridColumnQuery::FILLED => $query->whereNotNull($column)->whereRaw("btrim({$column}) <> ''"),
            default => $query->where($column, 'ilike', '%'.WorkGridColumnQuery::escapeLike($value).'%'),
        };
    }

    /** the product's names (pname), any language */
    private function nameValues($query, string $productId)
    {
        return $query->from('product_values as pv')
            ->whereColumn('pv.product_id', $productId)
            ->where('pv.attribute_id', Attribute::idForCode('pname') ?? 0)
            ->whereNull('pv.channel_id');
    }

    /**
     * Orders the grid's rows (`r`) by a column header's sort: the grid's own columns, the product
     * name (pname, as the cells show it), an attribute column shown, or ("ALL") another grid's
     * status. False: not a sortable key.
     *
     * @param  Collection<int, Attribute>  $attributes  the attribute columns shown, by id
     * @param  Collection<int, WorkGridView>|null  $statusGrids  "ALL": the grids whose status it shows
     * @param  (\Closure(WorkGridView, string): string)|null  $statusSqlOf  a grid's status of a product, as SQL
     */
    private function sortBy($query, string $key, string $dir, Collection $attributes, string $productId, bool $ecommerce, ?Collection $statusGrids = null, ?\Closure $statusSqlOf = null): bool
    {
        if ($key === 'name') {
            $name = Attribute::where('code', 'pname')->first();

            return $name !== null && $this->columnQuery->sort($query, "attr_{$name->id}", $dir, collect([$name->id => $name]), $productId, []);
        }
        $status = "case r.work_status when 'not_started' then 0 when 'in_progress' then 1 else 2 end";
        $fixed = $ecommerce
            ? [
                'sku' => 'r.sku',
                'item_id' => 'r.item_id',
                'variant_id' => 'r.variant_id',
                'platform' => 'r.platform',
                'shop' => '(select s.name from sales_platform_shops as s where s.id = r.sales_platform_shop_id)',
                'listing_status' => 'r.is_active',
                'category' => 'r.category_name',
                'brand' => 'r.brand_name',
                'work_status' => $status,
            ]
            : [
                'sku' => 'r.sku',
                'work_status' => $status,
                'progress' => 'r.filled',
                'created_at' => 'r.created_at',
            ];
        // "ALL": by another grid's status, in its order (its SQL made only when sorted by it)
        $statusGrids ??= collect();
        $grid = str_starts_with($key, 'grid_') ? $statusGrids->firstWhere('id', (int) substr($key, 5)) : null;
        if ($grid && $statusSqlOf) {
            $fixed[$key] = "case {$statusSqlOf($grid, $productId)} when 'not_started' then 0 when 'in_progress' then 1 else 2 end";
        }
        $doneGrid = str_starts_with($key, 'done_') ? $statusGrids->firstWhere('id', (int) substr($key, 5)) : null;
        if ($doneGrid) {
            $fixed[$key] = WorkGridCompletions::dateSql($doneGrid, $productId);
        }
        if ($key === 'all_done' && $statusGrids->isNotEmpty()) {
            $fixed[$key] = WorkGridCompletions::allDateSql($statusGrids->pluck('id')->all(), $productId);
        }
        if ($key === 'all_status' && $statusGrids->isNotEmpty() && $statusSqlOf) {
            $overall = $this->grids->overallStatusSql($statusGrids->map(fn (WorkGridView $v) => $statusSqlOf($v, $productId))->all());
            $fixed[$key] = "case {$overall} when 'not_started' then 0 when 'in_progress' then 1 else 2 end";
        }

        return $this->columnQuery->sort($query, $key, $dir, $attributes, $productId, $fixed);
    }

    /**
     * The E-Commerce grid's shop filter: the shops with rows, by platform and name, and the one
     * picked even when nothing shows on it now (the search, the platform picked).
     *
     * @param  array<int, int>  $counts  shop id => rows
     * @return list<array{id: int, name: string, platform: string, platform_label: string, count: int}>
     */
    private function shopOptions(array $counts, ?int $shopId, User $user): array
    {
        if ($shopId !== null && ! isset($counts[$shopId])) {
            $counts[$shopId] = 0;
        }

        return SalesPlatformShop::with('platform:id,name')->whereIn('id', array_keys($counts))->get(['id', 'name', 'sales_platform_id'])
            ->filter(fn (SalesPlatformShop $shop) => $user->canAccessShop($shop))
            ->map(function (SalesPlatformShop $shop) use ($counts) {
                $platform = MarketplaceListingFetcherResolver::platformKey($shop) ?? '';

                return [
                    'id' => $shop->id,
                    'name' => (string) $shop->name,
                    'platform' => $platform,
                    'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
                    'count' => $counts[$shop->id],
                ];
            })
            ->sortBy(fn ($s) => [array_search($s['platform'], self::PLATFORMS, true), mb_strtolower($s['name'])])
            ->values()->all();
    }

    /**
     * An E-Commerce grid's page of rows: one per listing, with its PIM product's name and cells,
     * the marketplace's item / model id, platform, shop and status.
     *
     * @param  Collection<int, object>  $rows
     * @param  Collection<int, Attribute>  $columns  the grid's columns the user shows
     * @return Collection<int, array<string, mixed>>
     */
    private function listingPageRows(Collection $rows, WorkGridView $view, Collection $columns, array $readiness, User $user): Collection
    {
        // "ส่งอัปเดต": what stops each row, and its last push from here
        $listings = MarketplaceListing::whereIn('id', $rows->pluck('id'))->get(['id', 'product_id', 'platform', 'sales_platform_shop_id', 'pack_quantity', 'managed_on_store']);
        $pushReasons = app(EcommercePush::class)->reasons($user, $listings, $readiness);
        $lastPush = $this->lastListingPushes($rows->pluck('id')->all(), $rows->pluck('product_id')->filter()->unique()->values()->all());

        $productIds = $rows->pluck('product_id')->filter()->unique()->values()->all();
        $cells = $this->cells($productIds, $columns);
        $bundles = $this->listings->bundleSkus($rows->whereNull('product_id')->pluck('id')->all());
        $shops = SalesPlatformShop::with('platform:id,name')->whereIn('id', $rows->pluck('sales_platform_shop_id')->unique())->get()->keyBy('id');
        $userName = "coalesce(nullif(trim(concat_ws(' ', u.first_name, u.last_name)), ''), u.username)";
        $statusBy = DB::table('work_grid_listing_statuses as s')
            ->leftJoin('users as u', 'u.id', '=', 's.updated_by')
            ->where('s.work_grid_view_id', $view->id)
            ->whereIn('s.marketplace_listing_id', $rows->pluck('id')->all() ?: [0])
            ->selectRaw("s.marketplace_listing_id, s.updated_at, {$userName} as name")
            ->get()
            ->keyBy('marketplace_listing_id');

        return $rows->map(function ($row) use ($cells, $bundles, $shops, $statusBy, $readiness, $columns, $pushReasons, $lastPush) {
            $shop = $shops->get($row->sales_platform_shop_id);
            $platform = ($shop ? MarketplaceListingFetcherResolver::platformKey($shop) : null) ?? $row->platform;
            $by = $statusBy->get($row->id);
            $ready = $readiness[$row->id] ?? null;
            $values = $row->product_id ? ($cells['values'][$row->product_id] ?? []) : [];
            $shown = array_flip($columns->pluck('id')->all());

            return [
                'id' => (int) $row->id,
                'product_id' => $row->product_id ? (int) $row->product_id : null,
                // a bundle: its products
                'sku' => $row->sku ?? ($bundles[$row->id] ?? null),
                'name' => ($row->product_id ? ($cells['names'][$row->product_id] ?? null) : null) ?? $row->listing_name,
                'image' => $row->image_url ?: ($row->product_id ? ($cells['images'][$row->product_id] ?? null) : null),
                'item_id' => (string) $row->item_id,
                'variant_id' => (string) $row->variant_id,
                'seller_sku' => $row->seller_sku,
                'platform' => $platform,
                'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
                'shop' => $shop?->name,
                'listing_status' => $row->listing_status,
                'category' => $row->category_name,
                'brand' => $row->brand_name,
                'is_active' => (bool) $row->is_active,
                'filled' => $ready['filled'] ?? 0,
                'total' => $ready['total'] ?? 0,
                'push' => ['reasons' => $pushReasons[$row->id] ?? [], 'last' => $lastPush[$row->id] ?? null],
                'work_status' => $row->work_status,
                'manual' => $row->manual_status !== null,
                'cells' => (object) array_intersect_key($values, $shown),
                'status_by' => $by?->name,
                'status_at' => $by?->updated_at ? Carbon::parse($by->updated_at)->toIso8601String() : null,
            ];
        });
    }

    /**
     * Advanced permissions (work_grids.manage_work_grids): every grid with its fields; the
     * system roles (the PIM's roles) with what the role page gives them — read-only here; the
     * custom roles with their members and per-grid table level and field permissions; and the
     * users to put in them.
     */
    public function permissions(Request $request): JsonResponse
    {
        $user = $request->user();
        $scope = $this->permissionScope($user);

        $grids = WorkGridView::when($scope, fn ($q) => $q->whereIn('id', $scope['grids']))->orderBy('position')->orderBy('id')->get();
        $attributes = Attribute::whereIn('id', $grids->flatMap(fn (WorkGridView $v) => $v->columnIds())->unique())->get(['id', 'code', 'name'])->keyBy('id');
        $customRoles = WorkGridRole::with(['users:id', 'visibleViews:id'])
            // a grid manager: the roles they are in or made
            ->when($scope, fn ($q) => $q->where(fn ($q) => $q->where('created_by', $user->id)->orWhereHas('users', fn ($q) => $q->where('users.id', $user->id))))
            ->orderBy('position')->orderBy('id')->get();
        $ticks = DB::table('work_grid_role_fields')->get()->groupBy('work_grid_role_id');
        $granted = fn (Role $r, string $action) => $r->hasPermission('work_grids', $action);
        $scopeViews = DB::table('work_grid_role_scope_views')->get()->groupBy('role_id');
        $viewModes = DB::table('work_grid_system_role_settings')->pluck('view_mode', 'role_id');

        return response()->json([
            'grids' => $grids->map(fn (WorkGridView $v) => [
                'id' => $v->id,
                'name' => $v->name,
                // some settings don't apply to an E-Commerce grid (no records to add / delete, no editing in it)
                'is_ecommerce' => (bool) $v->is_ecommerce,
                'columns' => collect($v->columnIds())->map(fn ($id) => $attributes->get($id))->filter()
                    ->map(fn (Attribute $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name ?: $a->code])->values(),
            ])->values(),
            // a grid manager sees only their own system roles, read-only
            'systemRoles' => Role::where('is_active', true)->when($scope, fn ($q) => $q->whereIn('id', $this->ownRoleIds($user)))
                ->orderBy('label')->get(['id', 'label'])->map(fn (Role $r) => [
                    'id' => $r->id,
                    'label' => $r->label,
                    'access' => $granted($r, 'manage_work_grids') ? 'manage' : WorkGridService::systemAccess(
                        $granted($r, 'list_work_grids'),
                        $granted($r, 'edit_work_status') || $granted($r, 'edit_work_data'),
                    ),
                    'edit_status' => $granted($r, 'edit_work_status'),
                    'edit_data' => $granted($r, 'edit_work_data'),
                    // Record permissions: the role page's Create / Delete Products
                    'add_records' => $r->hasPermission('products', 'create_products'),
                    'delete_records' => $r->hasPermission('products', 'delete_products'),
                    // its users, directly or by a user group (shown, managed on the user / group pages)
                    'members' => array_map('intval', SessionInvalidator::roleUserIds($r)),
                    // View permissions: every grid ('all') or the grids ticked in `scope` (WorkGridService::systemScopeFor)
                    'view_mode' => $viewModes[$r->id] ?? 'specific',
                    'scope' => $scopeViews->get($r->id, collect())->pluck('work_grid_view_id')->map(fn ($id) => (int) $id)->values(),
                    // the role page's Attribute Access over the grids' fields
                    'limits' => [
                        'view' => $this->access->filterAttributes($r, $attributes->values(), 'view')->pluck('id')->values(),
                        'edit' => $this->access->filterAttributes($r, $attributes->values(), 'edit')->pluck('id')->values(),
                    ],
                ])->values(),
            'customRoles' => $customRoles->map(fn (WorkGridRole $r) => [
                'id' => $r->id,
                'name' => $r->name,
                'members' => $r->users->pluck('id')->values(),
                // full: every setting; members: only adding / removing the grid manager's own people
                'edit' => ! $scope || (int) $r->created_by === $user->id ? 'full' : 'members',
                // View permissions: every grid ('all') or the ones in `views`
                'view_mode' => $r->view_mode ?? 'all',
                'views' => $r->visibleViews->pluck('id')->map(fn ($id) => (int) $id)->values(),
                // one table level and one set of field permissions, in every grid it sees
                'access' => $r->access ?? 'none',
                'field_mode' => $r->field_mode ?? 'all',
                'can_add_records' => (bool) $r->can_add_records,
                'can_delete_records' => (bool) $r->can_delete_records,
                'fields' => (object) $ticks->get($r->id, collect())
                    ->mapWithKeys(fn ($f) => [$f->attribute_id => ['view' => (bool) $f->can_view, 'add' => (bool) $f->can_add, 'edit' => (bool) $f->can_edit]])->all(),
            ])->values(),
            'users' => User::where('enabled', true)->orderBy('username')->get(['id', 'username', 'first_name', 'last_name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => trim("{$u->first_name} {$u->last_name}") ?: $u->username, 'username' => $u->username])->values(),
            // null for Manage Work Grids; a grid manager: the grids they manage, the users under them
            'scope' => $scope,
        ]);
    }

    /** Advanced permissions › history (ประวัติการแก้ไข): newest first, 50 at a time */
    public function permissionsHistory(Request $request): JsonResponse
    {
        $scope = $this->permissionScope($request->user());

        return response()->json(app(WorkGridPermissionLog::class)->history($request->user(), $scope, max(1, $request->integer('page', 1))));
    }

    /**
     * Who may open Advanced permissions, and over what: null = everything (Manage Work Grids);
     * a grid manager (Can manage on some grid, by a custom role or as its creator) gets just those
     * grids, and may put in custom roles only the users under them (the manager_id reporting line).
     *
     * @return array{grids: list<int>, assignable: list<int>}|null
     */
    private function permissionScope(User $user): ?array
    {
        if ($this->grids->managesAll($user)) {
            return null;
        }
        $grids = $this->grids->visibleTo($user)
            ->filter(fn (WorkGridView $v) => $v->getAttribute('access') === 'manage')
            ->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
        abort_if($grids === [], 403);

        return ['grids' => $grids, 'assignable' => array_values(array_map('intval', $user->descendantIds()))];
    }

    /** @return list<int> the user's active role-page roles, directly or by an active user group */
    private function ownRoleIds(User $user): array
    {
        return DB::table('user_role')->where('user_id', $user->id)->pluck('role_id')
            ->merge(DB::table('role_user_group as rg')
                ->join('user_groups as g', 'g.id', '=', 'rg.group_id')
                ->join('user_group_user as gu', 'gu.group_id', '=', 'rg.group_id')
                ->where('g.is_active', true)->where('gu.user_id', $user->id)->pluck('rg.role_id'))
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * Saves the custom roles as the dialog holds them: each one's name, members, table level, field
     * permissions and View permissions; `deleted` ones go. And the system roles' View permissions.
     */
    public function savePermissions(Request $request): RedirectResponse
    {
        $actor = $request->user();
        $scope = $this->permissionScope($actor);
        $data = $request->validate([
            'roles' => ['present', 'array', 'max:200'],
            'roles.*.id' => ['nullable', 'integer', 'exists:work_grid_roles,id'],
            'roles.*.name' => ['required', 'string', 'max:100'],
            'roles.*.members' => ['present', 'array'],
            // a user may be in several custom roles — no `distinct` (it would compare across roles)
            'roles.*.members.*' => ['integer', 'exists:users,id'],
            'roles.*.view_mode' => ['nullable', Rule::in(['all', 'specific'])],
            'roles.*.views' => ['nullable', 'array'],
            'roles.*.views.*' => ['integer', 'exists:work_grid_views,id'],
            'roles.*.access' => ['required', Rule::in(WorkGridView::ACCESS)],
            'roles.*.field_mode' => ['required', Rule::in(['all', 'custom'])],
            'roles.*.can_add_records' => ['boolean'],
            'roles.*.can_delete_records' => ['boolean'],
            'roles.*.fields' => ['nullable', 'array'],
            'roles.*.fields.*.attribute_id' => ['required', 'integer'],
            'roles.*.fields.*.view' => ['boolean'],
            'roles.*.fields.*.add' => ['boolean'],
            'roles.*.fields.*.edit' => ['boolean'],
            'deleted' => ['nullable', 'array'],
            'deleted.*' => ['integer'],
            // system roles: the grids each one sees
            'system' => ['nullable', 'array', 'max:500'],
            'system.*.role_id' => ['required', 'integer', 'distinct', 'exists:roles,id'],
            'system.*.view_mode' => ['nullable', Rule::in(['all', 'specific'])],
            'system.*.grids' => ['present', 'array'],
            'system.*.grids.*' => ['integer', 'exists:work_grid_views,id'],
        ]);
        // the fields of every grid (a grid manager: of their grids) — the ones field permissions can tick
        $fieldIds = WorkGridView::when($scope, fn ($q) => $q->whereIn('id', $scope['grids']))->get()
            ->flatMap(fn (WorkGridView $v) => $v->columnIds())->unique()->flip();
        if ($scope) {
            // a grid manager: only the roles they made or are in, deletes only of their own, no system roles
            $made = WorkGridRole::where('created_by', $actor->id)->pluck('id')->map(fn ($id) => (int) $id)->flip();
            $in = DB::table('work_grid_role_user')->where('user_id', $actor->id)->pluck('work_grid_role_id')->map(fn ($id) => (int) $id)->flip();
            foreach ($data['deleted'] ?? [] as $id) {
                abort_unless(isset($made[(int) $id]), 403);
            }
            foreach ($data['roles'] as $input) {
                abort_unless(empty($input['id']) || isset($made[(int) $input['id']]) || isset($in[(int) $input['id']]), 403);
            }
            $data['system'] = [];
        }

        // what custom roles give on the menu (work grids, product list / edit): whoever it changes
        // for signs in again, as after a role change; the fields themselves are read live
        $menus = fn () => DB::table('work_grid_role_user')->distinct()->pluck('user_id')
            ->mapWithKeys(fn ($id) => [(int) $id => WorkGridService::customPermissionsFor((int) $id)]);
        $before = $menus();
        // Advanced permissions › history: what this save changes
        $log = app(WorkGridPermissionLog::class);
        $snapshot = $log->snapshot();
        $scopeUsers = $this->saveSystemScopes($data['system'] ?? [], $request->user()->id);

        DB::transaction(function () use ($data, $fieldIds, $request, $scope) {
            WorkGridRole::whereIn('id', $data['deleted'] ?? [])->delete();

            foreach (array_values($data['roles']) as $position => $input) {
                $role = ! empty($input['id']) ? WorkGridRole::findOrFail($input['id']) : new WorkGridRole(['created_by' => $request->user()->id]);
                $members = array_values(array_unique(array_map('intval', $input['members'])));
                if ($scope) {
                    // a grid manager adds / removes only the users under them; the others stay as they are
                    $assignable = array_flip($scope['assignable']);
                    $current = $role->exists ? $role->users()->pluck('users.id')->map(fn ($id) => (int) $id)->all() : [];
                    $members = array_values(array_unique(array_merge(
                        array_filter($current, fn ($id) => ! isset($assignable[$id])),
                        array_filter($members, fn ($id) => isset($assignable[$id])),
                    )));
                    if ($role->exists && (int) $role->created_by !== (int) $request->user()->id) {
                        // a role they are in but didn't make: its members only
                        $role->users()->sync($members);

                        continue;
                    }
                }
                $writes = in_array($input['access'], ['edit', 'manage'], true);
                $role->fill([
                    'name' => trim($input['name']),
                    // a grid manager's roles go after the others, where they were
                    'position' => $scope ? ($role->exists ? $role->position : (int) WorkGridRole::max('position') + 1) : $position,
                    'access' => $input['access'],
                    'field_mode' => $input['access'] === 'manage' ? 'all' : $input['field_mode'],
                    // Record permissions: add / delete records need Can edit; Can manage always may
                    'can_add_records' => $input['access'] === 'manage' || ($writes && (bool) ($input['can_add_records'] ?? false)),
                    'can_delete_records' => $input['access'] === 'manage' || ($writes && (bool) ($input['can_delete_records'] ?? false)),
                    // a grid manager: Specific views only, of their grids
                    'view_mode' => $scope ? 'specific' : ($input['view_mode'] ?? 'all'),
                ])->save();
                $role->users()->sync($members);
                // View permissions › Specific views: the grids it sees (kept only while on Specific views)
                $views = array_values(array_unique(array_map('intval', $input['views'] ?? [])));
                if ($scope) {
                    // their grids as picked; any other grid it saw stays
                    $views = array_merge(
                        $role->visibleViews()->pluck('work_grid_views.id')->map(fn ($id) => (int) $id)->diff($scope['grids'])->all(),
                        array_intersect($views, $scope['grids']),
                    );
                }
                $role->visibleViews()->sync($role->view_mode === 'specific' ? array_values(array_unique($views)) : []);

                // the ticks of the fields they can set go; a grid manager keeps the rest (other grids' fields)
                DB::table('work_grid_role_fields')->where('work_grid_role_id', $role->id)
                    ->when($scope && $role->field_mode === 'custom', fn ($q) => $q->whereIn('attribute_id', $fieldIds->keys()->all() ?: [0]))
                    ->delete();
                $rows = $role->field_mode !== 'custom' ? [] : collect($input['fields'] ?? [])
                    ->filter(fn ($f) => isset($fieldIds[(int) $f['attribute_id']]))
                    ->unique('attribute_id')
                    ->map(fn ($f) => [
                        'work_grid_role_id' => $role->id,
                        'attribute_id' => (int) $f['attribute_id'],
                        'can_view' => (bool) ($f['view'] ?? false),
                        // a level without writes can't add / edit
                        'can_add' => $writes && (bool) ($f['add'] ?? false),
                        'can_edit' => $writes && (bool) ($f['edit'] ?? false),
                    ])
                    ->values()->all();
                foreach (array_chunk($rows, 500) as $chunk) {
                    DB::table('work_grid_role_fields')->insert($chunk);
                }
            }
        });

        $log->record($snapshot, $log->snapshot());

        $after = $menus();
        $changed = $before->keys()->merge($after->keys())->unique()
            ->filter(fn ($id) => ($before[$id] ?? []) !== ($after[$id] ?? []))
            ->merge($scopeUsers)->unique();
        if ($changed->isNotEmpty()) {
            SessionInvalidator::usersExceptCurrentActor($changed->values());
        }

        return back()->with('success', __('Permissions saved.'));
    }

    /**
     * Saves each system role's View permissions — All views, or Specific views with the grids ticked —
     * and returns the users of the roles whose setting changed (they sign in again, for their menu).
     * A role that manages the grids (manage_work_grids) sees them all anyway: it's left as is.
     *
     * @param  list<array{role_id: int, view_mode?: string|null, grids: list<int>}>  $input
     * @return Collection<int, int>
     */
    private function saveSystemScopes(array $input, int $actorId): Collection
    {
        $users = collect();
        foreach ($input as $row) {
            $role = Role::find($row['role_id']);
            if (! $role || $role->hasPermission('work_grids', 'manage_work_grids')) {
                continue;
            }
            $wasMode = DB::table('work_grid_system_role_settings')->where('role_id', $role->id)->value('view_mode') ?? 'specific';
            $mode = $row['view_mode'] ?? 'specific';
            $wasGrids = DB::table('work_grid_role_scope_views')->where('role_id', $role->id)->orderBy('work_grid_view_id')
                ->pluck('work_grid_view_id')->map(fn ($id) => (int) $id)->all();
            // the ticks are kept on All views too, for a switch back to Specific views
            $grids = collect($row['grids'])->map(fn ($id) => (int) $id)->unique()->sort()->values()->all();
            if ($wasMode === $mode && $wasGrids === $grids) {
                continue;
            }

            DB::transaction(function () use ($role, $grids, $mode, $actorId) {
                DB::table('work_grid_system_role_settings')->updateOrInsert(
                    ['role_id' => $role->id],
                    ['view_mode' => $mode, 'updated_by' => $actorId, 'updated_at' => now(), 'created_at' => now()],
                );
                DB::table('work_grid_role_scope_views')->where('role_id', $role->id)->delete();
                DB::table('work_grid_role_scope_views')->insert(
                    array_map(fn ($id) => ['role_id' => $role->id, 'work_grid_view_id' => $id], $grids),
                );
            });
            $users = $users->merge(SessionInvalidator::roleUserIds($role));
        }

        return $users->map(fn ($id) => (int) $id)->unique()->values();
    }

    private function authorizeLevel(Request $request, WorkGridView $view, string $level): void
    {
        abort_unless($this->grids->allows($request->user(), $view, $level), 403);
    }

    /**
     * Who made each product and when, who changed it last and when (the audit log — products
     * carry no created_by), and who set its work status by hand in this grid.
     *
     * @param  list<int>  $productIds
     * @return \Closure(object): array<string, mixed>
     */
    private function history(array $productIds, WorkGridView $view): \Closure
    {
        $userName = "coalesce(nullif(trim(concat_ws(' ', u.first_name, u.last_name)), ''), u.username)";
        $logs = fn (string $direction, array $events = []) => DB::table('audit_logs as al')
            ->leftJoin('users as u', 'u.id', '=', 'al.user_id')
            ->where('al.auditable_type', Product::class)
            ->whereIn('al.auditable_id', $productIds === [] ? [0] : $productIds)
            ->when($events !== [], fn ($q) => $q->whereIn('al.event', $events))
            ->orderBy('al.auditable_id')
            ->orderBy('al.id', $direction)
            ->selectRaw("distinct on (al.auditable_id) al.auditable_id, al.created_at, {$userName} as name")
            ->get()
            ->keyBy('auditable_id');

        $created = $logs('asc', ['created', 'duplicated']);
        $updated = $logs('desc');
        $statusBy = DB::table('work_grid_statuses as s')
            ->leftJoin('users as u', 'u.id', '=', 's.updated_by')
            ->where('s.work_grid_view_id', $view->id)
            ->whereIn('s.product_id', $productIds === [] ? [0] : $productIds)
            ->selectRaw("s.product_id, s.updated_at, {$userName} as name")
            ->get()
            ->keyBy('product_id');
        $iso = fn ($value) => $value ? Carbon::parse($value)->toIso8601String() : null;

        return function (object $row) use ($created, $updated, $statusBy, $iso) {
            $last = $updated->get($row->id);
            // the newer of the product row's own timestamp and its last logged change
            // (value-only edits are logged without touching products.updated_at)
            $updatedAt = $last && (! $row->updated_at || strtotime($last->created_at) > strtotime($row->updated_at)) ? $last->created_at : $row->updated_at;

            return [
                'created_by' => $created->get($row->id)?->name,
                'created_at' => $iso($row->created_at),
                'updated_by' => $last?->name,
                'updated_at' => $iso($updatedAt),
                'status_by' => $statusBy->get($row->id)?->name,
                'status_at' => $iso($statusBy->get($row->id)?->updated_at),
            ];
        };
    }

    /** @return array{name: string, columns?: list<int>} */
    private function validateView(Request $request): array
    {
        return $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'is_ecommerce' => ['sometimes', 'boolean'],
            'columns' => ['nullable', 'array', 'max:'.self::MAX_COLUMNS],
            'columns.*' => ['integer', 'distinct', 'exists:attributes,id'],
        ]);
    }

    /**
     * The page's cells, as shown: text (no HTML, shortened), option labels, a file/image link
     * with how many there are. Also the product name and first picture of each row.
     *
     * @param  list<int>  $productIds
     * @param  Collection<int, Attribute>  $attributes
     * @return array{values: array<int, array<int, array<string, mixed>>>, names: array<int, string>, images: array<int, string>}
     */
    private function cells(array $productIds, Collection $attributes): array
    {
        $out = ['values' => [], 'names' => [], 'images' => []];
        if ($productIds === []) {
            return $out;
        }

        $nameId = Attribute::idForCode('pname');
        $imageId = Attribute::idForCode('pimage');
        $byId = $attributes->keyBy('id');
        $ids = $byId->keys()->merge(array_filter([$nameId, $imageId]))->unique()->values()->all();

        $activeLocaleId = Locale::idForCode(app()->getLocale());
        $raw = [];
        ProductValue::whereIn('product_id', $productIds)
            ->whereIn('attribute_id', $ids)
            ->whereNull('channel_id')
            ->whereNotNull('value')
            ->where('value', '!=', '')
            ->orderByRaw(...LocaleFallback::orderBy($activeLocaleId))
            ->get(['product_id', 'attribute_id', 'value'])
            ->each(function ($v) use (&$raw) {
                $raw[$v->product_id][$v->attribute_id] ??= $v->value;
            });

        $optionAttrIds = $attributes->whereIn('type', ['select', 'multiselect'])->pluck('id')->all();
        $labels = $optionAttrIds === [] ? collect() : AttributeOption::whereIn('attribute_id', $optionAttrIds)
            ->with('translations')
            ->get(['id', 'attribute_id', 'code', 'admin_label'])
            ->mapWithKeys(fn ($o) => [$o->attribute_id.'|'.$o->code => $o->translations->firstWhere('locale_id', $activeLocaleId)?->label ?: ($o->admin_label ?: $o->code)]);

        foreach ($raw as $productId => $values) {
            if ($nameId && isset($values[$nameId])) {
                $out['names'][$productId] = $values[$nameId];
            }
            if ($imageId && isset($values[$imageId])) {
                $out['images'][$productId] = AttributeValueFormatter::resolveStorageUrl($values[$imageId]);
            }
            foreach ($values as $attributeId => $value) {
                $attribute = $byId->get($attributeId);
                if ($attribute) {
                    $cell = $this->cell($attribute, $value, $labels);
                    if ($cell !== null) {
                        $out['values'][$productId][$attributeId] = $cell;
                    }
                }
            }
        }

        return $out;
    }

    /** @return array{text?: string, url?: string, image?: bool, count?: int}|null */
    private function cell(Attribute $attribute, string $value, Collection $labels): ?array
    {
        switch ($attribute->type) {
            case 'image':
                return ['url' => AttributeValueFormatter::resolveStorageUrl($value), 'image' => true, 'count' => 1];
            case 'file':
                return ['url' => AttributeValueFormatter::resolveStorageUrl($value), 'count' => 1];
            case 'gallery':
            case 'video':
                $urls = AttributeValueFormatter::format($attribute, $value) ?: [];
                if ($urls === []) {
                    return null;
                }

                return ['url' => $urls[0], 'image' => $attribute->type === 'gallery', 'count' => count($urls)];
            case 'select':
                return ['text' => $labels->get($attribute->id.'|'.$value, $value)];
            case 'multiselect':
                $codes = json_decode($value, true);
                $codes = is_array($codes) ? $codes : array_filter(array_map('trim', explode(';', $value)));
                if ($codes === []) {
                    return null;
                }

                return ['text' => collect($codes)->map(fn ($c) => $labels->get($attribute->id.'|'.$c, $c))->implode(', ')];
            case 'boolean':
                return ['text' => in_array(strtolower($value), ['1', 'true', 'yes'], true) ? '✓' : '✗'];
            default:
                $text = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8')));

                return $text === '' ? null : ['text' => Str::limit($text, 120)];
        }
    }
}
