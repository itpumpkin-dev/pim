<?php

use App\Http\Controllers\Catalog\AttributeFamilyController;
use App\Http\Controllers\Catalog\ProductGroupFamilyController;
use App\Models\AttributeFamily;
use App\Models\Category;
use App\Services\Catalog\AttributeFamilyBulkGenerator;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * "รายการตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" — the families made for one product group each
 * (attribute_families.product_group_id, set by AttributeFamilyBulkGenerator).
 */
function pgfLeafCategory(string $code, string $name): Category
{
    $root = Category::create(['code' => $code.'_root', 'name' => $code.' root']);
    $sub = Category::create(['code' => $code.'_sub', 'name' => $code.' sub', 'parent_id' => $root->id]);

    return Category::create(['code' => $code, 'name' => $name, 'parent_id' => $sub->id]);
}

function pgfProps(array $query = []): array
{
    $response = app(ProductGroupFamilyController::class)->index(Request::create('/', 'GET', $query));

    return (fn () => $this->props)->call($response);
}

test('the bulk generator records the product group each family was made for', function () {
    $group = pgfLeafCategory('pgf_gen', 'Generated Group');

    app(AttributeFamilyBulkGenerator::class)->generate([$group->id], 'สเปค-{name}', null, null);

    $family = AttributeFamily::where('name', 'สเปค-Generated Group')->firstOrFail();
    expect($family->product_group_id)->toBe($group->id);
});

test('index() lists only families made for a product group, with the group and its binding state', function () {
    $group = pgfLeafCategory('pgf_list', 'Listed Group');
    $made = AttributeFamily::create(['code' => 'pgf_made', 'name' => 'Made', 'product_group_id' => $group->id]);
    AttributeFamily::create(['code' => 'pgf_unbound', 'name' => 'Unbound', 'product_group_id' => $group->id]);
    AttributeFamily::create(['code' => 'pgf_manual', 'name' => 'Manual']);
    DB::table('category_attribute_family')->insert(['category_id' => $group->id, 'family_id' => $made->id, 'sort_order' => 0]);

    $rows = collect(pgfProps(['search' => 'pgf_'])['families']->items())->keyBy('code');

    expect($rows->keys()->sort()->values()->all())->toBe(['pgf_made', 'pgf_unbound'])
        ->and($rows['pgf_made']['group_name'])->toBe('Listed Group')
        ->and($rows['pgf_made']['category_name'])->toBe('pgf_list root')
        ->and($rows['pgf_made']['bound'])->toBeTrue()
        ->and($rows['pgf_unbound']['bound'])->toBeFalse();
});

test('index() filters by the group\'s category', function () {
    $a = pgfLeafCategory('pgf_cat_a', 'Group A');
    $b = pgfLeafCategory('pgf_cat_b', 'Group B');
    AttributeFamily::create(['code' => 'pgf_fa', 'name' => 'FA', 'product_group_id' => $a->id]);
    AttributeFamily::create(['code' => 'pgf_fb', 'name' => 'FB', 'product_group_id' => $b->id]);

    $rootA = $a->parent->parent_id;
    $codes = collect(pgfProps(['category' => $rootA])['families']->items())->pluck('code')->all();

    expect($codes)->toBe(['pgf_fa']);
});

test('the create page\'s group picker flags generated families and can hide those groups', function () {
    $done = pgfLeafCategory('pgf_pick_done', 'Pick Done');
    $todo = pgfLeafCategory('pgf_pick_todo', 'Pick Todo');
    AttributeFamily::create(['code' => 'pgf_pick_f', 'name' => 'Pick F', 'product_group_id' => $done->id]);
    $controller = app(AttributeFamilyController::class);

    $all = json_decode($controller->productGroupsForBulkGenerate(Request::create('/', 'GET', ['search' => 'pgf_pick']))->getContent(), true);
    $rows = collect($all['data'])->keyBy('code');
    expect($rows['pgf_pick_done']['generated_families'][0]['code'])->toBe('pgf_pick_f')
        ->and($rows['pgf_pick_todo']['generated_families'])->toBe([]);

    $open = json_decode($controller->productGroupsForBulkGenerateIds(Request::create('/', 'GET', ['search' => 'pgf_pick', 'without_generated' => 1]))->getContent(), true);
    expect($open['ids'])->toBe([$todo->id]);
});
