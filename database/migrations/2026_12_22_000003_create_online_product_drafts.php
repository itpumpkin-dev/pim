<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * มาสเตอร์สินค้าออนไลน์ (the E-Commerce work grid's own product pages, OnlineProductController):
 *  - marketplace_listings.managed_on_store — the listing is edited on its store page here, not
 *    from PIM: a push from PIM is refused until it is handed back (EcommercePush);
 *  - marketplace_listing_drafts — the edits not sent to the platform yet, one draft per listing:
 *    `values` the new values, `base` what the store had when each was changed (to tell when
 *    the store has changed since).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_listings', function (Blueprint $table) {
            $table->boolean('managed_on_store')->default(false);
            $table->timestamp('managed_on_store_at')->nullable();
            $table->foreignId('managed_on_store_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::create('marketplace_listing_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('marketplace_listing_id')->unique()->constrained()->cascadeOnDelete();
            $table->json('values');
            $table->json('base');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_listing_drafts');
        Schema::table('marketplace_listings', function (Blueprint $table) {
            $table->dropConstrainedForeignId('managed_on_store_by');
            $table->dropColumn(['managed_on_store', 'managed_on_store_at']);
        });
    }
};
