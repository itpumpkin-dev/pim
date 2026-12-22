<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * มาสเตอร์สินค้าออนไลน์ — สร้างสินค้าใหม่บนหน้าร้าน (OnlineProductCreateController): a product not on
 * the shop yet, kept as a draft until it is sent. Started from the E-Commerce work grid with the
 * PIM product (รหัสสินค้า), a PIM category and a PIM brand bound to the shop's platform; the
 * platform's category / brand they were bound to then are kept beside them. `values` the fields
 * as on the online product edit page (OnlineProductFields keys, `attr:{id}` the category's
 * attributes). One draft per product per shop.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('marketplace_new_listing_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('sales_platform_shop_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 20);
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('brand_id')->nullable()->constrained()->nullOnDelete();
            $table->string('platform_category_id', 64);
            $table->string('platform_brand_id', 64)->nullable();
            $table->json('values');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['product_id', 'sales_platform_shop_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('marketplace_new_listing_drafts');
    }
};
