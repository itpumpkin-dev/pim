<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced permissions › Record permissions of a custom role (Lark Base style): besides seeing all
 * records, whether its members may add records (create / duplicate products) and delete them.
 * Only with Can edit or Can manage (Can manage always may); off for every existing role, as before.
 *
 * Can manage members get the two new derived permissions (work_grids.create_products /
 * delete_products) right away, but their permission list is cached (server and client) per
 * permissions_version — so every custom role member gets a fresh one (and signs in again).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_grid_roles', function (Blueprint $table) {
            $table->boolean('can_add_records')->default(false);
            $table->boolean('can_delete_records')->default(false);
        });

        SessionInvalidator::users(DB::table('work_grid_role_user')->distinct()->pluck('user_id')->map(fn ($id) => (int) $id)->all());
    }

    public function down(): void
    {
        Schema::table('work_grid_roles', function (Blueprint $table) {
            $table->dropColumn(['can_add_records', 'can_delete_records']);
        });
    }
};
