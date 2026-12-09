<?php

use App\Services\SessionInvalidator;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Vendor settings masters — the code lists the vendor form (vendors/vendor-form.tsx) and
 * VendorRowImporter take their options from, instead of constants in Vendor:
 *  - vendor_payment_types  = ERP PaymentId  (vendors.payment_code)
 *  - vendor_business_types = ERP BusinessTypeId → BusinessTypeName (vendors.business_type_code)
 * Seeded with the codes the ERP Vendor Master uses today. Both are gated by their own
 * `{resource}.list_* / edit_*` permissions, copied from the vendors grants.
 */
return new class extends Migration
{
    private const TABLES = ['vendor_payment_types', 'vendor_business_types'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            Schema::create($table, function (Blueprint $table) {
                $table->id();
                $table->string('code', 50)->unique();
                $table->string('name');
                $table->text('description')->nullable();
                $table->integer('sort_order')->default(0);
                $table->boolean('is_active')->default(true);
                $table->timestamps();
            });
        }

        $now = now();
        $rows = fn (array $items) => array_map(fn ($item, $index) => [
            'code' => $item[0], 'name' => $item[1], 'description' => $item[2] ?? null,
            'sort_order' => ($index + 1) * 10, 'is_active' => true, 'created_at' => $now, 'updated_at' => $now,
        ], $items, array_keys($items));

        DB::table('vendor_payment_types')->insert($rows([
            ['C&F', 'Cost and Freight (C&F)'],
            ['CIF', 'Cost, Insurance and Freight (CIF)'],
            ['CNF', 'Cost and Freight (CNF)'],
            ['FOB', 'Free On Board (FOB)'],
            ['TNV', 'TNV'],
            ['TVAT', 'TVAT'],
        ]));
        DB::table('vendor_business_types')->insert($rows([
            ['LocalVend', 'ในประเทศ'],
            ['ImportVend', 'ต่างประเทศ'],
        ]));

        // anyone who may list / edit vendors may do the same here
        foreach (self::TABLES as $resource) {
            $this->copyGrant('vendors', 'list_vendors', $resource, "list_{$resource}");
            $this->copyGrant('vendors', 'edit_vendors', $resource, "edit_{$resource}");
        }

        $roleIds = DB::table('role_permissions')->whereIn('resource', self::TABLES)->pluck('role_id')->unique();
        $userIds = DB::table('user_role')->whereIn('role_id', $roleIds)->pluck('user_id')
            ->merge(
                DB::table('role_user_group')
                    ->join('user_group_user', 'role_user_group.group_id', '=', 'user_group_user.group_id')
                    ->whereIn('role_user_group.role_id', $roleIds)
                    ->pluck('user_group_user.user_id')
            )
            ->unique()
            ->values();

        SessionInvalidator::users($userIds);
    }

    public function down(): void
    {
        DB::table('role_permissions')->whereIn('resource', self::TABLES)->delete();
        foreach (self::TABLES as $table) {
            Schema::dropIfExists($table);
        }
    }

    private function copyGrant(string $fromResource, string $fromAction, string $toResource, string $toAction): void
    {
        $roleIds = DB::table('role_permissions')
            ->where('resource', $fromResource)
            ->where('action', $fromAction)
            ->where('granted', true)
            ->pluck('role_id')
            ->unique();

        foreach ($roleIds as $roleId) {
            DB::table('role_permissions')->updateOrInsert(
                ['role_id' => $roleId, 'resource' => $toResource, 'action' => $toAction],
                ['granted' => true],
            );
        }
    }
};
