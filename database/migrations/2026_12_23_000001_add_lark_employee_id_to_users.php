<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The user's id in Lark's directory (employees/search, employee_id_type=open_id: "ou_…"),
 * found by the create-user dialog's "ดึงข้อมูล" — not employee_id, which is the HR number (PRS_NO) —
 * and their Lark enterprise email (base_info.enterprise_email), which may differ from users.email.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('lark_employee_id', 64)->nullable()->after('employee_id')->index();
            $table->string('lark_enterprise_email')->nullable()->after('lark_employee_id');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['lark_employee_id']);
            $table->dropColumn(['lark_employee_id', 'lark_enterprise_email']);
        });
    }
};
