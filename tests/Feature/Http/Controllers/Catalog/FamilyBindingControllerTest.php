<?php

use App\Http\Controllers\Catalog\FamilyBindingController;
use App\Models\AttributeFamily;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\User;
use App\Services\Catalog\ProductGroupFamilyBinder;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * "ตั้งค่าผูกตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" — one entry per product group with its
 * ordered families (category_attribute_family.sort_order).
 */
function fbGroup(string $name = 'Group'): Category
{
    $root = Category::create(['code' => 'fbr_'.uniqid(), 'name' => 'Root']);
    $sub = Category::create(['code' => 'fbs_'.uniqid(), 'name' => 'Sub', 'parent_id' => $root->id]);

    return Category::create(['code' => 'fbg_'.uniqid(), 'name' => $name, 'parent_id' => $sub->id]);
}

function fbFamilyIds(Category $group): array
{
    return $group->attributeFamilies()->pluck('attribute_families.id')->map(fn ($id) => (int) $id)->all();
}

function fbProps($response): array
{
    return $response->toResponse(Request::create('/'))->getOriginalContent()->getData()['page']['props'];
}

beforeEach(function () {
    $this->withoutVite();
    $this->actingAs(User::factory()->create());
});

test('index lists only bound product groups, with their families in order', function () {
    $a = AttributeFamily::create(['code' => 'fb_a', 'name' => 'Alpha']);
    $b = AttributeFamily::create(['code' => 'fb_b', 'name' => 'Beta']);
    $bound = fbGroup('Bound');
    $bound->attributeFamilies()->attach([$b->id => ['sort_order' => 0], $a->id => ['sort_order' => 1]]);
    $unbound = fbGroup('Unbound');

    $rows = collect(fbProps(app(FamilyBindingController::class)->index(Request::create('/')))['bindings']['data'])->keyBy('id');

    expect($rows->has($unbound->id))->toBeFalse()
        ->and(collect($rows[$bound->id]['families'])->pluck('code')->all())->toBe(['fb_b', 'fb_a']);
});

test('index filters by family and by search on a bound family name', function () {
    $a = AttributeFamily::create(['code' => 'fb_fa', 'name' => 'Findable Family']);
    $b = AttributeFamily::create(['code' => 'fb_fb', 'name' => 'Other']);
    $withA = fbGroup('With A');
    $withA->attributeFamilies()->attach($a->id, ['sort_order' => 0]);
    $withB = fbGroup('With B');
    $withB->attributeFamilies()->attach($b->id, ['sort_order' => 0]);

    $ids = fn (array $query) => collect(fbProps(app(FamilyBindingController::class)->index(Request::create('/', 'GET', $query)))['bindings']['data'])
        ->pluck('id')->all();

    expect($ids(['family' => $a->id]))->toBe([$withA->id])
        ->and($ids(['search' => 'Findable']))->toBe([$withA->id]);
});

test('store binds the chosen families in the submitted order and logs it', function () {
    $a = AttributeFamily::create(['code' => 'fb_sa']);
    $b = AttributeFamily::create(['code' => 'fb_sb']);
    $c = AttributeFamily::create(['code' => 'fb_sc']);
    $group = fbGroup();

    app(FamilyBindingController::class)->store(
        Request::create('/', 'POST', ['group_id' => $group->id, 'family_ids' => [$c->id, $a->id, $b->id]]),
        app(ProductGroupFamilyBinder::class),
    );

    expect(fbFamilyIds($group))->toBe([$c->id, $a->id, $b->id])
        ->and(AuditLog::where('auditable_id', $group->id)->where('event', 'attribute_families_updated')->exists())->toBeTrue();
});

test('store on an already-bound group replaces its set', function () {
    $a = AttributeFamily::create(['code' => 'fb_ra']);
    $b = AttributeFamily::create(['code' => 'fb_rb']);
    $group = fbGroup();
    $group->attributeFamilies()->attach($a->id, ['sort_order' => 0]);

    app(FamilyBindingController::class)->store(
        Request::create('/', 'POST', ['group_id' => $group->id, 'family_ids' => [$b->id]]),
        app(ProductGroupFamilyBinder::class),
    );

    expect(fbFamilyIds($group))->toBe([$b->id]);
});

test('store requires at least one family and rejects a category that is not a product group', function () {
    $family = AttributeFamily::create(['code' => 'fb_va']);
    $group = fbGroup();
    $controller = app(FamilyBindingController::class);

    expect(fn () => $controller->store(Request::create('/', 'POST', ['group_id' => $group->id, 'family_ids' => []]), app(ProductGroupFamilyBinder::class)))
        ->toThrow(ValidationException::class);

    $root = Category::create(['code' => 'fb_root_'.uniqid(), 'name' => 'Root only']);
    expect(fn () => $controller->store(Request::create('/', 'POST', ['group_id' => $root->id, 'family_ids' => [$family->id]]), app(ProductGroupFamilyBinder::class)))
        ->toThrow(HttpException::class);
    expect(fbFamilyIds($root))->toBe([]);
});

test('update reorders and destroy removes every family from the group', function () {
    $a = AttributeFamily::create(['code' => 'fb_ua']);
    $b = AttributeFamily::create(['code' => 'fb_ub']);
    $group = fbGroup();
    $group->attributeFamilies()->attach([$a->id => ['sort_order' => 0], $b->id => ['sort_order' => 1]]);
    $controller = app(FamilyBindingController::class);

    $controller->update(Request::create('/', 'PUT', ['family_ids' => [$b->id, $a->id]]), $group, app(ProductGroupFamilyBinder::class));
    expect(fbFamilyIds($group))->toBe([$b->id, $a->id]);

    $controller->destroy($group, app(ProductGroupFamilyBinder::class));
    expect(fbFamilyIds($group))->toBe([])
        ->and(Category::find($group->id))->not->toBeNull();
});
