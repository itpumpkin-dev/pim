<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * TikTok Access Token rows use the seller's open_id as shop_id, and real
 * open_ids are 54 characters — varchar(50) made the OAuth callback fail
 * (Postgres "value too long"). 191 leaves room for other platforms' ids.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_tokens', function (Blueprint $table) {
            $table->string('shop_id', 191)->change();
            $table->string('region', 20)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_tokens', function (Blueprint $table) {
            $table->string('shop_id', 50)->change();
            $table->string('region', 10)->nullable()->change();
        });
    }
};
