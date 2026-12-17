<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Postgres doesn't index a foreign key column by itself. These are the ones the app looks up by:
 * - product_marketplace_sync_jobs grows with every push: the push history page filters by shop and
 *   sorts newest first, the platform mapping/push panels list one product's jobs.
 * - product_bom_components.component_product_id: "which BOMs use this product".
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_marketplace_sync_jobs', function (Blueprint $table) {
            $table->index(['sales_platform_shop_id', 'created_at'], 'pmsj_shop_created_index');
            $table->index(['product_id', 'sales_platform_shop_id'], 'pmsj_product_shop_index');
        });

        Schema::table('product_bom_components', function (Blueprint $table) {
            $table->index('component_product_id', 'product_bom_components_component_product_id_index');
        });
    }

    public function down(): void
    {
        Schema::table('product_marketplace_sync_jobs', function (Blueprint $table) {
            $table->dropIndex('pmsj_shop_created_index');
            $table->dropIndex('pmsj_product_shop_index');
        });

        Schema::table('product_bom_components', function (Blueprint $table) {
            $table->dropIndex('product_bom_components_component_product_id_index');
        });
    }
};
