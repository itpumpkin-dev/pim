<?php

use App\Http\Controllers\Catalog\BrandController;
use App\Models\Attribute;
use App\Models\Brand;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** The brand code is typed on the create form and can't be changed afterwards. */
function bcCall(string $method, array $payload, ?Brand $brand = null): void
{
    $request = Request::create('/catalog/brands', $brand ? 'PUT' : 'POST', $payload);
    $request->setUserResolver(fn () => auth()->user());
    app()->instance('request', $request);
    $brand ? app(BrandController::class)->{$method}($request, $brand) : app(BrandController::class)->{$method}($request);
}

beforeEach(function () {
    Attribute::firstOrCreate(['code' => 'pbrand'], ['type' => 'select']);
    $this->actingAs(User::factory()->create());
});

test('a new brand is stored with the code typed on the form', function () {
    bcCall('store', ['code' => 'test_brand', 'admin_label' => 'TESTBRAND']);

    expect(Brand::where('code', 'test_brand')->value('name'))->toBe('TESTBRAND');
});

test('the code is required, unique and letters / digits / _ / - only', function (array $payload) {
    Brand::create(['code' => 'taken', 'name' => 'Taken']);

    expect(fn () => bcCall('store', $payload + ['admin_label' => 'X']))->toThrow(ValidationException::class);
})->with([
    'missing' => [[]],
    'taken' => [['code' => 'taken']],
    'spaces' => [['code' => 'with space']],
]);

test('saving the edit form never changes the code', function () {
    $brand = Brand::create(['code' => 'keep_me', 'name' => 'Keep']);

    bcCall('update', ['code' => 'changed', 'admin_label' => 'Keep 2'], $brand);

    expect($brand->fresh()->code)->toBe('keep_me');
});
