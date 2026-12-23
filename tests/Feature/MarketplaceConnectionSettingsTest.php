<?php

use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * รายการการเชื่อมต่อ (SalesPlatformController::connectionSettings): the platforms the user has
 * marketplace_{platform}.list_marketplace_{platform} for, and of their shops only those the
 * user's roles open.
 */
function connectionSettingsUser(array $actions): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'MCS '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($actions as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

beforeEach(function () {
    $this->shopee = SalesPlatform::firstOrCreate(['code' => 'shopee'], ['name' => 'Shopee']);
    $this->lazada = SalesPlatform::firstOrCreate(['code' => 'lazada'], ['name' => 'Lazada']);
    $this->shopeeA = SalesPlatformShop::create(['sales_platform_id' => $this->shopee->id, 'code' => 'mcs_'.uniqid(), 'name' => 'MCS Shopee A', 'is_active' => true]);
    $this->shopeeB = SalesPlatformShop::create(['sales_platform_id' => $this->shopee->id, 'code' => 'mcs_'.uniqid(), 'name' => 'MCS Shopee B', 'is_active' => true]);
    $this->lazadaA = SalesPlatformShop::create(['sales_platform_id' => $this->lazada->id, 'code' => 'mcs_'.uniqid(), 'name' => 'MCS Lazada A', 'is_active' => true]);
});

test('only the platforms the user may list, and their shops', function () {
    connectionSettingsUser([['marketplace_shopee', 'list_marketplace_shopee']]);

    $props = $this->get('/catalog/marketplace/connect')->assertOk()->viewData('page')['props'];
    $ids = collect($props['shops'])->pluck('id');

    expect(collect($props['platforms'])->pluck('value')->all())->toBe(['shopee'])
        ->and($ids)->toContain($this->shopeeA->id, $this->shopeeB->id)
        ->and($ids)->not->toContain($this->lazadaA->id);
});

test('a role limited to some shops sees only those', function () {
    $user = connectionSettingsUser([['marketplace_shopee', 'list_marketplace_shopee'], ['marketplace_lazada', 'list_marketplace_lazada']]);
    $role = $user->roles()->first();
    // Shopee limited to shop A; Lazada not limited
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $role->id, 'sales_platform_id' => $this->shopee->id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $role->id, 'sales_platform_shop_id' => $this->shopeeA->id, 'created_at' => now(), 'updated_at' => now()]);

    $ids = collect($this->get('/catalog/marketplace/connect')->assertOk()->viewData('page')['props']['shops'])->pluck('id');

    expect($ids)->toContain($this->shopeeA->id, $this->lazadaA->id)
        ->and($ids)->not->toContain($this->shopeeB->id);
});

test('without any platform list permission the page is refused', function () {
    connectionSettingsUser([]);

    $this->get('/catalog/marketplace/connect')->assertForbidden();
});
