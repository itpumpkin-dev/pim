<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Work grids' Advanced permissions, Lark Base style. System roles are the PIM's own roles: what
 * they get comes from the role page. Custom roles are made in the dialog: users are put in them
 * one by one, and each sets per grid a table level (manage / edit / view / none) and which of
 * the grid's fields it views, adds (fills an empty value) and edits — all of them, or the ones
 * ticked. A user in any custom role gets their custom roles' permissions, not the role page's.
 * The phase-1 "grid shared with roles" table goes: custom roles replace it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::dropIfExists('work_grid_view_role');

        Schema::create('work_grid_roles', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('work_grid_role_user', function (Blueprint $table) {
            $table->foreignId('work_grid_role_id')->constrained('work_grid_roles')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->primary(['work_grid_role_id', 'user_id']);
            $table->index('user_id');
        });

        Schema::create('work_grid_role_view', function (Blueprint $table) {
            $table->foreignId('work_grid_role_id')->constrained('work_grid_roles')->cascadeOnDelete();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->string('access', 10)->default('view');
            $table->string('field_mode', 10)->default('all');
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
    }

    public function down(): void
    {
        Schema::dropIfExists('work_grid_field_permissions');
        Schema::dropIfExists('work_grid_role_view');
        Schema::dropIfExists('work_grid_role_user');
        Schema::dropIfExists('work_grid_roles');

        Schema::create('work_grid_view_role', function (Blueprint $table) {
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->foreignId('role_id')->constrained('roles')->cascadeOnDelete();
            $table->primary(['work_grid_view_id', 'role_id']);
        });
    }
};
