<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The products import's "แบบง่าย" (simple) mode: which Attribute Family it uses (one, picked on the
 * family's edit page — without one, the family most product groups are bound to), and whether a
 * saved import is a simple one, so it follows that family when it runs again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attribute_families', function (Blueprint $table) {
            $table->boolean('is_import_basic')->default(false);
        });
        Schema::table('import_configs', function (Blueprint $table) {
            $table->boolean('use_basic_family')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('attribute_families', fn (Blueprint $table) => $table->dropColumn('is_import_basic'));
        Schema::table('import_configs', fn (Blueprint $table) => $table->dropColumn('use_basic_family'));
    }
};
