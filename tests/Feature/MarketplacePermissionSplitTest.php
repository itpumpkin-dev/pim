<?php

use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The Marketplace menu and the Management hub have their own permissions
 * (marketplace.list_marketplace, management.view_management), apart from products.list_products.
 */
function mpsUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

test('listing products no longer opens the marketplace pages or the management hub', function () {
    mpsUser([['products', 'list_products']]);

    $this->get('/catalog/products')->assertOk();
    foreach (['/catalog/marketplace', '/catalog/marketplace/product-master', '/catalog/marketplace/product-matching',
        '/catalog/marketplace/product-mapping', '/catalog/marketplace/listing-sync', '/catalog/marketplace/push-history', '/catalog/marketplace/listing-search',
        '/catalog/marketplace/export', '/catalog/management'] as $url) {
        $this->get($url)->assertForbidden();
    }
});

test('the marketplace permission opens the marketplace pages without the product list', function () {
    mpsUser([['marketplace', 'list_marketplace']]);

    $this->get('/catalog/marketplace/product-master')->assertOk();
    $this->get('/catalog/marketplace/push-history')->assertOk();
    $this->get('/catalog/marketplace/listing-search?q=ANY')->assertOk();
    $this->get('/catalog/products')->assertForbidden();
    $this->get('/catalog/management')->assertForbidden();
});

test('the management permission opens the management hub', function () {
    mpsUser([['management', 'view_management']]);

    $this->get('/catalog/management')->assertOk();
    $this->get('/catalog/marketplace/product-master')->assertForbidden();
});

test('the product edit page keeps its marketplace helpers on the products permission', function () {
    $listingCategory = collect(app('router')->getRoutes())->first(fn ($r) => str_contains($r->uri(), 'marketplace/products/{product}/listing-category'));
    $push = collect(app('router')->getRoutes())->first(fn ($r) => str_contains($r->uri(), 'marketplace/products/{product}/push/{platform}') && in_array('GET', $r->methods()));

    expect($listingCategory->gatherMiddleware())->toContain('permission:products,list_products')
        ->and($push->gatherMiddleware())->toContain('permission:products,list_products');
});

test('the migration gives both new permissions to every role that lists products', function () {
    $lists = Role::create(['label' => 'Lists '.uniqid()]);
    $other = Role::create(['label' => 'Other '.uniqid()]);
    DB::table('role_permissions')->insert(['role_id' => $lists->id, 'resource' => 'products', 'action' => 'list_products', 'granted' => true]);
    DB::table('role_permissions')->insert(['role_id' => $other->id, 'resource' => 'brands', 'action' => 'list_brands', 'granted' => true]);

    (require database_path('migrations/2026_12_21_000001_split_marketplace_and_management_permissions.php'))->up();

    $has = fn (Role $r, string $res, string $act) => DB::table('role_permissions')
        ->where(['role_id' => $r->id, 'resource' => $res, 'action' => $act, 'granted' => true])->exists();
    expect($has($lists, 'marketplace', 'list_marketplace'))->toBeTrue()
        ->and($has($lists, 'management', 'view_management'))->toBeTrue()
        ->and($has($other, 'marketplace', 'list_marketplace'))->toBeFalse();

    // running it again adds nothing twice
    (require database_path('migrations/2026_12_21_000001_split_marketplace_and_management_permissions.php'))->up();
    expect(DB::table('role_permissions')->where(['role_id' => $lists->id, 'resource' => 'marketplace'])->count())->toBe(1);
});
