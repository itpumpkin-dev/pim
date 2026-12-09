<?php

namespace App\Http\Controllers\Catalog;

use App\Models\VendorPaymentType;

/** "ประเภทการชำระเงิน" — ERP PaymentId, the vendor form's "รหัสการชำระเงิน" (see VendorLookupController) */
class VendorPaymentTypeController extends VendorLookupController
{
    protected function model(): string
    {
        return VendorPaymentType::class;
    }

    protected function resource(): string
    {
        return 'vendor_payment_types';
    }

    protected function url(): string
    {
        return '/catalog/vendor-payment-types';
    }

    protected function kind(): string
    {
        return 'paymentTypes';
    }

    /** default_price_term (ERP PaymentName) holds the same code */
    protected function vendorColumns(): array
    {
        return ['payment_code', 'default_price_term'];
    }
}
