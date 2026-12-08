<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * attribute_families.product_group_id — the product group a family was made for
 * ("สร้างตระกูลแอตทริบิวต์ตามกลุ่มสินค้า", AttributeFamilyBulkGenerator). Lists those families
 * on their own page; null on every family made by hand or by a marketplace generator.
 * Filled for the families generated before this column existed from their audit log entry.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attribute_families', function (Blueprint $table) {
            $table->foreignId('product_group_id')->nullable()->after('name')
                ->constrained('categories')->nullOnDelete();
        });

        // the latest "generated_from_product_group" entry of each family whose group still exists
        DB::statement(<<<'SQL'
            UPDATE attribute_families af
            SET product_group_id = src.category_id
            FROM (
                SELECT DISTINCT ON (auditable_id) auditable_id, (new_values->>'category_id')::bigint AS category_id
                FROM audit_logs
                WHERE event = 'generated_from_product_group'
                  AND auditable_type = 'App\Models\AttributeFamily'
                  AND new_values->>'category_id' ~ '^[0-9]+$'
                ORDER BY auditable_id, id DESC
            ) src
            WHERE af.id = src.auditable_id
              AND EXISTS (SELECT 1 FROM categories c WHERE c.id = src.category_id)
        SQL);
    }

    public function down(): void
    {
        Schema::table('attribute_families', function (Blueprint $table) {
            $table->dropConstrainedForeignId('product_group_id');
        });
    }
};
