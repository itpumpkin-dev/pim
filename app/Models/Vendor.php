<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * "เวนเดอร์" (Vendor) master row.
 * Maintained on /catalog/vendors (see VendorController).
 * `name` เก็บชื่อของ locale เริ่มต้นของแอปไว้เป็น fallback ง่ายๆ — คำแปลจริง
 * ของแต่ละภาษาอยู่ใน translations() (ดู VendorTranslation) รวมถึงชื่ออังกฤษ
 * ที่เคยอยู่ในคอลัมน์ `name_en` แยกต่างหาก (ยุบเข้ามาที่นี่แล้ว — ดู migration
 * create_vendor_translations_table/drop_vendor_name_en_column)
 */
class Vendor extends Model
{
    // รหัสการชำระเงิน (payment_code / default_price_term) and รหัสประเภทธุรกิจ (business_type_code)
    // come from the vendor_payment_types / vendor_business_types masters — see VendorLookupController

    /** กลุ่มเวนเดอร์ options shown on the create/edit form. */
    public const VENDOR_GROUPS = ['domestic', 'foreign'];

    /** ประเภทเวนเดอร์ = ERP VendType → vendor_group (Local* = ในประเทศ, Import* = ต่างประเทศ) */
    public const VENDOR_TYPES = [
        'LocalVend' => 'domestic',
        'ImportVend' => 'foreign',
        'LocalDirectVend' => 'domestic',
        'ImportDirectVend' => 'foreign',
    ];

    /** offered in the invoice-country field, besides the countries vendors already use */
    public const COMMON_COUNTRIES = [
        'Thailand', 'China', 'Taiwan', 'Japan', 'Korea', 'India', 'Vietnam', 'Germany',
        'Hong Kong', 'Singapore', 'Malaysia', 'Indonesia', 'United States', 'United Kingdom', 'Italy',
    ];

    protected $with = ['translations'];

    protected $fillable = [
        'code',
        'name',
        'short_name',
        'vendor_group',
        'tax_id',
        'branch',
        'tax_invoice_address_1',
        'tax_invoice_address_2',
        'tax_invoice_address_3',
        'tax_invoice_address_4',
        'currency_id',
        'payment_terms',
        'default_price_term',
        'remark',
        'contact_name',
        'contact_position',
        'contact_phone',
        'contact_fax',
        'contact_email',
        'contact_address_1',
        'contact_address_2',
        'contact_address_3',
        'contact_address_4',
        'contact_country',
        'credit_term_days',
        'is_active',
        // ฟิลด์จาก ERP Vendor Master — ดู migration add_erp_fields_to_vendors_table / VendorRowImporter
        'vendor_type',
        'image',
        'latitude',
        'longitude',
        'invoice_address_code',
        'invoice_name',
        'invoice_sub_district',
        'invoice_district',
        'invoice_province',
        'invoice_zipcode',
        'invoice_country',
        'payment_code',
        'credit_limit',
        'line_discount_rate',
        'doc_discount_rate',
        'contact_code',
        'ship_remark',
        'business_type_code',
        'erp_revision_no',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'credit_term_days' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
            'credit_limit' => 'decimal:2',
            'erp_revision_no' => 'integer',
        ];
    }

    public function currency(): BelongsTo
    {
        return $this->belongsTo(Currency::class);
    }

    public function translations(): HasMany
    {
        return $this->hasMany(VendorTranslation::class);
    }
}
