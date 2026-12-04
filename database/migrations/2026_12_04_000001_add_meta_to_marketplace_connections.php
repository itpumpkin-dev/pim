<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Platform-specific extras for the Access Token pages, e.g. TikTok Shop:
 * the app's service_id (authorise link) on marketplace_apps, and the shops
 * an authorised seller covers (id / name / region / cipher) on
 * marketplace_tokens — one TikTok token serves all of a seller's shops.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('marketplace_apps', function (Blueprint $table) {
            $table->json('meta')->nullable()->after('partner_key');
        });
        Schema::table('marketplace_tokens', function (Blueprint $table) {
            $table->json('meta')->nullable()->after('last_error');
        });
    }

    public function down(): void
    {
        Schema::table('marketplace_tokens', fn (Blueprint $table) => $table->dropColumn('meta'));
        Schema::table('marketplace_apps', fn (Blueprint $table) => $table->dropColumn('meta'));
    }
};
