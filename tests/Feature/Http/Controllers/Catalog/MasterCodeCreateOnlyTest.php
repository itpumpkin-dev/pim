<?php

use App\Http\Controllers\Catalog\BusinessTypeController;
use App\Http\Controllers\Catalog\CommissionGroupController;
use App\Http\Controllers\Catalog\CurrencyController;
use App\Http\Controllers\Catalog\ProductGradeController;
use App\Http\Controllers\Catalog\ProductTypeController;
use App\Models\BusinessType;
use App\Models\CommissionGroup;
use App\Models\Currency;
use App\Models\Locale;
use App\Models\ProductGrade;
use App\Models\ProductType;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Masters whose code is typed on the create form and shown read-only on the edit form:
 * a save from the edit form never changes it.
 */
function mcCall(string $controller, string $method, array $payload, mixed $model = null): void
{
    $request = Request::create('/catalog/x', $model ? 'PUT' : 'POST', $payload);
    $request->setUserResolver(fn () => auth()->user());
    app()->instance('request', $request);
    $model ? app($controller)->{$method}($request, $model) : app($controller)->{$method}($request);
}

function mcTranslations(string $label): array
{
    return [(string) Locale::idForCode(config('app.locale')) => $label];
}

beforeEach(function () {
    (fn () => self::$codeToIdMap = null)->bindTo(null, Locale::class)();
    cache()->flush();
    Locale::firstOrCreate(['code' => config('app.locale')], ['name' => 'default', 'enabled' => true]);
    $this->actingAs(User::factory()->create());
});

test('product and business types are created with the code typed on the form', function (string $controller, string $model) {
    mcCall($controller, 'store', ['code' => 'MY_CODE', 'translations' => mcTranslations('Typed'), 'is_active' => true]);

    expect($model::where('code', 'MY_CODE')->exists())->toBeTrue();
})->with([
    'product type' => [ProductTypeController::class, ProductType::class],
    'business type' => [BusinessTypeController::class, BusinessType::class],
]);

test('product and business types need a unique code of letters, digits, _ and -', function (string $controller, string $model, array $payload) {
    $model::create(['code' => 'taken', 'name' => 'Taken', 'is_active' => true]);

    expect(fn () => mcCall($controller, 'store', $payload + ['translations' => mcTranslations('X'), 'is_active' => true]))
        ->toThrow(ValidationException::class);
})->with([
    'product type' => [ProductTypeController::class, ProductType::class],
    'business type' => [BusinessTypeController::class, BusinessType::class],
])->with([
    'missing' => [[]],
    'taken' => [['code' => 'taken']],
    'spaces' => [['code' => 'a b']],
]);

test('saving the edit form never changes the code', function (string $controller, Closure $make, array $payload) {
    $model = $make();
    $code = $model->code;
    // datasets are built before beforeEach() seeds the locale: 'x' stands for the default locale
    if (isset($payload['translations'])) {
        $payload['translations'] = mcTranslations($payload['translations']['x']);
    }

    mcCall($controller, 'update', ['code' => 'RENAMED'] + $payload, $model);

    expect($model->fresh()->code)->toBe($code);
})->with([
    'product type' => [ProductTypeController::class, fn () => ProductType::create(['code' => 'pt_keep', 'name' => 'PT', 'is_active' => true]), ['translations' => ['x' => 'PT 2'], 'is_active' => true]],
    'business type' => [BusinessTypeController::class, fn () => BusinessType::create(['code' => 'bt_keep', 'name' => 'BT', 'is_active' => true]), ['translations' => ['x' => 'BT 2'], 'is_active' => true]],
    'currency' => [CurrencyController::class, fn () => Currency::create(['code' => 'KEP', 'name' => 'Keep', 'exchange_rate' => 1]), ['translations' => ['x' => 'Keep 2'], 'exchange_rate' => 2]],
    'product grade' => [ProductGradeController::class, fn () => ProductGrade::create(['code' => 'G_KEEP', 'name' => 'Grade keep', 'is_active' => true]), ['translations' => ['x' => 'Grade keep 2'], 'is_active' => true]],
    'commission group' => [CommissionGroupController::class, fn () => CommissionGroup::create(['code' => 'cg_keep', 'divisor_start' => 1, 'divisor_secondary' => 1, 'is_active' => true]), ['divisor_start' => 2, 'divisor_secondary' => 2, 'is_active' => true]],
]);
