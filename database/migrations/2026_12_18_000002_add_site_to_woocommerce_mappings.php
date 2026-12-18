<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 of multi-site WooCommerce: category / brand / attribute data per site.
 *
 * - The synced caches (woocommerce_categories / _brands / _attributes) get the site they came from
 *   and the term's own id on that site (`term_id`). `id` becomes a surrogate key (sequence) because
 *   two sites can use the same term id; existing rows keep id = term_id, so every stored mapping
 *   that points at them stays valid. Pushes send `term_id`.
 * - Attribute mappings become per site (unique per site + PIM attribute).
 * - Category / brand / product-override mappings: the existing columns
 *   (categories.woocommerce_category_id, brands.woocommerce_brand_id,
 *   products.woocommerce_category_id/_brand_id) stay the primary site's mappings; other sites use
 *   the new woocommerce_site_* tables. WooCommerceSiteMappings::swapPrimary() moves them when the
 *   primary site changes.
 */
return new class extends Migration
{
    private const CACHES = ['woocommerce_categories', 'woocommerce_brands', 'woocommerce_attributes'];

    public function up(): void
    {
        $primaryId = DB::table('woocommerce_sites')->orderByDesc('is_primary')->orderBy('id')->value('id');

        foreach (self::CACHES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->foreignId('woocommerce_site_id')->nullable()->after('id')->constrained('woocommerce_sites')->cascadeOnDelete();
                $t->unsignedBigInteger('term_id')->nullable()->after('woocommerce_site_id');
            });

            DB::table($table)->update(['term_id' => DB::raw('id'), 'woocommerce_site_id' => $primaryId]);

            Schema::table($table, function (Blueprint $t) {
                $t->unique(['woocommerce_site_id', 'term_id']);
            });

            DB::statement("CREATE SEQUENCE IF NOT EXISTS {$table}_id_seq OWNED BY {$table}.id");
            DB::statement("ALTER TABLE {$table} ALTER COLUMN id SET DEFAULT nextval('{$table}_id_seq')");
            DB::statement("SELECT setval('{$table}_id_seq', (SELECT COALESCE(MAX(id), 0) + 1 FROM {$table}), false)");
        }

        Schema::table('woocommerce_attribute_mappings', function (Blueprint $t) {
            $t->foreignId('woocommerce_site_id')->nullable()->after('id')->constrained('woocommerce_sites')->cascadeOnDelete();
        });
        DB::table('woocommerce_attribute_mappings')->update(['woocommerce_site_id' => $primaryId]);
        Schema::table('woocommerce_attribute_mappings', function (Blueprint $t) {
            $t->dropUnique(['attribute_id']);
            $t->unique(['woocommerce_site_id', 'attribute_id']);
        });

        Schema::create('woocommerce_site_category_maps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('woocommerce_site_id')->constrained('woocommerce_sites')->cascadeOnDelete();
            $t->foreignId('category_id')->constrained('categories')->cascadeOnDelete();
            $t->foreignId('woocommerce_category_id')->constrained('woocommerce_categories')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['woocommerce_site_id', 'category_id']);
        });

        Schema::create('woocommerce_site_brand_maps', function (Blueprint $t) {
            $t->id();
            $t->foreignId('woocommerce_site_id')->constrained('woocommerce_sites')->cascadeOnDelete();
            $t->foreignId('brand_id')->constrained('brands')->cascadeOnDelete();
            $t->foreignId('woocommerce_brand_id')->constrained('woocommerce_brands')->cascadeOnDelete();
            $t->timestamps();
            $t->unique(['woocommerce_site_id', 'brand_id']);
        });

        Schema::create('woocommerce_site_product_overrides', function (Blueprint $t) {
            $t->id();
            $t->foreignId('woocommerce_site_id')->constrained('woocommerce_sites')->cascadeOnDelete();
            $t->foreignId('product_id')->constrained('products')->cascadeOnDelete();
            $t->foreignId('woocommerce_category_id')->nullable()->constrained('woocommerce_categories')->nullOnDelete();
            $t->foreignId('woocommerce_brand_id')->nullable()->constrained('woocommerce_brands')->nullOnDelete();
            $t->timestamps();
            $t->unique(['woocommerce_site_id', 'product_id']);
        });
    }

    public function down(): void
    {
        $primaryId = DB::table('woocommerce_sites')->orderByDesc('is_primary')->orderBy('id')->value('id');

        Schema::dropIfExists('woocommerce_site_product_overrides');
        Schema::dropIfExists('woocommerce_site_brand_maps');
        Schema::dropIfExists('woocommerce_site_category_maps');

        // Only the primary site's rows fit the old single-site shape.
        DB::table('woocommerce_attribute_mappings')->where(fn ($q) => $q->whereNull('woocommerce_site_id')->orWhere('woocommerce_site_id', '!=', $primaryId ?? 0))->delete();
        Schema::table('woocommerce_attribute_mappings', function (Blueprint $t) {
            $t->dropUnique(['woocommerce_site_id', 'attribute_id']);
            $t->dropConstrainedForeignId('woocommerce_site_id');
            $t->unique('attribute_id');
        });

        foreach (self::CACHES as $table) {
            DB::table($table)->where(fn ($q) => $q->whereNull('woocommerce_site_id')->orWhere('woocommerce_site_id', '!=', $primaryId ?? 0))->delete();
            DB::statement("ALTER TABLE {$table} ALTER COLUMN id DROP DEFAULT");
            DB::statement("DROP SEQUENCE IF EXISTS {$table}_id_seq");
            Schema::table($table, function (Blueprint $t) {
                $t->dropUnique(['woocommerce_site_id', 'term_id']);
                $t->dropConstrainedForeignId('woocommerce_site_id');
                $t->dropColumn('term_id');
            });
        }
    }
};
