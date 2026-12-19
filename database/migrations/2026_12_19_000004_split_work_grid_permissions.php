<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Work grids: the role page's single "edit" permission splits in three —
 * manage_work_grids (Can manage on every grid; was edit_work_grids), edit_work_status and
 * edit_work_data (the default level on a grid whose Advanced permissions were never set: Can
 * edit, for the status / the field values). Status and data go to the roles that can edit
 * products. Only inserts and renames rows — no permissions:sync (it deletes rows).
 */
return new class extends Migration
{
    public function up(): void
    {
        $managers = DB::table('role_permissions')->where('resource', 'work_grids')->where('action', 'edit_work_grids')->pluck('role_id');
        foreach ($managers as $roleId) {
            DB::table('role_permissions')->updateOrInsert(
                ['role_id' => $roleId, 'resource' => 'work_grids', 'action' => 'manage_work_grids'],
                ['granted' => true],
            );
        }
        DB::table('role_permissions')->where('resource', 'work_grids')->whereIn('action', ['edit_work_grids', 'edit_work_status'])->delete();

        $editors = DB::table('role_permissions')->where('resource', 'products')->where('action', 'edit_products')
            ->where('granted', true)->pluck('role_id')->unique();
        foreach ($editors as $roleId) {
            foreach (['edit_work_status', 'edit_work_data'] as $action) {
                DB::table('role_permissions')->updateOrInsert(
                    ['role_id' => $roleId, 'resource' => 'work_grids', 'action' => $action],
                    ['granted' => true],
                );
            }
        }

        $roleIds = $managers->merge($editors)->unique()->values();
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
        DB::table('role_permissions')->where('resource', 'work_grids')->where('action', 'manage_work_grids')->update(['action' => 'edit_work_grids']);
        DB::table('role_permissions')->where('resource', 'work_grids')->whereIn('action', ['edit_work_status', 'edit_work_data'])->delete();
    }
};
