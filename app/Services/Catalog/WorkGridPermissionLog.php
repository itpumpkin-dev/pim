<?php

namespace App\Services\Catalog;

use App\Models\Attribute;
use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkGridRole;
use App\Models\WorkGridView;
use Illuminate\Support\Facades\DB;

/**
 * The history of Advanced permissions (its "ประวัติการแก้ไข" tab), kept in audit_logs: what a save
 * changed in each custom role (made / changed / deleted), in each system role's View permissions,
 * and in a grid's fields (Customize Field). Values are stored by name (role, user, grid, attribute
 * code) as they were then, and only what changed — a role's fields only the ones whose ticks moved.
 */
class WorkGridPermissionLog
{
    public const ROLE_CREATED = 'work_grid_role_created';

    public const ROLE_UPDATED = 'work_grid_role_updated';

    public const ROLE_DELETED = 'work_grid_role_deleted';

    public const SYSTEM_VIEWS = 'work_grid_system_views';

    public const COLUMNS = 'work_grid_columns';

    public const GRID_CREATED = 'work_grid_created';

    public const GRID_UPDATED = 'work_grid_updated';

    public const GRID_DELETED = 'work_grid_deleted';

    public const EVENTS = [
        self::ROLE_CREATED, self::ROLE_UPDATED, self::ROLE_DELETED, self::SYSTEM_VIEWS, self::COLUMNS,
        self::GRID_CREATED, self::GRID_UPDATED, self::GRID_DELETED,
    ];

    /**
     * Everything a save may change, by name.
     *
     * @return array{roles: array<int, array<string, mixed>>, system: array<int, array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $codes = Attribute::pluck('code', 'id');
        $gridNames = WorkGridView::pluck('name', 'id');
        $userNames = User::get(['id', 'username', 'first_name', 'last_name'])
            ->mapWithKeys(fn (User $u) => [$u->id => trim("{$u->first_name} {$u->last_name}") ?: $u->username]);
        $members = DB::table('work_grid_role_user')->get()->groupBy('work_grid_role_id');
        $views = DB::table('work_grid_role_visible_views')->get()->groupBy('work_grid_role_id');
        $fields = DB::table('work_grid_role_fields')->get()->groupBy('work_grid_role_id');
        $names = fn ($rows, string $key, $map) => collect($rows)->map(fn ($row) => $map[$row->{$key}] ?? '#'.$row->{$key})->sort()->values()->all();

        $roles = [];
        foreach (WorkGridRole::orderBy('id')->get() as $role) {
            $roles[$role->id] = [
                'name' => $role->name,
                'access' => $role->access,
                'field_mode' => $role->field_mode,
                'can_add_records' => (bool) $role->can_add_records,
                'can_delete_records' => (bool) $role->can_delete_records,
                'view_mode' => $role->view_mode,
                'views' => $role->view_mode === 'specific' ? $names($views->get($role->id, []), 'work_grid_view_id', $gridNames) : [],
                'members' => $names($members->get($role->id, []), 'user_id', $userNames),
                // only on Custom: code => "view,add,edit" (what is ticked)
                'fields' => $role->field_mode === 'custom' ? collect($fields->get($role->id, []))
                    ->mapWithKeys(fn ($f) => [($codes[$f->attribute_id] ?? '#'.$f->attribute_id) => self::ticks($f)])
                    ->filter()->sortKeys()->all() : [],
            ];
        }

        $modes = DB::table('work_grid_system_role_settings')->pluck('view_mode', 'role_id');
        $scope = DB::table('work_grid_role_scope_views')->get()->groupBy('role_id');
        $system = [];
        foreach (Role::whereIn('id', $modes->keys()->merge($scope->keys())->unique())->get(['id', 'label']) as $role) {
            $system[$role->id] = [
                'name' => $role->label,
                'view_mode' => $modes[$role->id] ?? 'specific',
                'grids' => $names($scope->get($role->id, []), 'work_grid_view_id', $gridNames),
            ];
        }

        return ['roles' => $roles, 'system' => $system];
    }

    /** Records what changed between two snapshots: one entry per role that changed. */
    public function record(array $before, array $after): void
    {
        foreach ($after['roles'] as $id => $role) {
            if (! isset($before['roles'][$id])) {
                AuditLog::record(self::ROLE_CREATED, self::role($id), null, array_filter($role, fn ($v) => $v !== [] && $v !== null));
            } elseif ($change = self::diff($before['roles'][$id], $role)) {
                AuditLog::record(self::ROLE_UPDATED, self::role($id), ...$change);
            }
        }
        foreach (array_diff_key($before['roles'], $after['roles']) as $id => $role) {
            AuditLog::record(self::ROLE_DELETED, self::role($id), ['name' => $role['name'], 'members' => $role['members']], null);
        }
        foreach ($after['system'] as $id => $role) {
            $was = $before['system'][$id] ?? ['name' => $role['name'], 'view_mode' => 'specific', 'grids' => []];
            if ($change = self::diff($was, $role)) {
                AuditLog::record(self::SYSTEM_VIEWS, (new Role)->forceFill(['id' => $id]), ...$change);
            }
        }
    }

    /** Customize Field: the fields added to and removed from a grid. */
    public function columns(WorkGridView $view, array $oldIds, array $newIds): void
    {
        $added = array_values(array_diff($newIds, $oldIds));
        $removed = array_values(array_diff($oldIds, $newIds));
        if ($added === [] && $removed === []) {
            return;
        }
        $codes = Attribute::whereIn('id', array_merge($added, $removed))->pluck('code', 'id');
        $named = fn (array $ids) => array_map(fn ($id) => $codes[$id] ?? '#'.$id, $ids);
        AuditLog::record(
            self::COLUMNS,
            $view,
            ['name' => $view->name, 'columns' => $named($removed)],
            ['name' => $view->name, 'columns' => $named($added), 'count' => count($newIds)],
        );
    }

    /** A grid made: its name, what its rows are, and its fields (codes, in order). */
    public function gridCreated(WorkGridView $view): void
    {
        AuditLog::record(self::GRID_CREATED, $view, null, [
            'name' => $view->name,
            'kind' => $view->is_ecommerce ? 'ecommerce' : 'products',
            'columns' => self::codes($view->columnIds()),
        ]);
    }

    /** A grid renamed (nothing is recorded when the name stays). */
    public function gridRenamed(WorkGridView $view, string $oldName): void
    {
        if ($oldName === $view->name) {
            return;
        }
        AuditLog::record(self::GRID_UPDATED, $view, ['name' => $oldName], ['name' => $view->name]);
    }

    /** A grid deleted: what it was, as it was then (call before deleting it). */
    public function gridDeleted(WorkGridView $view): void
    {
        AuditLog::record(self::GRID_DELETED, $view, [
            'name' => $view->name,
            'kind' => $view->is_ecommerce ? 'ecommerce' : 'products',
            'count' => count($view->columnIds()),
        ], null);
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    private static function codes(array $ids): array
    {
        $codes = Attribute::whereIn('id', $ids)->pluck('code', 'id');

        return array_map(fn ($id) => $codes[$id] ?? '#'.$id, $ids);
    }

    /**
     * The history, newest first: everything for Manage Work Grids; a grid manager sees their
     * roles (made or in) and grids, and what they did themselves.
     *
     * @param  array{grids: list<int>, assignable: list<int>}|null  $scope
     * @return array{entries: list<array<string, mixed>>, has_more: bool}
     */
    public function history(User $user, ?array $scope, int $page, int $perPage = 50): array
    {
        $query = AuditLog::with('user:id,username,first_name,last_name')
            ->whereIn('event', self::EVENTS)
            ->when($scope, function ($q) use ($user, $scope) {
                $roleIds = WorkGridRole::where('created_by', $user->id)->pluck('id')
                    ->merge(DB::table('work_grid_role_user')->where('user_id', $user->id)->pluck('work_grid_role_id'))
                    ->map(fn ($id) => (int) $id)->unique()->values()->all();
                $q->where(fn ($q) => $q
                    ->where('user_id', $user->id)
                    ->orWhere(fn ($q) => $q->where('auditable_type', (new WorkGridRole)->getMorphClass())->whereIn('auditable_id', $roleIds ?: [0]))
                    ->orWhere(fn ($q) => $q->where('auditable_type', (new WorkGridView)->getMorphClass())->whereIn('auditable_id', $scope['grids'] ?: [0])));
            })
            ->orderByDesc('id');
        $rows = $query->skip(($page - 1) * $perPage)->take($perPage + 1)->get();

        return [
            'entries' => $rows->take($perPage)->map(fn (AuditLog $log) => [
                'id' => $log->id,
                'event' => $log->event,
                'at' => $log->created_at?->toIso8601String(),
                'user' => $log->user ? (trim("{$log->user->first_name} {$log->user->last_name}") ?: $log->user->username) : null,
                'old' => $log->old_values ?? (object) [],
                'new' => $log->new_values ?? (object) [],
            ])->values()->all(),
            'has_more' => $rows->count() > $perPage,
        ];
    }

    private static function role(int $id): WorkGridRole
    {
        return (new WorkGridRole)->forceFill(['id' => $id]);
    }

    private static function ticks(object $f): string
    {
        return implode(',', array_keys(array_filter(['view' => (bool) $f->can_view, 'add' => (bool) $f->can_add, 'edit' => (bool) $f->can_edit])));
    }

    /**
     * What changed: [old, new] of the keys that differ (the name always, to show which role),
     * a role's fields only the ones whose ticks moved; null when nothing did.
     *
     * @return array{0: array<string, mixed>, 1: array<string, mixed>}|null
     */
    private static function diff(array $old, array $new): ?array
    {
        $was = ['name' => $old['name']];
        $now = ['name' => $new['name']];
        $changed = false;
        foreach (array_keys($old + $new) as $key) {
            if ($key === 'fields') {
                $codes = array_unique(array_merge(array_keys($old['fields'] ?? []), array_keys($new['fields'] ?? [])));
                $moved = array_values(array_filter($codes, fn ($c) => ($old['fields'][$c] ?? '') !== ($new['fields'][$c] ?? '')));
                if ($moved !== []) {
                    sort($moved);
                    $was['fields'] = array_combine($moved, array_map(fn ($c) => $old['fields'][$c] ?? '', $moved));
                    $now['fields'] = array_combine($moved, array_map(fn ($c) => $new['fields'][$c] ?? '', $moved));
                    $changed = true;
                }

                continue;
            }
            if (($old[$key] ?? null) !== ($new[$key] ?? null)) {
                $was[$key] = $old[$key] ?? null;
                $now[$key] = $new[$key] ?? null;
                $changed = true;
            }
        }

        return $changed ? [$was, $now] : null;
    }
}
