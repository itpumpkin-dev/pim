<?php

use App\Http\Controllers\Catalog\VendorBusinessTypeController;
use App\Http\Controllers\Catalog\VendorController;
use App\Http\Controllers\Catalog\VendorPaymentTypeController;
use App\Models\Role;
use App\Models\User;
use App\Models\Vendor;
use App\Models\VendorBusinessType;
use App\Models\VendorPaymentType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * งานตั้งค่าข้อมูลด้านเวนเดอร์ — the payment / business type lists the vendor form's selects use
 * (VendorLookupController): CRUD, a code rename that follows onto vendors (gated on edit_code),
 * and no deleting a code vendors still use.
 */
function vlActingAs(array $editCodeOn = []): User
{
    $user = User::factory()->create();
    if ($editCodeOn) {
        $role = Role::create(['label' => 'Role '.uniqid()]);
        $user->roles()->attach($role->id);
        foreach ($editCodeOn as $resource) {
            DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => 'edit_code', 'granted' => true]);
        }
    }
    test()->actingAs($user);

    return $user;
}

function vlRequest(string $method, array $payload): Request
{
    $request = Request::create('/catalog/vendor-payment-types', $method, $payload);
    $request->setUserResolver(fn () => auth()->user());
    app()->instance('request', $request);

    return $request;
}

function vlVendor(array $attributes): Vendor
{
    return Vendor::forceCreate(array_merge(['code' => 'VL-'.uniqid(), 'name' => 'Lookup test vendor', 'is_active' => true], $attributes));
}

test('creating a payment type stores it and the vendor form offers it', function () {
    vlActingAs();
    app(VendorPaymentTypeController::class)->store(vlRequest('POST', [
        'code' => 'VL-EXW', 'name' => 'Ex Works', 'description' => 'buyer collects', 'sort_order' => 5, 'is_active' => true,
    ]));

    $type = VendorPaymentType::where('code', 'VL-EXW')->firstOrFail();
    expect($type->name)->toBe('Ex Works')->and($type->sort_order)->toBe(5)->and($type->is_active)->toBeTrue();
});

test('codes are unique, required and may not contain spaces — but "C&F" style codes are fine', function () {
    vlActingAs();
    $controller = app(VendorPaymentTypeController::class);
    VendorPaymentType::firstOrCreate(['code' => 'VL-DUP'], ['name' => 'dup']);

    foreach (['VL-DUP', 'VL A', ''] as $code) {
        try {
            $controller->store(vlRequest('POST', ['code' => $code, 'name' => 'x']));
            $this->fail("expected a validation error for '{$code}'");
        } catch (ValidationException $e) {
            expect($e->errors())->toHaveKey('code');
        }
    }

    $controller->store(vlRequest('POST', ['code' => 'VL-C&F', 'name' => 'Cost and Freight']));
    expect(VendorPaymentType::where('code', 'VL-C&F')->exists())->toBeTrue();
});

test('renaming a payment code with edit_code rewrites it on the vendors that use it', function () {
    vlActingAs(['vendor_payment_types']);
    $type = VendorPaymentType::create(['code' => 'VL-OLD', 'name' => 'Old']);
    $vendor = vlVendor(['payment_code' => 'VL-OLD', 'default_price_term' => 'VL-OLD']);
    $other = vlVendor(['payment_code' => 'TNV', 'default_price_term' => 'TNV']);

    app(VendorPaymentTypeController::class)->update(vlRequest('PUT', ['code' => 'VL-NEW', 'name' => 'New']), $type->id);

    expect($type->fresh()->code)->toBe('VL-NEW')
        ->and($vendor->fresh()->payment_code)->toBe('VL-NEW')
        ->and($vendor->fresh()->default_price_term)->toBe('VL-NEW')
        ->and($other->fresh()->payment_code)->toBe('TNV');
});

test('without edit_code the code cannot change, but the rest still saves', function () {
    vlActingAs();
    $type = VendorBusinessType::create(['code' => 'VL-BT', 'name' => 'Before']);
    $controller = app(VendorBusinessTypeController::class);

    expect(fn () => $controller->update(vlRequest('PUT', ['code' => 'VL-BT2', 'name' => 'x']), $type->id))
        ->toThrow(HttpException::class);

    $controller->update(vlRequest('PUT', ['code' => 'VL-BT', 'name' => 'After', 'is_active' => false]), $type->id);
    expect($type->fresh()->code)->toBe('VL-BT')->and($type->fresh()->name)->toBe('After')->and($type->fresh()->is_active)->toBeFalse();
});

test('a code vendors still use cannot be deleted; an unused one can', function () {
    vlActingAs();
    $used = VendorBusinessType::create(['code' => 'VL-USED', 'name' => 'Used']);
    $unused = VendorBusinessType::create(['code' => 'VL-FREE', 'name' => 'Free']);
    vlVendor(['business_type_code' => 'VL-USED']);
    $controller = app(VendorBusinessTypeController::class);

    $controller->destroy($used->id);
    $controller->destroy($unused->id);

    expect(VendorBusinessType::whereKey($used->id)->exists())->toBeTrue()
        ->and(VendorBusinessType::whereKey($unused->id)->exists())->toBeFalse();
});

test('the vendor form only offers active types, plus the one the vendor already has', function () {
    vlActingAs();
    VendorPaymentType::create(['code' => 'VL-OFF', 'name' => 'Off', 'is_active' => false]);
    $vendor = vlVendor(['payment_code' => 'VL-OFF']);

    $options = fn (?Vendor $v) => collect((fn () => $this->formOptions($v))->call(app(VendorController::class))['paymentCodes'])
        ->pluck('code');

    expect($options(null))->not->toContain('VL-OFF')->toContain('TNV')
        ->and($options($vendor))->toContain('VL-OFF');
});
