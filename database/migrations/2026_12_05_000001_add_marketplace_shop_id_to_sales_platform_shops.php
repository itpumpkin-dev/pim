<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which shop of the linked own token a sales platform shop is — TikTok: one
 * token per seller covers several shops (meta.shops, each with its own
 * shop_cipher). Lazada leaves it null (one token = one seller = one shop).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_platform_shops', function (Blueprint $table) {
            $table->string('marketplace_shop_id', 64)->nullable()->after('marketplace_token_id');
        });
    }

    public function down(): void
    {
        Schema::table('sales_platform_shops', function (Blueprint $table) {
            $table->dropColumn('marketplace_shop_id');
        });
    }
};
