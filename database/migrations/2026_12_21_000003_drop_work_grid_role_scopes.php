<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced permissions › System roles: a system role now sees only the grids ticked for it in
 * work_grid_role_scope_views — none until one is — so the "only the chosen work grids" switch
 * (work_grid_role_scopes) is gone. See WorkGridService::systemScopeFor().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('work_grid_role_scopes');
    }

    public function down(): void
    {
        Schema::create('work_grid_role_scopes', function (Blueprint $table) {
            $table->foreignId('role_id')->primary()->constrained('roles')->cascadeOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }
};
