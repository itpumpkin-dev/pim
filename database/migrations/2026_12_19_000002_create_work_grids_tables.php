<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work grids ("ตารางงานแผนก"): saved grid views over the products, like Lark Base views — each
 * shows a set of attribute columns (Customize Field), is seen by the roles it is shared with
 * (none = everyone who can open the page), and tracks a work status per product
 * (not_started / in_progress / done): worked out from how many of its columns are filled,
 * unless someone set it by hand (work_grid_statuses holds only those).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_grid_views', function (Blueprint $table) {
            $table->id();
            $table->string('name', 150);
            // attribute ids in column order
            $table->jsonb('columns')->default('[]');
            $table->integer('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('work_grid_view_role', function (Blueprint $table) {
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->primary(['work_grid_view_id', 'role_id']);
        });

        Schema::create('work_grid_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->string('status', 20);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['work_grid_view_id', 'product_id']);
        });

        // the page: whoever can list products; set a status: whoever can edit them; build
        // grids (columns, sharing, delete): whoever can change roles. Only inserts rows —
        // no permissions:sync (it deletes rows).
        $grants = [
            ['products', 'list_products', ['list_work_grids']],
            ['products', 'edit_products', ['edit_work_status']],
            ['roles', 'edit_roles', ['create_work_grids', 'edit_work_grids', 'delete_work_grids']],
        ];
        $touched = collect();
        foreach ($grants as [$resource, $action, $actions]) {
            $roleIds = DB::table('role_permissions')->where('resource', $resource)->where('action', $action)
                ->where('granted', true)->pluck('role_id')->unique();
            foreach ($roleIds as $roleId) {
                foreach ($actions as $newAction) {
                    DB::table('role_permissions')->updateOrInsert(
                        ['role_id' => $roleId, 'resource' => 'work_grids', 'action' => $newAction],
                        ['granted' => true],
                    );
                }
            }
            $touched = $touched->merge($roleIds);
        }

        $roleIds = $touched->unique()->values();
        $userIds = DB::table('user_role')->whereIn('role_id', $roleIds)->pluck('user_id')
            ->merge(
                DB::table('role_user_group')
                    ->join('user_group_user', 'role_user_group.group_id', '=', 'user_group_user.group_id')
                    ->whereIn('role_user_group.role_id', $roleIds)
                    ->pluck('user_group_user.user_id')
            )
            ->unique()
            ->values();

        SessionInvalidator::users($userIds);
    }

    public function down(): void
    {
        Schema::dropIfExists('work_grid_statuses');
        Schema::dropIfExists('work_grid_view_role');
        Schema::dropIfExists('work_grid_views');
        DB::table('role_permissions')->where('resource', 'work_grids')->delete();
    }
};
