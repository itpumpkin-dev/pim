<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The columns each user shows of a work grid (the column filter): a grid can have hundreds, and
 * the page draws and the server sends only these. No row = the grid's first few.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_grid_user_columns', function (Blueprint $table) {
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->json('attribute_ids');
            $table->timestamps();
            $table->primary(['user_id', 'work_grid_view_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_grid_user_columns');
    }
};
