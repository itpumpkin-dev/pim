<?php

use App\Http\Controllers\Catalog\AttributeController;
use App\Http\Controllers\Catalog\AttributeOptionController;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeGroup;
use App\Models\Currency;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * "ผูกกับมาสเตอร์" tab on the attributes list (AttributeController::masterBindings /
 * updateMasterBinding / syncMasterBinding): bind a dropdown attribute to a Master, change or
 * remove the binding, re-sync — the options follow the Master the way the attribute edit page's
 * "Master source" field does.
 */
function ambController(): AttributeController
{
    return app(AttributeController::class);
}

function ambBind(Attribute $attribute, ?string $source)
{
    $request = Request::create("/catalog/attributes/{$attribute->id}/master-binding", 'PUT', ['master_source' => $source]);
    $request->setUserResolver(fn () => auth()->user());
    app()->instance('request', $request);

    return ambController()->updateMasterBinding($request, $attribute);
}

function ambAttribute(string $type = 'select', array $attributes = []): Attribute
{
    return Attribute::create(array_merge(['code' => 'amb_'.uniqid(), 'name' => 'AMB', 'type' => $type, 'swatch_type' => 'text'], $attributes));
}

beforeEach(function () {
    $this->actingAs(User::factory()->create());
    Currency::firstOrCreate(['code' => 'AMB'], ['name' => 'Amb Coin', 'exchange_rate' => 1]);
});

test('binding a dropdown attribute to a master mirrors the master rows as its options', function () {
    $attribute = ambAttribute();

    ambBind($attribute, 'currencies');

    $attribute->refresh();
    expect($attribute->master_source)->toBe('currencies')
        ->and($attribute->options()->count())->toBe(Currency::count())
        ->and($attribute->options()->where('code', 'amb')->exists())->toBeTrue();
});

test('unbinding keeps the options as ordinary ones', function () {
    $attribute = ambAttribute();
    ambBind($attribute, 'currencies');
    $count = $attribute->options()->count();

    ambBind($attribute->refresh(), null);

    expect($attribute->refresh()->master_source)->toBeNull()
        ->and($attribute->options()->count())->toBe($count);
});

test('the bindings list shows bound attributes and offers the unbound dropdowns', function () {
    $bound = ambAttribute();
    ambBind($bound, 'currencies');
    $free = ambAttribute('multiselect');
    $text = ambAttribute('text');

    $json = ambController()->masterBindings()->getData(true);

    expect(collect($json['bindings'])->pluck('id'))->toContain($bound->id)->not->toContain($free->id)
        ->and(collect($json['bindable'])->pluck('id'))->toContain($free->id)->not->toContain($text->id)
        ->and(collect($json['sources'])->pluck('value'))->toContain('currencies');
});

test('only dropdown attributes can be bound', function () {
    expect(fn () => ambBind(ambAttribute('text'), 'currencies'))->toThrow(HttpException::class);
});

test('re-sync brings back a master row whose option was removed', function () {
    $attribute = ambAttribute();
    ambBind($attribute, 'currencies');
    $attribute->options()->where('code', 'amb')->delete();

    ambController()->syncMasterBinding($attribute->refresh());

    expect($attribute->options()->where('code', 'amb')->exists())->toBeTrue();
});

test('each binding lists the attribute families that use the attribute, once each', function () {
    $attribute = ambAttribute();
    ambBind($attribute, 'currencies');
    $family = AttributeFamily::create(['code' => 'amb_family_'.uniqid(), 'name' => 'AMB family']);
    $groupA = AttributeGroup::create(['code' => 'amb_ga_'.uniqid(), 'name' => 'A']);
    $groupB = AttributeGroup::create(['code' => 'amb_gb_'.uniqid(), 'name' => 'B']);
    // the same attribute in two groups of one family
    $family->attributes()->attach($attribute->id, ['attribute_group_id' => $groupA->id, 'sort_order' => 0]);
    $family->attributes()->attach($attribute->id, ['attribute_group_id' => $groupB->id, 'sort_order' => 1]);

    $row = collect(ambController()->masterBindings()->getData(true)['bindings'])->firstWhere('id', $attribute->id);

    expect($row['families'])->toHaveCount(1)
        ->and($row['families'][0])->toMatchArray(['id' => $family->id, 'code' => $family->code, 'name' => 'AMB family']);
});

test('a master-bound attribute\'s options cannot be edited, batch-edited or deleted here', function () {
    $attribute = ambAttribute();
    ambBind($attribute, 'currencies');
    $option = $attribute->options()->where('code', 'amb')->firstOrFail();
    $controller = app(AttributeOptionController::class);

    $calls = [
        fn () => $controller->update(Request::create('/', 'PUT', ['admin_label' => 'Renamed']), $attribute, $option),
        fn () => $controller->batchUpdate(Request::create('/', 'PUT', ['options' => [['id' => $option->id, 'admin_label' => 'Renamed']]]), $attribute),
        fn () => $controller->destroy($attribute, $option),
    ];
    foreach ($calls as $call) {
        expect($call)->toThrow(ValidationException::class);
    }

    expect($option->fresh())->not->toBeNull()
        ->and($option->fresh()->admin_label)->not->toBe('Renamed');
});

test('an unbound attribute\'s options stay editable', function () {
    $attribute = ambAttribute();
    $option = $attribute->options()->create(['code' => 'free_opt', 'admin_label' => 'Before', 'sort_order' => 1]);
    $request = Request::create('/', 'PUT', ['admin_label' => 'After']);
    $request->setUserResolver(fn () => auth()->user());

    app(AttributeOptionController::class)->update($request, $attribute, $option);

    expect($option->fresh()->admin_label)->toBe('After');
});
