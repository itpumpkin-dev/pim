<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Work grids custom role members now also get the products menu (View only → list and view,
 * Can edit → edit page). Their cached permissions predate that: sign them in again.
 */
return new class extends Migration
{
    public function up(): void
    {
        SessionInvalidator::users(DB::table('work_grid_role_user')->distinct()->pluck('user_id'));
    }

    public function down(): void
    {
        SessionInvalidator::users(DB::table('work_grid_role_user')->distinct()->pluck('user_id'));
    }
};
