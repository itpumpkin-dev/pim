<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ตารางงานแผนก › E-Commerce grids: a grid whose rows are the marketplace listings whose binding to
 * PIM is complete (ListingBindingStatus), not the products; their work status is per listing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_grid_views', function (Blueprint $table) {
            $table->boolean('is_ecommerce')->default(false)->after('name');
        });

        Schema::create('work_grid_listing_statuses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('work_grid_view_id')->constrained('work_grid_views')->cascadeOnDelete();
            $table->foreignId('marketplace_listing_id')->constrained('marketplace_listings')->cascadeOnDelete();
            $table->string('status', 20);
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['work_grid_view_id', 'marketplace_listing_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('work_grid_listing_statuses');
        Schema::table('work_grid_views', function (Blueprint $table) {
            $table->dropColumn('is_ecommerce');
        });
    }
};
