<?php

namespace App\Services\Catalog;

use App\Models\Attribute;
use App\Models\User;
use App\Models\WorkGridRole;
use App\Models\WorkGridView;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who sees which work grid at which level, which of its fields they view / add / edit, and each
 * product's work status in one.
 *
 * Access (Advanced permissions, Lark Base style): manage > edit > view > none.
 * - work_grids.manage_work_grids (admins) and the grid's creator manage it, always.
 * - A user in any custom role (work_grid_roles) gets their custom roles' permissions, all of them
 *   together, and nothing from the role page. A custom role has one table level and one set of
 *   field permissions, in every grid it sees: all of them (View permissions › All views) or the
 *   ones picked (Specific views, work_grid_role_visible_views); a grid none of them sees is none.
 * - Everyone else goes by the role page (system roles): list_work_grids views every grid when the
 *   role is on View permissions › All views, else (the default) only the grids ticked for it — none
 *   until one is (systemScopeFor; several roles add up); edit_work_status / edit_work_data make it
 *   Can edit, for the status / field values.
 * The fields the role page's Attribute Access hides stay hidden either way (the caller caps).
 *
 * Status: the one set by hand (work_grid_statuses), else worked out from the grid's columns —
 * none filled = not_started, all filled = done, some = in_progress. A value counts as filled
 * when it isn't blank or an empty JSON list, in any language (channel-less values only, like
 * the product list).
 */
class WorkGridService
{
    public const LEVELS = ['none' => 0, 'view' => 1, 'edit' => 2, 'manage' => 3];

    /** @var array<int, list<int>> */
    private array $customRoleIdsCache = [];

    /** @var array<int, object> custom roles by id: id, access, field_mode, view_mode, views (list<int>) */
    private array $customRoleCache = [];

    /** @var array<int, list<int>|null> */
    private array $systemScopeCache = [];

    /** The grids the user can see (view level or up), each with its `access` set on it. */
    public function visibleTo(User $user): Collection
    {
        return WorkGridView::query()
            ->orderBy('position')
            ->orderBy('id')
            ->get()
            ->each(fn (WorkGridView $view) => $view->setAttribute('access', $this->accessFor($user, $view)))
            ->filter(fn (WorkGridView $view) => self::LEVELS[$view->getAttribute('access')] >= self::LEVELS['view'])
            ->values();
    }

    public function canSee(User $user, WorkGridView $view): bool
    {
        return $this->allows($user, $view, 'view');
    }

    public function allows(User $user, WorkGridView $view, string $level): bool
    {
        return self::LEVELS[$this->accessFor($user, $view)] >= self::LEVELS[$level];
    }

    /** Manages every grid and the Advanced permissions. */
    public function managesAll(User $user): bool
    {
        return $user->hasPermission('work_grids', 'manage_work_grids');
    }

    /** Can edit sets the status — by the role page, only with edit_work_status. */
    public function canSetStatus(User $user, WorkGridView $view): bool
    {
        $access = $this->accessFor($user, $view);
        if ($access === 'manage') {
            return true;
        }
        if ($access !== 'edit') {
            return false;
        }

        return $this->customRoleIdsOf($user) !== [] || $user->hasPermission('work_grids', 'edit_work_status');
    }

    /** @return 'manage'|'edit'|'view'|'none' */
    public function accessFor(User $user, WorkGridView $view): string
    {
        if ($this->managesAll($user) || ($view->created_by && $view->created_by === $user->id)) {
            return 'manage';
        }

        $custom = $this->customRoleIdsOf($user);
        if ($custom === []) {
            $lists = $user->hasPermission('work_grids', 'list_work_grids');

            return self::systemAccess(
                $lists && (($scope = $this->systemScopeOf($user)) === null || in_array($view->id, $scope, true)),
                $user->hasPermission('work_grids', 'edit_work_status') || $user->hasPermission('work_grids', 'edit_work_data'),
            );
        }

        $best = 'none';
        foreach ($this->customRolesOf($custom) as $role) {
            if (self::roleSees($role, $view->id) && (self::LEVELS[$role->access] ?? 0) > self::LEVELS[$best]) {
                $best = $role->access;
            }
        }

        return $best;
    }

    /** What the role page gives: manage is checked before (managesAll). */
    public static function systemAccess(bool $lists, bool $edits): string
    {
        return ! $lists ? 'none' : ($edits ? 'edit' : 'view');
    }

    /**
     * What the user may do with each of the grid's fields, before the role's Attribute Access
     * (AttributeAccessPolicy), which the caller applies on top.
     *
     * @param  list<int>  $attributeIds
     * @return array<int, array{view: bool, add: bool, edit: bool}>
     */
    public function fieldAccess(User $user, WorkGridView $view, array $attributeIds): array
    {
        $access = $this->accessFor($user, $view);
        if ($access === 'manage') {
            return array_fill_keys($attributeIds, ['view' => true, 'add' => true, 'edit' => true]);
        }
        $none = ['view' => false, 'add' => false, 'edit' => false];
        if ($access === 'none') {
            return array_fill_keys($attributeIds, $none);
        }

        $customIds = $this->customRoleIdsOf($user);
        if ($customIds === []) {
            $writes = $access === 'edit' && $user->hasPermission('work_grids', 'edit_work_data');

            return array_fill_keys($attributeIds, ['view' => true, 'add' => $writes, 'edit' => $writes]);
        }

        $out = array_fill_keys($attributeIds, $none);
        $mine = $this->customRolesOf($customIds)
            ->filter(fn ($role) => self::roleSees($role, $view->id) && (self::LEVELS[$role->access] ?? 0) >= self::LEVELS['view']);
        $ticks = DB::table('work_grid_role_fields')
            ->whereIn('work_grid_role_id', $mine->where('field_mode', 'custom')->pluck('id')->all() ?: [0])
            ->whereIn('attribute_id', $attributeIds === [] ? [0] : $attributeIds)
            ->get()
            ->groupBy('work_grid_role_id');

        foreach ($mine as $row) {
            $writes = self::LEVELS[$row->access] >= self::LEVELS['edit'];
            if ($row->access === 'manage' || $row->field_mode !== 'custom') {
                foreach ($attributeIds as $id) {
                    $out[$id] = ['view' => true, 'add' => $out[$id]['add'] || $writes, 'edit' => $out[$id]['edit'] || $writes];
                }

                continue;
            }
            foreach ($ticks->get($row->id, collect()) as $tick) {
                $id = (int) $tick->attribute_id;
                $out[$id] = [
                    'view' => $out[$id]['view'] || (bool) $tick->can_view || ($writes && ($tick->can_add || $tick->can_edit)),
                    'add' => $out[$id]['add'] || ($writes && (bool) $tick->can_add),
                    'edit' => $out[$id]['edit'] || ($writes && (bool) $tick->can_edit),
                ];
            }
        }

        return $out;
    }

    /**
     * What the user gets in each grid they can see, and from where — for the user edit page.
     *
     * @return list<array{id: int, name: string, access: string, source: string, via: list<string>, set_status: bool, fields_view: int, fields_edit: int, fields_total: int}>
     */
    public function summaryFor(User $user): array
    {
        $policy = app(AttributeAccessPolicy::class);
        $customIds = $this->customRoleIdsOf($user);
        $names = WorkGridRole::whereIn('id', $customIds ?: [0])->pluck('name', 'id');

        return $this->visibleTo($user)->map(function (WorkGridView $view) use ($user, $policy, $customIds, $names) {
            $attributes = Attribute::whereIn('id', $view->columnIds())->get(['id', 'code']);
            $fields = $this->fieldAccess($user, $view, $attributes->pluck('id')->all());
            $visible = $policy->filterAttributes($user, $attributes->filter(fn (Attribute $a) => $fields[$a->id]['view'])->values(), 'view');
            $editable = $policy->filterAttributes($user, $visible->filter(fn (Attribute $a) => $fields[$a->id]['add'] || $fields[$a->id]['edit'])->values(), 'edit');
            $source = match (true) {
                $this->managesAll($user) => 'manage_all',
                $view->created_by === $user->id => 'creator',
                $customIds !== [] => 'custom',
                default => 'role',
            };

            return [
                'id' => $view->id,
                'name' => $view->name,
                'access' => $view->getAttribute('access'),
                'source' => $source,
                'via' => $source === 'custom'
                    ? $this->customRolesOf($customIds)->filter(fn ($role) => $role->access !== 'none' && self::roleSees($role, $view->id))
                        ->map(fn ($role) => $names[$role->id] ?? null)->filter()->values()->all()
                    : [],
                'set_status' => $this->canSetStatus($user, $view),
                'fields_view' => $visible->count(),
                'fields_edit' => $editable->count(),
                'fields_total' => $attributes->count(),
            ];
        })->values()->all();
    }

    /**
     * The menu a custom role member gets from their custom roles, on top of their roles: the
     * work grids, and the products — the list and view page from View only up, the edit page from
     * Can edit up (which fields there: customFieldsOf()). Their own permissions, not
     * products.list_products / edit_products: those open the marketplace, exports and bulk
     * actions too, which a custom role doesn't give.
     *
     * @return list<string>
     */
    public static function customPermissionsFor(int $userId): array
    {
        $roles = DB::table('work_grid_role_user as ru')
            ->join('work_grid_roles as r', 'r.id', '=', 'ru.work_grid_role_id')
            ->where('ru.user_id', $userId)
            ->get(['r.id', 'r.access', 'r.view_mode', 'r.can_add_records', 'r.can_delete_records']);
        if ($roles->isEmpty()) {
            return [];
        }
        // a level counts where the role sees a grid: any grid on All views, a picked one on Specific views
        $anyGrid = DB::table('work_grid_views')->exists();
        $picks = DB::table('work_grid_role_visible_views')->whereIn('work_grid_role_id', $roles->pluck('id')->all())
            ->distinct()->pluck('work_grid_role_id')->map(fn ($id) => (int) $id)->flip();
        $seeing = $roles->filter(fn ($r) => $r->view_mode === 'specific' ? isset($picks[(int) $r->id]) : $anyGrid);
        $best = $seeing->map(fn ($r) => self::LEVELS[$r->access] ?? 0)->max() ?? 0;
        // Record permissions: add / delete records (products), with Can edit; Can manage always may
        $records = fn (string $flag) => $seeing->contains(fn ($r) => $r->access === 'manage' || ($r->access === 'edit' && (bool) $r->{$flag}));

        return array_values(array_filter([
            'work_grids.list_work_grids',
            $best >= self::LEVELS['view'] ? 'work_grids.view_products' : null,
            $best >= self::LEVELS['edit'] ? 'work_grids.edit_products' : null,
            $records('can_add_records') ? 'work_grids.create_products' : null,
            $records('can_delete_records') ? 'work_grids.delete_products' : null,
        ]));
    }

    /**
     * The attributes a custom role member may view / edit / add (fill an empty value) on the
     * product pages: what their custom roles open in every grid together. Null for everyone
     * else — and for Manage Work Grids holders, who are not narrowed.
     *
     * @return array{view: array<int, true>, edit: array<int, true>, add: array<int, true>}|null
     */
    public function customFieldsOf(User $user): ?array
    {
        if ($this->customRoleIdsOf($user) === [] || $this->managesAll($user)) {
            return null;
        }
        $out = ['view' => [], 'edit' => [], 'add' => []];
        $roles = $this->customRolesOf($this->customRoleIdsOf($user))->filter(fn ($role) => $role->access !== 'none');
        $columns = DB::table('work_grid_views')->pluck('columns', 'id')
            ->map(fn ($c) => array_map('intval', json_decode($c ?? '[]', true) ?: []));
        $ticks = DB::table('work_grid_role_fields')
            ->whereIn('work_grid_role_id', $roles->pluck('id')->all() ?: [0])
            ->get()
            ->groupBy('work_grid_role_id');

        foreach ($roles as $role) {
            $seen = $columns->filter(fn ($c, $gridId) => self::roleSees($role, (int) $gridId));
            if ($seen->isEmpty()) {
                continue;
            }
            $writes = (self::LEVELS[$role->access] ?? 0) >= self::LEVELS['edit'];
            if ($role->access === 'manage' || $role->field_mode !== 'custom') {
                foreach ($seen->flatten() as $id) {
                    $out['view'][(int) $id] = true;
                    if ($writes) {
                        $out['edit'][(int) $id] = true;
                    }
                }

                continue;
            }
            foreach ($ticks->get($role->id, collect()) as $tick) {
                $id = (int) $tick->attribute_id;
                // editing / filling a field means seeing it, ticked or not
                if ($tick->can_view || ($writes && ($tick->can_edit || $tick->can_add))) {
                    $out['view'][$id] = true;
                }
                if ($writes && $tick->can_edit) {
                    $out['edit'][$id] = true;
                }
                if ($writes && $tick->can_add) {
                    $out['add'][$id] = true;
                }
            }
        }

        return $out;
    }

    /** @return list<int>|null the grids the user's roles open, null = every grid (systemScopeFor) */
    public function systemScopeOf(User $user): ?array
    {
        if (! array_key_exists($user->id, $this->systemScopeCache)) {
            $this->systemScopeCache[$user->id] = self::systemScopeFor($user->id);
        }

        return $this->systemScopeCache[$user->id];
    }

    /**
     * The grids the user's roles open by list_work_grids (View permissions): null = every grid (a
     * listing role on All views), else the grids ticked for the roles on Specific views, all of them
     * together — [] until one is. A role without a settings row is on Specific views.
     *
     * @return list<int>|null
     */
    public static function systemScopeFor(int $userId): ?array
    {
        $roleIds = self::listingRoleIdsOf($userId);
        if ($roleIds === []) {
            return [];
        }
        if (DB::table('work_grid_system_role_settings')->whereIn('role_id', $roleIds)->where('view_mode', 'all')->exists()) {
            return null;
        }

        return DB::table('work_grid_role_scope_views')->whereIn('role_id', $roleIds)->distinct()
            ->pluck('work_grid_view_id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    }

    /**
     * Drops the work grids menu (work_grids.list_work_grids) of a user whose roles open no grid at
     * all — on Specific views with none ticked — unless they manage the grids, may create one, made
     * one, or are in a custom role.
     *
     * @param  list<string>  $permissions
     * @return list<string>
     */
    public static function withoutEmptyGridMenu(int $userId, array $permissions): array
    {
        if (! in_array('work_grids.list_work_grids', $permissions, true)
            || in_array('work_grids.manage_work_grids', $permissions, true)
            || in_array('work_grids.create_work_grids', $permissions, true)
            || DB::table('work_grid_role_user')->where('user_id', $userId)->exists()
            || DB::table('work_grid_views')->where('created_by', $userId)->exists()
            || self::systemScopeFor($userId) !== []) {
            return $permissions;
        }

        return array_values(array_filter($permissions, fn ($p) => $p !== 'work_grids.list_work_grids'));
    }

    /** @return list<int> the user's active roles (directly or by an active group) that give list_work_grids */
    private static function listingRoleIdsOf(int $userId): array
    {
        $direct = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->where('user_role.user_id', $userId)
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->pluck('roles.id');
        $byGroup = DB::table('user_group_user as gu')
            ->join('user_groups as g', 'g.id', '=', 'gu.group_id')
            ->join('role_user_group as rg', 'rg.group_id', '=', 'g.id')
            ->join('roles', 'roles.id', '=', 'rg.role_id')
            ->where('gu.user_id', $userId)
            ->where('g.is_active', true)
            ->whereNull('g.deleted_at')
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->pluck('roles.id');

        return DB::table('role_permissions')
            ->whereIn('role_id', $direct->merge($byGroup)->unique()->all())
            ->where('resource', 'work_grids')
            ->where('action', 'list_work_grids')
            ->where('granted', true)
            ->distinct()
            ->pluck('role_id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /** @return list<int> the custom roles (Advanced permissions) the user was put in */
    public function customRoleIdsOf(User $user): array
    {
        return $this->customRoleIdsCache[$user->id] ??= DB::table('work_grid_role_user')
            ->where('user_id', $user->id)->pluck('work_grid_role_id')->map(fn ($id) => (int) $id)->all();
    }

    /** @return Collection<int, object> the custom roles (id, access, field_mode, view_mode, views), loaded once */
    private function customRolesOf(array $roleIds): Collection
    {
        $missing = array_values(array_diff($roleIds, array_keys($this->customRoleCache)));
        if ($missing !== []) {
            $views = DB::table('work_grid_role_visible_views')->whereIn('work_grid_role_id', $missing)->get()->groupBy('work_grid_role_id');
            foreach (DB::table('work_grid_roles')->whereIn('id', $missing)->get(['id', 'access', 'field_mode', 'view_mode']) as $role) {
                $role->id = (int) $role->id;
                $role->views = $views->get($role->id, collect())->pluck('work_grid_view_id')->map(fn ($id) => (int) $id)->all();
                $this->customRoleCache[$role->id] = $role;
            }
        }

        return collect($roleIds)->map(fn ($id) => $this->customRoleCache[$id] ?? null)->filter()->values();
    }

    /** View permissions: every grid on All views, the picked ones on Specific views */
    private static function roleSees(object $role, int $gridId): bool
    {
        return $role->view_mode !== 'specific' || in_array($gridId, $role->views, true);
    }

    /**
     * The grid's products (not deleted ones) with their status in `work_status` and the number
     * of filled columns in `filled`, narrowed by $search (SKU or product name) and $narrow (the
     * column header filters, WorkGridColumnQuery — on `products as p`).
     */
    public function rows(WorkGridView $view, string $search = '', ?\Closure $narrow = null): Builder
    {
        // a column whose attribute was deleted since doesn't count, or nothing could reach done
        $columnIds = Attribute::whereIn('id', $view->columnIds())->pluck('id')->all();
        $total = count($columnIds);

        $filled = DB::table('product_values')
            ->select('product_id', DB::raw('count(distinct attribute_id) as filled'))
            ->whereIn('attribute_id', $columnIds === [] ? [0] : $columnIds)
            ->whereNull('channel_id')
            ->whereNotNull('value')
            ->whereRaw("btrim(value) not in ('', '[]', '{}', 'null')")
            ->groupBy('product_id');

        $auto = $total === 0
            ? "'not_started'"
            : "case when coalesce(f.filled, 0) = 0 then 'not_started' when f.filled >= {$total} then 'done' else 'in_progress' end";

        $query = DB::table('products as p')
            ->leftJoinSub($filled, 'f', 'f.product_id', '=', 'p.id')
            ->leftJoin('work_grid_statuses as wgs', fn ($j) => $j->on('wgs.product_id', '=', 'p.id')->where('wgs.work_grid_view_id', $view->id))
            ->where('p.status', '!=', 'delete')
            ->select('p.id', 'p.sku', 'p.status', 'p.family_id', 'p.created_at', 'p.updated_at')
            ->selectRaw('coalesce(f.filled, 0) as filled')
            ->selectRaw('wgs.status as manual_status')
            ->selectRaw("coalesce(wgs.status, {$auto}) as work_status");

        $search = trim($search);
        if ($search !== '') {
            $like = '%'.$search.'%';
            $query->where(fn ($q) => $q->where('p.sku', 'ilike', $like)
                ->orWhereExists(fn ($e) => $e->from('product_values as pv')
                    ->join('attributes as a', 'a.id', '=', 'pv.attribute_id')
                    ->whereColumn('pv.product_id', 'p.id')
                    ->where('a.code', 'pname')
                    ->where('pv.value', 'ilike', $like)));
        }
        if ($narrow) {
            $narrow($query);
        }

        return $query;
    }

    /**
     * The grid's status of some products, worked out as rows() does (a status set by hand, else
     * by its filled columns) — for the "ALL" grid's column of each other grid's status.
     *
     * @param  list<int>  $productIds
     * @return array<int, array{status: string, manual: bool}> by product id
     */
    public function statusesFor(WorkGridView $view, array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        $columnIds = Attribute::whereIn('id', $view->columnIds())->pluck('id')->all();
        $total = count($columnIds);
        $filled = $total === 0 ? collect() : DB::table('product_values')
            ->whereIn('product_id', $productIds)
            ->whereIn('attribute_id', $columnIds)
            ->whereNull('channel_id')
            ->whereNotNull('value')
            ->whereRaw("btrim(value) not in ('', '[]', '{}', 'null')")
            ->groupBy('product_id')
            ->select('product_id', DB::raw('count(distinct attribute_id) as filled'))
            ->pluck('filled', 'product_id');
        $manual = DB::table('work_grid_statuses')->where('work_grid_view_id', $view->id)
            ->whereIn('product_id', $productIds)->pluck('status', 'product_id');

        $out = [];
        foreach ($productIds as $id) {
            $n = (int) ($filled[$id] ?? 0);
            $out[$id] = isset($manual[$id])
                ? ['status' => (string) $manual[$id], 'manual' => true]
                : ['status' => $total === 0 || $n === 0 ? 'not_started' : ($n >= $total ? 'done' : 'in_progress'), 'manual' => false];
        }

        return $out;
    }

    /**
     * The grid's status of the product in $productId, as an SQL expression (the same rule as
     * rows()), for filtering and sorting the "ALL" grid by another grid's status. Ids only go in.
     */
    public function statusSql(WorkGridView $view, string $productId): string
    {
        $columnIds = Attribute::whereIn('id', $view->columnIds())->pluck('id')->map(fn ($id) => (int) $id)->all();
        $total = count($columnIds);
        $auto = $total === 0 ? "'not_started'" : "(select case when count(distinct pv.attribute_id) = 0 then 'not_started'"
            ." when count(distinct pv.attribute_id) >= {$total} then 'done' else 'in_progress' end"
            ." from product_values as pv where pv.product_id = {$productId} and pv.attribute_id in (".implode(',', $columnIds).')'
            ." and pv.channel_id is null and pv.value is not null and btrim(pv.value) not in ('', '[]', '{}', 'null'))";

        return '(coalesce((select s.status from work_grid_statuses as s where s.work_grid_view_id = '.((int) $view->id)
            ." and s.product_id = {$productId}), {$auto}))";
    }

    /** @var array<string, array<int, string>> ecommerceStatuses() by grid and listings */
    private array $ecommerceStatusCache = [];

    /**
     * An E-Commerce grid's status of each product with a listing among $listingIds (the grid's
     * rows the user sees — WorkGridListings::completeListingIds()), a bundle counting for each
     * product in it: its rows are listings, so a product's one status sums up its listings. Each
     * listing: set by hand, else done. All done: done; all not started: not started; else in
     * progress. Products without one aren't in it: not started.
     *
     * @param  list<int>  $listingIds
     * @return array<int, string> product id => status
     */
    public function ecommerceStatuses(WorkGridView $view, array $listingIds): array
    {
        $key = $view->id.':'.md5(implode(',', $listingIds));
        if (isset($this->ecommerceStatusCache[$key])) {
            return $this->ecommerceStatusCache[$key];
        }
        $ids = '{'.implode(',', array_map('intval', $listingIds)).'}';
        $status = fn ($q) => $q->leftJoin('work_grid_listing_statuses as s', fn ($j) => $j->on('s.marketplace_listing_id', '=', 'l.id')
            ->where('s.work_grid_view_id', $view->id))
            ->whereRaw('l.id = any(?::bigint[])', [$ids])
            ->selectRaw("coalesce(s.status, 'done') as st");
        $own = $status(DB::table('marketplace_listings as l')->whereNotNull('l.product_id')->select('l.product_id'));
        $bundled = $status(DB::table('marketplace_listing_components as c')
            ->join('marketplace_listings as l', 'l.id', '=', 'c.marketplace_listing_id')->select('c.product_id'));

        return $this->ecommerceStatusCache[$key] = DB::query()->fromSub($own->unionAll($bundled), 'x')
            ->groupBy('x.product_id')
            ->selectRaw("x.product_id, case when bool_and(x.st = 'done') then 'done' when bool_and(x.st = 'not_started') then 'not_started' else 'in_progress' end as status")
            ->pluck('status', 'product_id')
            ->mapWithKeys(fn ($s, $id) => [(int) $id => (string) $s])
            ->all();
    }

    /**
     * ecommerceStatuses() of the product in $productId, as an SQL expression: the products done
     * and in progress as two id lists (Postgres hashes a long `= any(array)`). Ids only go in.
     *
     * @param  list<int>  $listingIds
     */
    public function ecommerceStatusSql(WorkGridView $view, string $productId, array $listingIds): string
    {
        $statuses = $this->ecommerceStatuses($view, $listingIds);
        $list = fn (string $status) => "'{".implode(',', array_keys(array_filter($statuses, fn ($s) => $s === $status)))."}'::bigint[]";

        return "(case when {$productId} = any({$list('done')}) then 'done'"
            ." when {$productId} = any({$list('in_progress')}) then 'in_progress' else 'not_started' end)";
    }

    /**
     * An E-Commerce grid's status of some products (ecommerceStatuses()), for the "ALL" grid's column.
     *
     * @param  list<int>  $productIds
     * @param  list<int>  $listingIds
     * @return array<int, array{status: string, manual: bool}> by product id
     */
    public function ecommerceStatusesFor(WorkGridView $view, array $productIds, array $listingIds): array
    {
        $statuses = $this->ecommerceStatuses($view, $listingIds);
        $out = [];
        foreach ($productIds as $id) {
            $out[$id] = ['status' => $statuses[(int) $id] ?? 'not_started', 'manual' => false];
        }

        return $out;
    }

    /**
     * The "ALL" grid's overall status from each grid's status (as $statuses, SQL expressions):
     * all done: done; all not started: not started; else in progress — each worked out once.
     *
     * @param  list<string>  $statuses
     */
    public function overallStatusSql(array $statuses): string
    {
        if ($statuses === []) {
            return "'not_started'";
        }
        $values = implode(', ', array_map(fn (string $s) => "({$s})", $statuses));

        return "(select case when bool_and(v.s = 'done') then 'done' when bool_and(v.s = 'not_started') then 'not_started'"
            ." else 'in_progress' end from (values {$values}) as v(s))";
    }

    /** overallStatusSql()'s rule, on statuses worked out already */
    public static function overallStatus(array $statuses): string
    {
        $statuses = array_values($statuses);
        if ($statuses === [] || count(array_filter($statuses, fn ($s) => $s === 'not_started')) === count($statuses)) {
            return 'not_started';
        }

        return count(array_filter($statuses, fn ($s) => $s === 'done')) === count($statuses) ? 'done' : 'in_progress';
    }

    /** @return array{all: int, not_started: int, in_progress: int, done: int} */
    public function counts(WorkGridView $view, string $search = '', ?\Closure $narrow = null): array
    {
        $byStatus = DB::query()->fromSub($this->rows($view, $search, $narrow), 'r')
            ->select('work_status', DB::raw('count(*) as n'))
            ->groupBy('work_status')
            ->pluck('n', 'work_status');

        $counts = ['all' => (int) $byStatus->sum()];
        foreach (WorkGridView::STATUSES as $status) {
            $counts[$status] = (int) ($byStatus[$status] ?? 0);
        }

        return $counts;
    }
}
