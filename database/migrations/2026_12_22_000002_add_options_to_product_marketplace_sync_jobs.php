<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How a push is to be done: content_only (update the listing that is there, leaving its stock and
 * status as they are — the E-Commerce work grid's push; {Platform}ProductSyncService::contentOnly()) and refresh_item_id (fetch that listing's details again after it, so the grid's
 * "เทียบกับหน้าร้าน" sees what was sent). Null: a push as before.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('product_marketplace_sync_jobs', function (Blueprint $table) {
            $table->json('options')->nullable()->after('result');
        });
    }

    public function down(): void
    {
        Schema::table('product_marketplace_sync_jobs', function (Blueprint $table) {
            $table->dropColumn('options');
        });
    }
};
