<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The Marketplace menu (Product Master, Product Matching, Category Mapping, Listing Sync, Push
 * History, Export) and the Catalog › Management hub were gated by `products.list_products`, so
 * anyone who could list products saw them too. They now have their own permissions —
 * `marketplace.list_marketplace` and `management.view_management` (routes/catalog.php). Every role
 * holding `products.list_products` gets both, so nobody loses a page they had; take them off a
 * role on the Roles page to hide those menus. Insert-only: no `permissions:sync` needed.
 */
return new class extends Migration
{
    private const NEW = [
        ['marketplace', 'list_marketplace'],
        ['management', 'view_management'],
    ];

    public function up(): void
    {
        $roleIds = DB::table('role_permissions')
            ->where('resource', 'products')
            ->where('action', 'list_products')
            ->where('granted', true)
            ->pluck('role_id')
            ->unique()
            ->values();

        foreach ($roleIds as $roleId) {
            foreach (self::NEW as [$resource, $action]) {
                $exists = DB::table('role_permissions')
                    ->where(['role_id' => $roleId, 'resource' => $resource, 'action' => $action])
                    ->exists();
                if (! $exists) {
                    DB::table('role_permissions')->insert(['role_id' => $roleId, 'resource' => $resource, 'action' => $action, 'granted' => true]);
                }
            }
        }

        SessionInvalidator::users($this->usersOf($roleIds));
    }

    public function down(): void
    {
        $roleIds = DB::table('role_permissions')
            ->whereIn('resource', ['marketplace', 'management'])
            ->pluck('role_id')
            ->unique()
            ->values();

        foreach (self::NEW as [$resource, $action]) {
            DB::table('role_permissions')->where('resource', $resource)->where('action', $action)->delete();
        }

        SessionInvalidator::users($this->usersOf($roleIds));
    }

    private function usersOf($roleIds)
    {
        return DB::table('user_role')->whereIn('role_id', $roleIds)->pluck('user_id')
            ->merge(
                DB::table('role_user_group')
                    ->join('user_group_user', 'role_user_group.group_id', '=', 'user_group_user.group_id')
                    ->whereIn('role_user_group.role_id', $roleIds)
                    ->pluck('user_group_user.user_id')
            )
            ->unique()
            ->values();
    }
};
