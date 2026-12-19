<?php

use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeGroup;
use App\Models\AttributeOption;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * The product import's tips pages: the category tree, brands and a product group's option codes —
 * what a product file is filled with.
 */
function importReferenceUser(bool $canList = true): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'import_configs', 'action' => 'list_import_configs', 'granted' => $canList]);
    $user->forceFill(['enabled' => true])->save();

    return $user->fresh();
}

beforeEach(function () {
    $this->root = Category::create(['code' => 'zr', 'name' => 'Root tools']);
    $this->sub = Category::create(['code' => 'zr01', 'name' => 'Hand tools', 'parent_id' => $this->root->id]);
    $this->group = Category::create(['code' => 'zr01001', 'name' => 'Pliers', 'parent_id' => $this->sub->id]);
    $this->other = Category::create(['code' => 'zr01002', 'name' => 'Hammers', 'parent_id' => $this->sub->id]);
    Category::bumpTreeCacheVersion();

    $user = importReferenceUser();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
});

it('lists every category with its codes, root first', function () {
    $this->get('/import-export/imports/reference/categories')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('import-export/imports/reference/categories')
            ->where('rows', fn ($rows) => collect($rows)->contains(fn ($row) => $row['id'] === $this->group->id
                && collect($row['levels'])->pluck('code')->all() === ['zr', 'zr01', 'zr01001']
                && $row['levels'][2]['name'] === 'Pliers')
                && collect($rows)->contains(fn ($row) => $row['id'] === $this->sub->id && count($row['levels']) === 2)));
});

it('lists the active brands with the codes of the pbrand column', function () {
    $brand = Attribute::firstOrCreate(['code' => 'pbrand'], ['type' => 'select']);
    AttributeOption::create(['attribute_id' => $brand->id, 'code' => 'zz_pumpkin', 'admin_label' => 'ZZ PUMPKIN', 'is_active' => true]);
    AttributeOption::create(['attribute_id' => $brand->id, 'code' => 'zz_gone', 'admin_label' => 'ZZ GONE', 'is_active' => false]);

    $this->get('/import-export/imports/reference/brands')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('import-export/imports/reference/brands')
            ->where('column', 'pbrand')
            ->where('brands', fn ($brands) => collect($brands)->contains('code', 'zz_pumpkin') && ! collect($brands)->contains('code', 'zz_gone')));
});

it('lists a product group\'s option columns and their option codes', function () {
    $color = Attribute::create(['code' => 'zz_color', 'type' => 'select']);
    $features = Attribute::create(['code' => 'zz_features', 'type' => 'multiselect']);
    $text = Attribute::create(['code' => 'zz_note', 'type' => 'text']);
    $elsewhere = Attribute::create(['code' => 'zz_elsewhere', 'type' => 'select']);
    AttributeOption::create(['attribute_id' => $color->id, 'code' => 'red', 'admin_label' => 'Red', 'is_active' => true]);
    AttributeOption::create(['attribute_id' => $features->id, 'code' => 'insulated', 'admin_label' => 'Insulated', 'is_active' => true]);
    AttributeOption::create(['attribute_id' => $elsewhere->id, 'code' => 'nope', 'admin_label' => 'Nope', 'is_active' => true]);
    $group = AttributeGroup::create(['code' => 'zz_group']);
    $family = AttributeFamily::create(['code' => 'zz_family', 'name' => 'Pliers family']);
    $family->attributes()->attach([$color->id => ['attribute_group_id' => $group->id], $features->id => ['attribute_group_id' => $group->id], $text->id => ['attribute_group_id' => $group->id]]);
    DB::table('category_attribute_family')->insert(['category_id' => $this->group->id, 'family_id' => $family->id]);

    // no group picked yet: the groups to pick from (leaves only), no rows
    $this->get('/import-export/imports/reference/options')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('import-export/imports/reference/options')
            ->where('rows', [])
            ->where('groups', fn ($groups) => collect($groups)->contains(fn ($g) => $g['id'] === $this->group->id && $g['label'] === 'Root tools > Hand tools > Pliers' && $g['code'] === 'zr01001')
                && ! collect($groups)->contains('id', $this->sub->id)));

    $this->get('/import-export/imports/reference/options?category='.$this->group->id)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('category', $this->group->id)
            ->where('rows', fn ($rows) => collect($rows)->map(fn ($r) => "{$r['column']}:{$r['code']}:".($r['multiple'] ? 'm' : 's'))->sort()->values()->all()
                === ['zz_color:red:s', 'zz_features:insulated:m']));

    // a group without an option column
    $this->get('/import-export/imports/reference/options?category='.$this->other->id)->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->where('rows', []));
});

it('needs the import list permission', function () {
    $user = importReferenceUser(canList: false);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->get('/import-export/imports/reference/categories')->assertForbidden();
});

it('offers the family most product groups share as the simple products import', function () {
    $basic = AttributeFamily::create(['code' => 'zz_basic', 'name' => 'พื้นฐาน']);
    $spec = AttributeFamily::create(['code' => 'zz_spec', 'name' => 'Pliers spec']);
    $group = AttributeGroup::create(['code' => 'zz_basic_group']);
    $basic->attributes()->attach([
        Attribute::create(['code' => 'zz_name', 'type' => 'text'])->id => ['attribute_group_id' => $group->id],
        Attribute::create(['code' => 'zz_price', 'type' => 'price'])->id => ['attribute_group_id' => $group->id],
    ]);
    DB::table('category_attribute_family')->insert([
        ['category_id' => $this->group->id, 'family_id' => $basic->id],
        ['category_id' => $this->other->id, 'family_id' => $basic->id],
        ['category_id' => $this->group->id, 'family_id' => $spec->id],
    ]);
    DB::table('role_permissions')->insert(['role_id' => auth()->user()->roles()->value('roles.id'), 'resource' => 'import_configs', 'action' => 'create_import_configs', 'granted' => true]);

    $this->get('/import-export/imports/create')->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('import-export/imports/create')
            ->where('basicFamily', ['code' => 'zz_basic', 'name' => 'พื้นฐาน', 'attributes' => 2, 'marked' => false]));
});
