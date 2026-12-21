<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Advanced permissions › View permissions (a view = one work grid tab): All views or Specific views.
 *
 * - System roles: work_grid_system_role_settings.view_mode; no row = 'specific', as before this
 *   migration (the grids ticked in work_grid_role_scope_views).
 * - Custom roles: work_grid_roles.view_mode, 'all' for every existing role so nothing changes; with
 *   'specific', only the grids in work_grid_role_visible_views (their table level still applies).
 *
 * See WorkGridService::systemScopeFor() / visibleCustomRows().
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_grid_system_role_settings', function (Blueprint $table) {
            $table->foreignId('role_id')->primary()->constrained('roles')->cascadeOnDelete();
            $table->string('view_mode', 16)->default('specific');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('work_grid_roles', function (Blueprint $table) {
            $table->string('view_mode', 16)->default('all');
        });

        Schema::create('work_grid_role_visible_views', function (Blueprint $table) {
            $table->foreignId('work_grid_role_id')->constrained('work_grid_roles')->cascadeOnDelete();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->primary(['work_grid_role_id', 'work_grid_view_id']);
            $table->index('work_grid_view_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_grid_role_visible_views');
        Schema::table('work_grid_roles', function (Blueprint $table) {
            $table->dropColumn('view_mode');
        });
        Schema::dropIfExists('work_grid_system_role_settings');
    }
};
