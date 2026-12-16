<?php

use App\Http\Controllers\Catalog\VendorController;
use App\Models\Currency;
use App\Models\ImportConfig;
use App\Models\Locale;
use App\Models\User;
use App\Models\Vendor;
use App\Services\ImportExport\ImportExportRegistry;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The vendor form (vendors/vendor-form.tsx): the ERP Vendor Master fields, the ones the form
 * requires, and the columns derived from them the way VendorRowImporter derives them.
 */
function vcLocaleIds(): array
{
    return [Locale::idForCode('th'), Locale::idForCode('en')];
}

function vcPayload(array $overrides = []): array
{
    [$th, $en] = vcLocaleIds();
    $currency = Currency::firstOrCreate(['code' => 'VCT'], ['name' => 'Test Baht', 'exchange_rate' => 1]);

    return array_merge([
        'code' => 'VC-'.uniqid(),
        'vendor_type' => 'LocalDirectVend',
        'translations' => [(string) $th => 'บริษัท ทดสอบ จำกัด', (string) $en => 'Test Co., Ltd.'],
        'short_name' => 'ทดสอบ',
        'business_type_code' => 'LocalVend',
        'remark' => 'note',
        'ship_remark' => 'ship note',
        'invoice_name' => 'บริษัท ทดสอบ จำกัด',
        'tax_invoice_address_1' => '17 ซอยเอกชัย 55',
        'tax_invoice_address_2' => '',
        'invoice_sub_district' => 'แขวงบางบอน',
        'invoice_district' => 'เขตบางบอน',
        'invoice_province' => 'กรุงเทพมหานคร',
        'invoice_zipcode' => '10150',
        'invoice_country' => 'Thailand',
        'tax_id' => '0105534106807',
        'branch' => '00000',
        'payment_code' => 'TNV',
        'credit_term_days' => '30',
        'credit_limit' => '50000',
        'currency_id' => $currency->id,
        'line_discount_rate' => '5+3',
        'doc_discount_rate' => '2',
        'payment_terms' => 'pay on delivery',
        'contact_name' => 'Somchai',
        'contact_position' => 'Sales',
        'contact_phone' => '024152982',
        'contact_fax' => '',
        'contact_email' => 'somchai@example.com',
        'is_active' => true,
    ], $overrides);
}

function vcCall(string $method, array $payload, ?Vendor $vendor = null): void
{
    $request = Request::create('/catalog/vendors', $vendor ? 'PUT' : 'POST', $payload);
    $request->setUserResolver(fn () => auth()->user());
    app()->instance('request', $request);
    $vendor ? app(VendorController::class)->{$method}($request, $vendor) : app(VendorController::class)->{$method}($request);
}

beforeEach(function () {
    // Locale keeps a static code → id map: one built in an earlier (rolled-back) test points at
    // locales that no longer exist
    (fn () => self::$codeToIdMap = null)->bindTo(null, Locale::class)();
    cache()->flush();
    foreach (['th', 'en'] as $code) {
        Locale::firstOrCreate(['code' => $code], ['name' => $code, 'enabled' => true]);
    }

    $this->actingAs(User::factory()->create());
});

test('creating a vendor stores the ERP fields and derives the legacy columns', function () {
    $payload = vcPayload();
    vcCall('store', $payload);

    $vendor = Vendor::where('code', $payload['code'])->firstOrFail();
    [, $en] = vcLocaleIds();

    expect($vendor->name)->toBe('บริษัท ทดสอบ จำกัด')
        ->and($vendor->vendor_type)->toBe('LocalDirectVend')
        ->and($vendor->vendor_group)->toBe('domestic')
        ->and($vendor->business_type_code)->toBe('LocalVend')
        ->and($vendor->invoice_name)->toBe('บริษัท ทดสอบ จำกัด')
        ->and($vendor->tax_invoice_address_3)->toBe('แขวงบางบอน เขตบางบอน')
        ->and($vendor->tax_invoice_address_4)->toBe('กรุงเทพมหานคร 10150')
        ->and($vendor->contact_country)->toBe('Thailand')
        ->and($vendor->payment_code)->toBe('TNV')
        ->and($vendor->default_price_term)->toBe('TNV')
        ->and($vendor->credit_term_days)->toBe(30)
        ->and((float) $vendor->credit_limit)->toBe(50000.0)
        ->and($vendor->line_discount_rate)->toBe('5+3')
        ->and($vendor->ship_remark)->toBe('ship note')
        ->and($vendor->translations->firstWhere('locale_id', $en)?->label)->toBe('Test Co., Ltd.');
});

test('the form requires the starred fields', function () {
    [$th] = vcLocaleIds();
    $payload = vcPayload([
        'vendor_type' => '', 'business_type_code' => '', 'invoice_name' => '', 'payment_code' => '',
        'credit_term_days' => '', 'credit_limit' => '', 'currency_id' => '',
        'translations' => [(string) $th => ''],
    ]);

    try {
        vcCall('store', $payload);
        $this->fail('expected a validation error');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain(
            'vendor_type', 'business_type_code', 'invoice_name', 'payment_code',
            'credit_term_days', 'credit_limit', 'currency_id', "translations.{$th}",
        );
    }
});

test('updating keeps the columns the form no longer shows', function () {
    $payload = vcPayload();
    vcCall('store', $payload);
    $vendor = Vendor::where('code', $payload['code'])->firstOrFail();
    $vendor->update(['contact_address_1' => 'old contact address']);

    vcCall('update', vcPayload(['code' => $payload['code'], 'vendor_type' => 'ImportVend', 'business_type_code' => 'ImportVend', 'is_active' => false]), $vendor);

    $vendor->refresh();
    expect($vendor->vendor_type)->toBe('ImportVend')
        ->and($vendor->vendor_group)->toBe('foreign')
        ->and($vendor->is_active)->toBeFalse()
        ->and($vendor->contact_address_1)->toBe('old contact address');
});

test('the importer knows the direct vendor types and warns about a new vendor missing required form fields', function () {
    $config = ImportConfig::create([
        'code' => 'vc_config_'.uniqid(), 'type' => 'vendors', 'file_format' => 'csv', 'field_separator' => ',',
        'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'ai_translate' => false, 'source_locale' => 'th',
    ]);

    $warnings = ImportExportRegistry::importer('vendors')->importRow(
        ['VendId' => 'VC-IMP-1', 'VendName' => 'Importer Vendor', 'VendType' => 'ImportDirectVend'],
        $config,
    );

    expect(Vendor::where('code', 'VC-IMP-1')->value('vendor_group'))->toBe('foreign')
        ->and(collect($warnings)->first(fn ($w) => str_starts_with($w, 'New vendor without')))
        ->toContain('BusinessTypeId', 'InvName', 'PaymentId', 'CurrId');
});

test('the history lists only this vendor\'s creation and edits, each as a diff of what changed', function () {
    \App\Models\Attribute::firstOrCreate(['code' => 'vendor'], ['type' => 'select']);
    [$th] = vcLocaleIds();

    vcCall('store', vcPayload(['code' => 'VH-1']));
    $vendor = Vendor::where('code', 'VH-1')->firstOrFail();
    // another vendor's logs must stay out (vendor#1 vs vendor#11 style prefixes)
    vcCall('store', vcPayload(['code' => 'VH-2']));

    vcCall('update', vcPayload([
        'code' => 'VH-1',
        'translations' => [(string) $th => 'บริษัท ใหม่ จำกัด'],
        'contact_phone' => '0811111111',
    ]), $vendor);
    // a save that changes nothing records nothing
    vcCall('update', vcPayload([
        'code' => 'VH-1',
        'translations' => [(string) $th => 'บริษัท ใหม่ จำกัด'],
        'contact_phone' => '0811111111',
    ]), $vendor->fresh());

    $history = app(VendorController::class)->history($vendor)->getData(true)['history'];

    expect($history)->toHaveCount(2);

    [$update, $create] = $history;
    expect($update['event'])->toBe('vendor_updated')
        ->and($update['version'])->toBe(2)
        ->and(collect($update['diff'])->pluck('new', 'key')->all())->toMatchArray([
            'name.th' => 'บริษัท ใหม่ จำกัด',
            'contact_phone' => '0811111111',
        ])
        ->and(collect($update['diff'])->pluck('key'))->not->toContain('code', 'name');

    expect($create['event'])->toBe('vendor_created')
        ->and(collect($create['diff'])->pluck('new', 'key')->all())->toMatchArray([
            'code' => 'VH-1',
            'currency_id' => 'VCT',
            'name.en' => 'Test Co., Ltd.',
        ]);
});
