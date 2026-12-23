<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ตารางงานแผนก › when each product's status in a grid became done ("CompleteOn"), recorded by
 * WorkGridCompletions (work-grids:record-completions, and on a status set by hand) — a worked-out
 * status is only worked out when shown, so its moment is kept here. A row only while it is done.
 *
 * work_grid_views.completions_synced_at: the grid's first record made (null: never) — that first
 * time, products already done take their last edit as the date, the moment they became done not
 * being known.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_grid_completions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $table->timestamp('completed_at');
            $table->unique(['work_grid_view_id', 'product_id']);
            $table->index(['product_id', 'work_grid_view_id', 'completed_at']);
        });

        Schema::table('work_grid_views', function (Blueprint $table) {
            $table->timestamp('completions_synced_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('work_grid_views', function (Blueprint $table) {
            $table->dropColumn('completions_synced_at');
        });
        Schema::dropIfExists('work_grid_completions');
    }
};
