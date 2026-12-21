<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced permissions › System roles: "only the chosen work grids". A role with a row in
 * work_grid_role_scopes sees (by list_work_grids) only the grids in work_grid_role_scope_views;
 * a role without one sees every grid, as before. See WorkGridService::systemScopeFor().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_grid_role_scopes', function (Blueprint $table) {
            $table->foreignId('role_id')->primary()->constrained('roles')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('work_grid_role_scope_views', function (Blueprint $table) {
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->primary(['role_id', 'work_grid_view_id']);
            $table->index('work_grid_view_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_grid_role_scope_views');
        Schema::dropIfExists('work_grid_role_scopes');
    }
};
