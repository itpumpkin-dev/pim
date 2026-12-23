<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\WorkGridView;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * The "ALL" work grid (ตารางงานแผนก): every attribute as a column, owned by an Administrator.
 * Administrators manage every grid (work_grids.manage_work_grids), so they see it right away;
 * other roles reach it by the role page / Advanced permissions as usual.
 *
 *   php artisan db:seed --class=WorkGridAllSeeder --force
 *
 * Safe to run again on every deploy: it never makes a second "ALL" grid. Re-running keeps the
 * grid's column order, drops deleted attributes and appends the attributes added since.
 */
class WorkGridAllSeeder extends Seeder
{
    public const NAME = WorkGridView::ALL_NAME;

    public function run(): void
    {
        $attributeIds = DB::table('attributes')->whereNull('deleted_at')->orderBy('id')->pluck('id')
            ->map(fn ($id) => (int) $id)->all();
        $ownerId = $this->administratorId();

        $view = WorkGridView::where('name', self::NAME)->orderBy('id')->first();
        if (! $view) {
            WorkGridView::create([
                'name' => self::NAME,
                'columns' => $attributeIds,
                // first in the grid list
                'position' => (int) WorkGridView::min('position') - 1,
                'created_by' => $ownerId,
                'updated_by' => $ownerId,
            ]);
            $this->command?->info('Work grid "'.self::NAME.'" created with '.count($attributeIds).' columns.');

            return;
        }

        $alive = array_flip($attributeIds);
        $kept = array_values(array_filter($view->columnIds(), fn ($id) => isset($alive[$id])));
        $columns = array_values(array_unique([...$kept, ...array_diff($attributeIds, $kept)]));
        if ($columns !== $view->columnIds()) {
            $view->update(['columns' => $columns, 'updated_by' => $ownerId ?? $view->updated_by]);
        }
        $this->command?->info('Work grid "'.self::NAME.'" already exists — '.count($columns).' columns.');
    }

    /** The first active user holding the Administrator role (null if there is none yet). */
    private function administratorId(): ?int
    {
        $id = DB::table('user_role')
            ->join('roles', 'roles.id', '=', 'user_role.role_id')
            ->join('users', 'users.id', '=', 'user_role.user_id')
            ->where('roles.label', Role::ADMINISTRATOR_LABEL)
            ->where('roles.is_active', true)
            ->whereNull('roles.deleted_at')
            ->orderBy('users.id')
            ->value('users.id');

        return $id === null ? null : (int) $id;
    }
}
