<?php

use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportConfig;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Catalog\ProductCategoryLinker;
use App\Services\Catalog\ProductGroupFamilyBinder;
use App\Services\ImportExport\Importers\ProductRowImporter;
use Illuminate\Support\Facades\DB;

/**
 * "ตรวจสอบการผูกกลุ่มสินค้า" — current links (matched / stale), which group each family on the product edit page
 * comes from, and the category history with where every change came from.
 */
function pctChain(string $prefix): array
{
    foreach (['pcatid' => 'categories', 'pcatname' => 'categories', 'psubcatname' => 'subcategories', 'productgroupname' => 'product_groups'] as $code => $source) {
        Attribute::firstOrCreate(['code' => $code], ['type' => 'select', 'master_source' => $source]);
    }
    $root = Category::create(['code' => $prefix, 'name' => $prefix]);
    $sub = Category::create(['code' => "{$prefix}01", 'name' => "{$prefix}01", 'parent_id' => $root->id]);
    $group = Category::create(['code' => "{$prefix}01001", 'name' => "{$prefix}01001", 'parent_id' => $sub->id]);

    return [$root, $sub, $group];
}

function pctFamily(string $code): AttributeFamily
{
    return AttributeFamily::create(['code' => $code, 'name' => $code]);
}

beforeEach(function () {
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Trace '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'products', 'action' => 'list_products', 'granted' => true]);
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
});

test('the trace shows a stale second group and the family it brings in', function () {
    [, , $group] = pctChain('pq');
    [$otherRoot, $otherSub, $otherGroup] = pctChain('pz');
    $spec = pctFamily('pct_spec');
    $basic = pctFamily('pct_basic');
    app(ProductGroupFamilyBinder::class)->sync($group, [$spec->id]);
    app(ProductGroupFamilyBinder::class)->sync($otherGroup, [$basic->id]);

    $product = Product::create(['sku' => 'PCT-'.uniqid(), 'type' => 'simple']);
    ProductCategoryLinker::assignCategory($product, $group->id);
    // a leftover link to another group, as an early import used to leave behind (no history)
    $product->categories()->syncWithoutDetaching([$otherRoot->id, $otherSub->id, $otherGroup->id]);

    $this->get('/catalog/family-bindings/trace?sku='.strtolower($product->sku))->assertInertia(fn ($page) => $page
        ->component('catalog/product-category-trace/index')
        ->where('trace.product.id', $product->id)
        ->where('trace.group_count', 2)
        ->where('trace.codes.productgroupname', 'pq01001')
        ->where('trace.links', fn ($links) => collect($links)->firstWhere('id', $group->id)['matched_by'] === 'productgroupname'
            && collect($links)->firstWhere('id', $group->id)['stale'] === false
            && collect($links)->firstWhere('id', $otherGroup->id)['stale'] === true)
        ->where('trace.effective_families', fn ($families) => collect($families)->pluck('id')->all() === [$spec->id, $basic->id]
            && collect($families)->last()['from'][0]['id'] === $otherGroup->id)
        ->where('trace.history', fn ($history) => collect($history)->contains(fn ($e) => $e['event'] === 'attribute_families_updated' && $e['group']['id'] === $otherGroup->id)));
});

test('an unknown sku returns no trace', function () {
    $this->get('/catalog/family-bindings/trace?sku=does-not-exist')->assertInertia(fn ($page) => $page->where('trace', null));
});

test('category changes are recorded with where they came from', function () {
    [, , $group] = pctChain('pr');
    [, , $other] = pctChain('ps');
    $config = ImportConfig::create(['code' => 'pct_'.uniqid(), 'type' => 'products', 'file_format' => 'csv', 'field_separator' => ',', 'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'ai_translate' => false, 'allowed_errors' => 10]);
    $product = Product::create(['sku' => 'PCT-'.uniqid(), 'type' => 'simple']);

    (new ProductRowImporter)->importRow(['sku' => $product->sku, 'type' => 'simple', 'productgroupname' => 'pr01001'], $config);
    // moving the other group's subtree re-links nothing here; resync of this product to its own chain is a no-op
    ProductCategoryLinker::resyncProducts([$product->id]);
    ProductCategoryLinker::linkFromCodes($product, ['ps01001']);

    $sources = AuditLog::where('auditable_id', $product->id)->where('event', 'categories_updated')->orderBy('id')
        ->get()->map(fn ($log) => $log->new_values['source'] ?? null)->all();

    expect($sources)->toBe([ProductCategoryLinker::SOURCE_IMPORT, ProductCategoryLinker::SOURCE_LEGACY_CODES])
        ->and($product->categories()->pluck('categories.id')->all())->toContain($group->id, $other->id);
});

test('current links carry when they were linked and sort newest first', function () {
    [, , $old] = pctChain('pu');
    [, , $new] = pctChain('pv');
    $product = Product::create(['sku' => 'PCT-'.uniqid(), 'type' => 'simple']);

    $this->travelTo(now()->subDays(3));
    ProductCategoryLinker::linkFromCodes($product, ['pu01001']);
    $this->travelBack();
    ProductCategoryLinker::linkFromCodes($product, ['pv01001']);

    $this->get('/catalog/family-bindings/trace?sku='.$product->sku)->assertInertia(fn ($page) => $page
        ->where('trace.links.0.id', $new->id)
        ->where('trace.links.0.linked_source', ProductCategoryLinker::SOURCE_LEGACY_CODES)
        ->where('trace.links.1.id', $old->id)
        ->where('trace.links.1.linked_at', fn ($at) => $at !== null && now()->diffInDays($at, true) >= 2));
});

test('removing a stale group link takes its stale parent along and keeps the right chain', function () {
    $user = auth()->user();
    $roleId = $user->roles()->value('roles.id');
    DB::table('role_permissions')->insert(['role_id' => $roleId, 'resource' => 'products', 'action' => 'edit_products', 'granted' => true]);
    $user->increment('permissions_version');
    $this->withSession(['permissions_version' => $user->fresh()->permissions_version]);

    [$root, $sub, $group] = pctChain('pw');
    $otherSub = Category::create(['code' => 'pw02', 'name' => 'pw02', 'parent_id' => $root->id]);
    $otherGroup = Category::create(['code' => 'pw02001', 'name' => 'pw02001', 'parent_id' => $otherSub->id]);
    $product = Product::create(['sku' => 'PCT-'.uniqid(), 'type' => 'simple']);
    ProductCategoryLinker::assignCategory($product, $group->id);
    $product->categories()->syncWithoutDetaching([$otherSub->id, $otherGroup->id]);

    $this->delete("/catalog/family-bindings/trace/{$product->id}/categories/{$otherGroup->id}")->assertRedirect();

    expect($product->categories()->pluck('categories.id')->sort()->values()->all())
        ->toBe(collect([$root->id, $sub->id, $group->id])->sort()->values()->all())
        ->and(AuditLog::where('auditable_id', $product->id)->where('event', 'categories_updated')->latest('id')->first()->new_values['source'])
        ->toBe(ProductCategoryLinker::SOURCE_TRACE_PAGE);
});

test('removing a link needs the edit permission', function () {
    [, , $group] = pctChain('px');
    $product = Product::create(['sku' => 'PCT-'.uniqid(), 'type' => 'simple']);
    ProductCategoryLinker::assignCategory($product, $group->id);

    $this->delete("/catalog/family-bindings/trace/{$product->id}/categories/{$group->id}")->assertForbidden();
    expect($product->categories()->count())->toBe(3);
});
