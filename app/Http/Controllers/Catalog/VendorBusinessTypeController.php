<?php

namespace App\Http\Controllers\Catalog;

use App\Models\VendorBusinessType;

/** "ประเภทธุรกิจของเวนเดอร์" — ERP BusinessTypeId, the vendor form's "รหัสประเภทธุรกิจ" (see VendorLookupController) */
class VendorBusinessTypeController extends VendorLookupController
{
    protected function model(): string
    {
        return VendorBusinessType::class;
    }

    protected function resource(): string
    {
        return 'vendor_business_types';
    }

    protected function url(): string
    {
        return '/catalog/vendor-business-types';
    }

    protected function kind(): string
    {
        return 'businessTypes';
    }

    protected function vendorColumns(): array
    {
        return ['business_type_code'];
    }
}
