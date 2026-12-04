<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A shop's own API token (marketplace_tokens, the Access Token pages) —
 * replaces the *_seller_account_id pointers into n8n's database one platform
 * at a time; while both are set the own token wins (LazadaAccountResolver).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sales_platform_shops', function (Blueprint $table) {
            $table->foreignId('marketplace_token_id')->nullable()->after('tiktok_seller_account_id')
                ->constrained('marketplace_tokens')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('sales_platform_shops', function (Blueprint $table) {
            $table->dropConstrainedForeignId('marketplace_token_id');
        });
    }
};
