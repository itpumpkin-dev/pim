<?php

namespace App\Services\Catalog;

use App\Models\Attribute;
use App\Models\User;
use App\Models\WorkGridView;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Who sees which work grid, and each product's work status in one.
 *
 * Status: the one set by hand (work_grid_statuses), else worked out from the grid's columns —
 * none filled = not_started, all filled = done, some = in_progress. A value counts as filled
 * when it isn't blank or an empty JSON list, in any language (channel-less values only, like
 * the product list).
 */
class WorkGridService
{
    /** Builders (edit_work_grids) see every grid; others the ones shared with no role or one of theirs. */
    public function visibleTo(User $user): Collection
    {
        $query = WorkGridView::query()->with('roles:id,label')->orderBy('position')->orderBy('id');
        if (! $user->hasPermission('work_grids', 'edit_work_grids')) {
            $roleIds = $this->roleIdsOf($user);
            $query->where(fn ($q) => $q->whereDoesntHave('roles')
                ->orWhereHas('roles', fn ($r) => $r->whereIn('roles.id', $roleIds)));
        }

        return $query->get();
    }

    public function canSee(User $user, WorkGridView $view): bool
    {
        return $this->visibleTo($user)->contains('id', $view->id);
    }

    /** @return list<int> the user's active roles, direct and through active user groups */
    public function roleIdsOf(User $user): array
    {
        $direct = $user->roles()->where('roles.is_active', true)->pluck('roles.id');
        $viaGroups = DB::table('user_group_user')
            ->join('user_groups', 'user_groups.id', '=', 'user_group_user.group_id')
            ->join('role_user_group', 'role_user_group.group_id', '=', 'user_groups.id')
            ->join('roles', 'roles.id', '=', 'role_user_group.role_id')
            ->where('user_group_user.user_id', $user->id)
            ->where('user_groups.is_active', true)
            ->where('roles.is_active', true)
            ->pluck('roles.id');

        return $direct->merge($viaGroups)->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /**
     * The grid's products (not deleted ones) with their status in `work_status` and the number
     * of filled columns in `filled`, narrowed by $search (SKU or product name).
     */
    public function rows(WorkGridView $view, string $search = ''): Builder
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

        return $query;
    }

    /** @return array{all: int, not_started: int, in_progress: int, done: int} */
    public function counts(WorkGridView $view, string $search = ''): array
    {
        $byStatus = DB::query()->fromSub($this->rows($view, $search), 'r')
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
