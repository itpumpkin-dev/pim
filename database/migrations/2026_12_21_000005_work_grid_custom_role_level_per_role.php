<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced permissions, Lark Base style: a custom role has ONE table level (access) and ONE set of
 * field permissions (field_mode + work_grid_role_fields) for the product table, and View
 * permissions pick the work grids (views) it sees. Before, both were per grid
 * (work_grid_role_view, work_grid_field_permissions); those go.
 *
 * Every existing role keeps what it could do: its level is the highest it had in a grid; it sees
 * just the grids it had a level in (Specific views, and of those only the picked ones if it was
 * on Specific views already); its fields are all of them if every grid gave all, else the ticks of
 * every grid together plus the columns of the grids that gave all.
 */
return new class extends Migration
{
    private const LEVELS = ['none' => 0, 'view' => 1, 'edit' => 2, 'manage' => 3];

    public function up(): void
    {
        Schema::table('work_grid_roles', function (Blueprint $table) {
            $table->string('access', 16)->default('none');
            $table->string('field_mode', 16)->default('all');
        });
        Schema::create('work_grid_role_fields', function (Blueprint $table) {
            $table->foreignId('work_grid_role_id')->constrained('work_grid_roles')->cascadeOnDelete();
            $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
            $table->boolean('can_view')->default(false);
            $table->boolean('can_add')->default(false);
            $table->boolean('can_edit')->default(false);
            $table->primary(['work_grid_role_id', 'attribute_id']);
        });

        $columns = DB::table('work_grid_views')->pluck('columns', 'id')
            ->map(fn ($c) => array_map('intval', json_decode($c ?? '[]', true) ?: []));
        $entries = DB::table('work_grid_role_view')->where('access', '!=', 'none')->get()->groupBy('work_grid_role_id');
        $ticks = DB::table('work_grid_field_permissions')->get()->groupBy(fn ($t) => $t->work_grid_role_id.'|'.$t->work_grid_view_id);

        foreach (DB::table('work_grid_roles')->get() as $role) {
            $mine = $entries->get($role->id, collect());
            $access = $mine->reduce(fn ($best, $e) => self::LEVELS[$e->access] > self::LEVELS[$best] ? $e->access : $best, 'none');
            $grids = $mine->pluck('work_grid_view_id')->map(fn ($id) => (int) $id)->all();
            if ($role->view_mode === 'specific') {
                $picked = DB::table('work_grid_role_visible_views')->where('work_grid_role_id', $role->id)->pluck('work_grid_view_id')->map(fn ($id) => (int) $id)->all();
                $grids = array_values(array_intersect($grids, $picked));
            }
            $allFields = $mine->every(fn ($e) => $e->access === 'manage' || $e->field_mode !== 'custom');

            $fields = [];
            if (! $allFields) {
                foreach ($mine as $e) {
                    $writes = self::LEVELS[$e->access] >= self::LEVELS['edit'];
                    $rows = $e->access === 'manage' || $e->field_mode !== 'custom'
                        ? collect($columns->get($e->work_grid_view_id, []))->map(fn ($id) => (object) ['attribute_id' => $id, 'can_view' => true, 'can_add' => $writes, 'can_edit' => $writes])
                        : $ticks->get($role->id.'|'.$e->work_grid_view_id, collect());
                    foreach ($rows as $t) {
                        $id = (int) $t->attribute_id;
                        $f = $fields[$id] ?? ['view' => false, 'add' => false, 'edit' => false];
                        $fields[$id] = ['view' => $f['view'] || (bool) $t->can_view, 'add' => $f['add'] || (bool) $t->can_add, 'edit' => $f['edit'] || (bool) $t->can_edit];
                    }
                }
            }

            DB::table('work_grid_roles')->where('id', $role->id)->update([
                'access' => $access,
                'field_mode' => $allFields ? 'all' : 'custom',
                'view_mode' => 'specific',
            ]);
            DB::table('work_grid_role_visible_views')->where('work_grid_role_id', $role->id)->delete();
            DB::table('work_grid_role_visible_views')->insert(array_map(fn ($id) => ['work_grid_role_id' => $role->id, 'work_grid_view_id' => $id], $grids));
            $live = DB::table('attributes')->whereIn('id', array_keys($fields) ?: [0])->pluck('id')->flip();
            $rows = collect($fields)->filter(fn ($f, $id) => isset($live[$id]))->map(fn ($f, $id) => [
                'work_grid_role_id' => $role->id, 'attribute_id' => $id, 'can_view' => $f['view'], 'can_add' => $f['add'], 'can_edit' => $f['edit'],
            ])->values()->all();
            foreach (array_chunk($rows, 500) as $chunk) {
                DB::table('work_grid_role_fields')->insert($chunk);
            }
        }

        Schema::dropIfExists('work_grid_field_permissions');
        Schema::dropIfExists('work_grid_role_view');
    }

    public function down(): void
    {
        Schema::create('work_grid_role_view', function (Blueprint $table) {
            $table->foreignId('work_grid_role_id')->constrained('work_grid_roles')->cascadeOnDelete();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->string('access', 16)->default('view');
            $table->string('field_mode', 16)->default('all');
            $table->primary(['work_grid_role_id', 'work_grid_view_id']);
        });
        Schema::create('work_grid_field_permissions', function (Blueprint $table) {
            $table->foreignId('work_grid_role_id')->constrained('work_grid_roles')->cascadeOnDelete();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->foreignId('attribute_id')->constrained('attributes')->cascadeOnDelete();
            $table->boolean('can_view')->default(false);
            $table->boolean('can_add')->default(false);
            $table->boolean('can_edit')->default(false);
            $table->primary(['work_grid_role_id', 'work_grid_view_id', 'attribute_id']);
        });

        // each role's level on every grid it sees, its field ticks on each of those grids
        $gridIds = DB::table('work_grid_views')->pluck('id');
        foreach (DB::table('work_grid_roles')->where('access', '!=', 'none')->get() as $role) {
            $grids = $role->view_mode === 'specific'
                ? DB::table('work_grid_role_visible_views')->where('work_grid_role_id', $role->id)->pluck('work_grid_view_id')
                : $gridIds;
            $ticks = DB::table('work_grid_role_fields')->where('work_grid_role_id', $role->id)->get();
            foreach ($grids as $gridId) {
                DB::table('work_grid_role_view')->insert(['work_grid_role_id' => $role->id, 'work_grid_view_id' => $gridId, 'access' => $role->access, 'field_mode' => $role->field_mode]);
                if ($role->field_mode === 'custom') {
                    DB::table('work_grid_field_permissions')->insert($ticks->map(fn ($t) => [
                        'work_grid_role_id' => $role->id, 'work_grid_view_id' => $gridId, 'attribute_id' => $t->attribute_id,
                        'can_view' => $t->can_view, 'can_add' => $t->can_add, 'can_edit' => $t->can_edit,
                    ])->all());
                }
            }
        }

        Schema::dropIfExists('work_grid_role_fields');
        Schema::table('work_grid_roles', function (Blueprint $table) {
            $table->dropColumn(['access', 'field_mode']);
        });
    }
};
