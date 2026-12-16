<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * `vendors.view_history` gates the History tab of the vendor edit page
     * (VendorController::history). Granted to every role that already holds
     * `categories.view_history` — the same source the other catalog masters'
     * view_history backfills copy from. Only inserts rows; no
     * `permissions:sync` needed (it also deletes rows).
     */
    public function up(): void
    {
        $roleIds = DB::table('role_permissions')
            ->where('resource', 'categories')
            ->where('action', 'view_history')
            ->where('granted', true)
            ->pluck('role_id')
            ->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->updateOrInsert(
                ['role_id' => $roleId, 'resource' => 'vendors', 'action' => 'view_history'],
                ['granted' => true],
            );
        }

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
        DB::table('role_permissions')->where('resource', 'vendors')->where('action', 'view_history')->delete();
    }
};
