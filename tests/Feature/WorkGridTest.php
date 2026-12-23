<?php

use App\Http\Controllers\Catalog\ProductController;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeGroup;
use App\Models\Category;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkGridRole;
use App\Models\WorkGridView;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\Catalog\WorkGridPermissionLog;
use App\Services\Catalog\WorkGridService;
use App\Services\SessionInvalidator;
use Database\Seeders\WorkGridAllSeeder;
use Illuminate\Support\Facades\DB;

/** "ตารางงานแผนก": grid views over the products, shared by role, with a work status per product. */
function workGridUser(array $actions, ?Role &$role = null): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($actions as $action) {
        [$resource, $name] = str_contains($action, '.') ? explode('.', $action) : ['work_grids', $action];
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $name, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();

    return $user->fresh();
}

/** Advanced permissions › System roles: the grids the role sees (none until ticked) */
function workGridTick(Role $role, array $gridIds): void
{
    DB::table('work_grid_role_scope_views')->insert(array_map(fn ($id) => ['role_id' => $role->id, 'work_grid_view_id' => $id], $gridIds));
}

/**
 * A custom role with one level / field mode, seeing just the given grids (Specific views):
 * [gridId => ['access' => …, 'field_mode' => …]] — the highest level and the first field mode count.
 */
function workGridCustomRole(string $name, array $userIds, array $grids): WorkGridRole
{
    $levels = ['none' => 0, 'view' => 1, 'edit' => 2, 'manage' => 3];
    $access = collect($grids)->pluck('access')->sortByDesc(fn ($a) => $levels[$a])->first() ?? 'none';
    $role = WorkGridRole::create([
        'name' => $name,
        'access' => $access,
        'field_mode' => collect($grids)->first()['field_mode'] ?? 'all',
        'view_mode' => 'specific',
    ]);
    $role->users()->sync($userIds);
    $role->visibleViews()->sync(array_keys($grids));

    return $role;
}

function workGridValue(Product $product, Attribute $attribute, string $value): void
{
    DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $attribute->id, 'value' => $value]);
}

beforeEach(function () {
    $this->video = Attribute::create(['code' => 'wg_video', 'type' => 'text']);
    $this->caption = Attribute::create(['code' => 'wg_caption', 'type' => 'text']);
    $this->none = Product::create(['sku' => 'WG-1', 'type' => 'simple']);
    $this->some = Product::create(['sku' => 'WG-2', 'type' => 'simple']);
    $this->all = Product::create(['sku' => 'WG-3', 'type' => 'simple']);
    workGridValue($this->some, $this->video, 'https://v/1');
    workGridValue($this->all, $this->video, 'https://v/2');
    workGridValue($this->all, $this->caption, 'hello');
    workGridValue($this->none, $this->caption, '  ');
    $this->grid = WorkGridView::create(['name' => 'Online: Video', 'columns' => [$this->video->id, $this->caption->id]]);
});

it('works the status out from the filled columns, unless it was set by hand', function () {
    $service = app(WorkGridService::class);
    $status = fn () => $service->rows($this->grid)->whereIn('p.id', [$this->none->id, $this->some->id, $this->all->id])->pluck('work_status', 'sku')->all();

    expect($status())->toBe(['WG-1' => 'not_started', 'WG-2' => 'in_progress', 'WG-3' => 'done']);

    DB::table('work_grid_statuses')->insert(['work_grid_view_id' => $this->grid->id, 'product_id' => $this->none->id, 'status' => 'done']);
    expect($status()['WG-1'])->toBe('done')
        ->and($service->counts($this->grid, 'WG-'))->toBe(['all' => 3, 'not_started' => 0, 'in_progress' => 1, 'done' => 2]);
});

it('shows the grids ticked for the role page\'s role, and only what custom roles open to their members', function () {
    $sale = workGridUser(['list_work_grids'], $saleRole);
    $online = workGridUser(['list_work_grids']);
    $builder = workGridUser(['list_work_grids', 'manage_work_grids']);
    $open = WorkGridView::create(['name' => 'Everyone', 'columns' => []]);
    workGridTick($saleRole, [$this->grid->id, $open->id]);
    workGridCustomRole('Online', [$online->id, $builder->id], [$this->grid->id => ['access' => 'edit', 'field_mode' => 'all']]);
    $service = app(WorkGridService::class);

    expect($service->visibleTo($sale)->pluck('access', 'id')->all())->toBe([$this->grid->id => 'view', $open->id => 'view'])
        // a custom role replaces the role page: only its grid
        ->and($service->visibleTo($online)->pluck('access', 'id')->all())->toBe([$this->grid->id => 'edit'])
        // admins manage everything, custom role or not
        ->and($service->visibleTo($builder)->pluck('access', 'id')->all())->toBe([$this->grid->id => 'manage', $open->id => 'manage']);

    $this->actingAs($online)->withSession(['permissions_version' => $online->permissions_version]);
    $this->get('/catalog/work-grids?view='.$open->id)->assertOk()
        ->assertInertia(fn ($page) => $page->where('current.id', $this->grid->id)->where('views', fn ($views) => count($views) === 1)
            ->where('can.setStatus', true)->where('can.permissions', false));
    $this->put("/catalog/work-grids/{$this->grid->id}/status", ['product_id' => $this->none->id, 'status' => 'done'])->assertRedirect();

    $this->actingAs($sale)->withSession(['permissions_version' => $sale->permissions_version]);
    $this->put("/catalog/work-grids/{$this->grid->id}/status", ['product_id' => $this->none->id, 'status' => 'done'])->assertForbidden();
});

it('leaves out the columns the role cannot view', function () {
    $user = workGridUser(['list_work_grids', 'view_attributes.view_wg_video'], $role);
    workGridTick($role, [$this->grid->id]);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->get('/catalog/work-grids?search=WG-3')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('current.columns', [['id' => $this->video->id, 'code' => 'wg_video', 'name' => 'wg_video', 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'can_add' => false, 'can_edit' => false]])
            ->where('current.hidden_columns', 1)
            ->where('rows.data.0.sku', 'WG-3')
            ->where('rows.data.0.work_status', 'done')
            ->where('rows.data.0.cells', [(string) $this->video->id => ['text' => 'https://v/2']]));
});

it('builds, sets statuses and deletes grids with the matching permissions', function () {
    $user = workGridUser(['list_work_grids', 'create_work_grids', 'manage_work_grids', 'delete_work_grids'], $role);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->post('/catalog/work-grids', ['name' => 'RD'])->assertRedirect();
    $grid = WorkGridView::where('name', 'RD')->firstOrFail();
    expect($grid->created_by)->toBe($user->id);

    $this->put("/catalog/work-grids/{$grid->id}/columns", ['columns' => [$this->caption->id]])->assertRedirect();
    expect($grid->fresh()->columnIds())->toBe([$this->caption->id]);

    $this->put("/catalog/work-grids/{$grid->id}/status", ['product_id' => $this->none->id, 'status' => 'in_progress'])->assertRedirect();
    expect(DB::table('work_grid_statuses')->where('work_grid_view_id', $grid->id)->value('status'))->toBe('in_progress');
    $this->put("/catalog/work-grids/{$grid->id}/status", ['product_id' => $this->none->id, 'status' => 'auto'])->assertRedirect();
    expect(DB::table('work_grid_statuses')->where('work_grid_view_id', $grid->id)->count())->toBe(0);

    $this->delete("/catalog/work-grids/{$grid->id}")->assertRedirect();
    expect(WorkGridView::find($grid->id))->toBeNull();

    $viewer = workGridUser(['list_work_grids']);
    $this->actingAs($viewer)->withSession(['permissions_version' => $viewer->permissions_version]);
    $this->post('/catalog/work-grids', ['name' => 'X'])->assertForbidden();
    $this->put("/catalog/work-grids/{$this->grid->id}/columns", ['columns' => []])->assertForbidden();
});

it('shows who made and last changed each product, and who set its status', function () {
    $user = workGridUser(['list_work_grids', 'manage_work_grids']);
    $user->forceFill(['first_name' => 'Nok', 'last_name' => 'Online'])->save();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
    $log = fn (string $event, string $at) => DB::table('audit_logs')->insert([
        'user_id' => $user->id, 'event' => $event, 'auditable_type' => Product::class, 'auditable_id' => $this->all->id, 'created_at' => $at,
    ]);
    // the product's own create log (made with no one signed in) gives way to ours
    DB::table('audit_logs')->where('auditable_type', Product::class)->where('auditable_id', $this->all->id)->delete();
    $log('created', '2026-01-01 08:00:00');
    $log('attribute_values_updated', '2099-01-02 09:30:00');
    $this->put("/catalog/work-grids/{$this->grid->id}/status", ['product_id' => $this->all->id, 'status' => 'in_progress']);

    $this->get('/catalog/work-grids?search=WG-3')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('rows.data.0.created_by', 'Nok Online')
            ->where('rows.data.0.updated_by', 'Nok Online')
            ->where('rows.data.0.updated_at', fn ($at) => str_starts_with($at, '2099-01-02T09:30:00'))
            ->where('rows.data.0.created_at', fn ($at) => $at !== null)
            ->where('rows.data.0.status_by', 'Nok Online')
            ->where('rows.data.0.manual', true));
});

it('saves custom roles with their members, table levels and field permissions (Advanced permissions)', function () {
    $manager = workGridUser(['list_work_grids', 'manage_work_grids']);
    $both = workGridUser(['list_work_grids']);
    $saleOnly = workGridUser(['list_work_grids'], $saleOnlyRole);
    workGridTick($saleOnlyRole, [$this->grid->id]);
    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);

    $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [
        ['id' => null, 'name' => 'Online', 'members' => [$both->id], 'access' => 'edit', 'field_mode' => 'custom', 'fields' => [
            ['attribute_id' => $this->video->id, 'view' => true, 'add' => true, 'edit' => false],
        ]],
        ['id' => null, 'name' => 'Sale', 'members' => [$both->id, $saleOnly->id], 'access' => 'view', 'field_mode' => 'all'],
    ]])->assertSessionHasNoErrors();

    $service = app(WorkGridService::class);
    $ids = [$this->video->id, $this->caption->id];
    // several custom roles: everything they give together
    expect($service->accessFor($both, $this->grid))->toBe('edit')
        ->and($service->fieldAccess($both, $this->grid, $ids))->toBe([
            $this->video->id => ['view' => true, 'add' => true, 'edit' => false],
            $this->caption->id => ['view' => true, 'add' => false, 'edit' => false],
        ])
        ->and($service->accessFor($saleOnly, $this->grid))->toBe('view')
        ->and($service->canSetStatus($saleOnly, $this->grid))->toBeFalse();

    $body = $this->getJson('/catalog/work-grids/permissions')->assertOk()->json();
    $online = collect($body['customRoles'])->firstWhere('name', 'Online');
    $sale = collect($body['customRoles'])->firstWhere('name', 'Sale');
    expect($online['members'])->toBe([$both->id])
        ->and($online)->toMatchArray(['access' => 'edit', 'field_mode' => 'custom', 'view_mode' => 'all'])
        ->and($online['fields'][$this->video->id])->toBe(['view' => true, 'add' => true, 'edit' => false])
        ->and(collect($body['grids'])->pluck('id')->all())->toContain($this->grid->id);

    // rename one, delete the other
    $this->put('/catalog/work-grids/permissions', ['deleted' => [$sale['id']], 'roles' => [
        ['id' => $online['id'], 'name' => 'Online team', 'members' => [$both->id], 'access' => 'none', 'field_mode' => 'all'],
    ]])->assertSessionHasNoErrors();
    expect(WorkGridRole::pluck('name')->all())->toBe(['Online team'])
        ->and(app(WorkGridService::class)->accessFor($both, $this->grid))->toBe('none')
        // out of every custom role: back to the role page
        ->and(app(WorkGridService::class)->accessFor($saleOnly, $this->grid))->toBe('view');

    // only Manage Work Grids opens the dialog
    $this->actingAs($saleOnly)->withSession(['permissions_version' => $saleOnly->permissions_version]);
    $this->getJson('/catalog/work-grids/permissions')->assertForbidden();
    $this->put('/catalog/work-grids/permissions', ['roles' => []])->assertForbidden();
});

it('lets a grid\'s creator manage it', function () {
    $creator = workGridUser(['list_work_grids', 'create_work_grids']);
    $this->actingAs($creator)->withSession(['permissions_version' => $creator->permissions_version]);
    $this->post('/catalog/work-grids', ['name' => 'Mine'])->assertRedirect();
    $grid = WorkGridView::where('name', 'Mine')->firstOrFail();

    $this->put("/catalog/work-grids/{$grid->id}/columns", ['columns' => [$this->video->id]])->assertRedirect();
    $this->put("/catalog/work-grids/{$this->grid->id}/columns", ['columns' => []])->assertForbidden();
});

it('goes by the role page for users in no custom role', function () {
    $statusOnly = workGridUser(['list_work_grids', 'edit_work_status'], $statusRole);
    $dataOnly = workGridUser(['list_work_grids', 'edit_work_data'], $dataRole);
    $reader = workGridUser(['list_work_grids'], $readerRole);
    foreach ([$statusRole, $dataRole, $readerRole] as $role) {
        workGridTick($role, [$this->grid->id]);
    }
    $service = app(WorkGridService::class);
    $ids = [$this->video->id];

    expect($service->accessFor($statusOnly, $this->grid))->toBe('edit')
        ->and($service->canSetStatus($statusOnly, $this->grid))->toBeTrue()
        ->and($service->fieldAccess($statusOnly, $this->grid, $ids)[$this->video->id])->toBe(['view' => true, 'add' => false, 'edit' => false])
        ->and($service->canSetStatus($dataOnly, $this->grid))->toBeFalse()
        ->and($service->fieldAccess($dataOnly, $this->grid, $ids)[$this->video->id])->toBe(['view' => true, 'add' => true, 'edit' => true])
        ->and($service->accessFor($reader, $this->grid))->toBe('view')
        ->and($service->canSetStatus($reader, $this->grid))->toBeFalse();

    $this->actingAs($statusOnly)->withSession(['permissions_version' => $statusOnly->permissions_version]);
    $this->put("/catalog/work-grids/{$this->grid->id}/status", ['product_id' => $this->none->id, 'status' => 'done'])->assertRedirect();
    $this->actingAs($dataOnly)->withSession(['permissions_version' => $dataOnly->permissions_version]);
    $this->put("/catalog/work-grids/{$this->grid->id}/status", ['product_id' => $this->none->id, 'status' => 'done'])->assertForbidden();
});

it('shows each system role what the role page gives it in Advanced permissions', function () {
    $manager = workGridUser(['list_work_grids', 'manage_work_grids']);
    // views the video only, edits nothing
    workGridUser(['list_work_grids', 'edit_work_status', 'view_attributes.view_wg_video'], $limited);
    workGridUser(['list_work_grids'], $open);

    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);
    $roles = collect($this->getJson('/catalog/work-grids/permissions')->assertOk()->json('systemRoles'))->keyBy('id');

    expect($roles[$limited->id]['access'])->toBe('edit')
        ->and($roles[$limited->id]['edit_status'])->toBeTrue()
        ->and($roles[$limited->id]['limits'])->toBe(['view' => [$this->video->id], 'edit' => []])
        ->and($roles[$open->id]['access'])->toBe('view')
        ->and(count($roles[$open->id]['limits']['view']))->toBe(2);
});

it('opens the work grids page to a custom role member with no role at all', function () {
    $member = User::factory()->create();
    $member->forceFill(['enabled' => true])->save();
    $manager = workGridUser(['list_work_grids', 'manage_work_grids']);

    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);
    $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [
        ['id' => null, 'name' => 'SR', 'members' => [$member->id], 'access' => 'edit', 'field_mode' => 'custom', 'fields' => [
            ['attribute_id' => $this->video->id, 'view' => true, 'add' => true, 'edit' => true],
        ]],
    ]])->assertSessionHasNoErrors();

    $member = $member->fresh();
    expect($member->hasPermission('work_grids', 'list_work_grids'))->toBeTrue()
        ->and($member->hasPermission('work_grids', 'view_products'))->toBeTrue()
        ->and($member->hasPermission('work_grids', 'edit_products'))->toBeTrue()
        ->and($member->hasPermission('products', 'list_products'))->toBeFalse();

    $this->actingAs($member)->withSession(['permissions_version' => $member->permissions_version]);
    $this->get('/catalog/work-grids')->assertOk()
        ->assertInertia(fn ($page) => $page->where('current.id', $this->grid->id)
            ->where('current.columns', [['id' => $this->video->id, 'code' => 'wg_video', 'name' => 'wg_video', 'type' => 'text', 'filter' => 'text', 'sortable' => true, 'can_add' => true, 'can_edit' => true]])
            ->where('can.openProduct', true)
            ->where('can.setStatus', true));
    $this->get('/catalog/products')->assertOk();
    $this->get("/catalog/products/{$this->all->id}/edit")->assertOk();
    $this->get('/catalog/marketplace/product-master')->assertForbidden();
});

it('shows and changes a user\'s work grid custom roles on the user edit page', function () {
    $member = workGridUser([]);
    $admin = workGridUser(['manage_work_grids', 'users.edit_users', 'users.list_users']);
    $hr = workGridUser(['users.edit_users', 'users.list_users']);
    $sr = workGridCustomRole('SR', [], [$this->grid->id => ['access' => 'edit', 'field_mode' => 'all']]);

    $this->actingAs($admin)->withSession(['permissions_version' => $admin->permissions_version]);
    $this->get("/system/user/{$member->id}/edit")->assertOk()
        ->assertInertia(fn ($page) => $page->where('user.work_grid_role_ids', [])->where('workGrids', [])->where('canManageWorkGrids', true));

    $this->put("/system/user/{$member->id}/access", ['groups' => [], 'roles' => [], 'work_grid_roles' => [$sr->id]])->assertSessionHasNoErrors();
    $this->get("/system/user/{$member->id}/edit")->assertOk()
        ->assertInertia(fn ($page) => $page->where('user.work_grid_role_ids', [$sr->id])
            ->where('workGrids.0.id', $this->grid->id)
            ->where('workGrids.0.access', 'edit')
            ->where('workGrids.0.source', 'custom')
            ->where('workGrids.0.via', ['SR'])
            ->where('workGrids.0.fields_view', 2)
            ->where('workGrids.0.set_status', true));

    // without Manage Work Grids: groups and roles yes, custom roles no
    $this->actingAs($hr)->withSession(['permissions_version' => $hr->permissions_version]);
    $this->put("/system/user/{$member->id}/access", ['groups' => [], 'roles' => [], 'work_grid_roles' => []])->assertForbidden();
    $this->put("/system/user/{$member->id}/access", ['groups' => [], 'roles' => [], 'work_grid_roles' => [$sr->id]])->assertSessionHasNoErrors();
    expect(DB::table('work_grid_role_user')->where('user_id', $member->id)->pluck('work_grid_role_id')->all())->toBe([$sr->id]);
});

it('lists an attribute family\'s groups for Customize Field', function () {
    $family = AttributeFamily::create(['code' => 'wg_family', 'name' => 'WG family']);
    $group = AttributeGroup::create(['code' => 'wg_media', 'name' => 'Media']);
    DB::table('family_attributes')->insert([
        ['family_id' => $family->id, 'attribute_id' => $this->caption->id, 'attribute_group_id' => $group->id, 'sort_order' => 2],
        ['family_id' => $family->id, 'attribute_id' => $this->video->id, 'attribute_group_id' => $group->id, 'sort_order' => 1],
    ]);
    $user = workGridUser(['list_work_grids', 'manage_work_grids']);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $empty = AttributeFamily::create(['code' => 'wg_empty', 'name' => 'Empty']);
    $this->getJson('/catalog/work-grids/family-groups?'.http_build_query(['ids' => [$family->id, $empty->id]]))->assertOk()
        ->assertExactJson(['families' => [
            (string) $family->id => [['id' => $group->id, 'code' => 'wg_media', 'name' => 'Media', 'attribute_ids' => [$this->video->id, $this->caption->id]]],
            (string) $empty->id => [],
        ]]);
    // the dialogs' lists come only when asked for (as Customize Field opens), not on every tab
    $this->get('/catalog/work-grids')->assertOk()
        ->assertInertia(fn ($page) => $page->missing('attributeFamilies')->missing('attributeOptions')
            ->reloadOnly(['attributeFamilies', 'attributeOptions'], fn ($reload) => $reload
                ->where('attributeFamilies', fn ($families) => collect($families)->contains('code', 'wg_family'))
                ->where('attributeOptions', fn ($options) => collect($options)->contains('id', $this->video->id))));
});

it('lists the product groups bound to attribute families for Customize Field', function () {
    $family = AttributeFamily::create(['code' => 'wg_pg_family', 'name' => 'PG family']);
    $other = AttributeFamily::create(['code' => 'wg_pg_other', 'name' => 'Other']);
    $group = Category::create(['code' => 'wg_pg', 'name' => 'Pumps']);
    Category::create(['code' => 'wg_pg_unbound', 'name' => 'Unbound']);
    DB::table('category_attribute_family')->insert([
        ['category_id' => $group->id, 'family_id' => $family->id],
        ['category_id' => $group->id, 'family_id' => $other->id],
    ]);
    $user = workGridUser(['list_work_grids', 'manage_work_grids']);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $groups = collect($this->getJson('/catalog/work-grids/product-groups')->assertOk()->json('groups'))->keyBy('code');
    expect($groups->has('wg_pg_unbound'))->toBeFalse()
        ->and($groups['wg_pg']['name'])->toBe('Pumps')
        ->and($groups['wg_pg']['family_ids'])->toEqualCanonicalizing([$family->id, $other->id]);
});

it('takes more than 300 columns at once (Customize Field "add all")', function () {
    $ids = collect(range(1, 320))->map(fn ($i) => Attribute::create(['code' => "wg_many_{$i}", 'type' => 'text'])->id)->all();
    $user = workGridUser(['list_work_grids', 'manage_work_grids']);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->put("/catalog/work-grids/{$this->grid->id}/columns", ['columns' => $ids])->assertSessionHasNoErrors();
    expect($this->grid->fresh()->columnIds())->toHaveCount(320);
    $this->get('/catalog/work-grids')->assertOk()->assertInertia(fn ($page) => $page->where('current.total_columns', 320));
});

it('opens the products to custom role members, narrowed to their fields', function () {
    $other = Attribute::create(['code' => 'wg_other', 'type' => 'text']);
    $member = workGridUser([]);
    $viewer = workGridUser([]);
    $editRole = workGridCustomRole('SR', [$member->id], [$this->grid->id => ['access' => 'edit', 'field_mode' => 'custom']]);
    DB::table('work_grid_role_fields')->insert([
        ['work_grid_role_id' => $editRole->id, 'attribute_id' => $this->video->id, 'can_view' => true, 'can_add' => true, 'can_edit' => true],
        ['work_grid_role_id' => $editRole->id, 'attribute_id' => $this->caption->id, 'can_view' => false, 'can_add' => true, 'can_edit' => false],
    ]);
    workGridCustomRole('Look', [$viewer->id], [$this->grid->id => ['access' => 'view', 'field_mode' => 'all']]);

    $member = $member->fresh();
    $viewer = $viewer->fresh();
    // their own permissions, not the role page's products.* (which open the marketplace too)
    expect($member->hasPermission('work_grids', 'view_products'))->toBeTrue()
        ->and($member->hasPermission('work_grids', 'edit_products'))->toBeTrue()
        ->and($member->hasPermission('products', 'list_products'))->toBeFalse()
        ->and($member->hasPermission('products', 'edit_products'))->toBeFalse()
        ->and($viewer->hasPermission('work_grids', 'view_products'))->toBeTrue()
        ->and($viewer->hasPermission('work_grids', 'edit_products'))->toBeFalse();

    $policy = app(AttributeAccessPolicy::class);
    expect($policy->canViewAttribute($member, $this->video))->toBeTrue()
        ->and($policy->canViewAttribute($member, $other))->toBeFalse()
        // Can add without Can view: filling a field means seeing it
        ->and($policy->canViewAttribute($member, $this->caption))->toBeTrue()
        ->and($policy->canEditAttribute($member, $this->video))->toBeTrue()
        ->and($policy->canEditAttribute($member, $this->caption))->toBeFalse()
        ->and($policy->canAddAttribute($member, $this->caption))->toBeTrue()
        ->and($policy->canEditAttribute($viewer, $this->video))->toBeFalse();

    // Can add: open on a product without a value in it, shut once it has one
    $controller = app(ProductController::class);
    $forProduct = new ReflectionMethod($controller, 'forProduct');
    $canEdit = new ReflectionMethod($controller, 'canUserEditAttribute');
    $forProduct->invoke($controller, $this->some);
    expect($canEdit->invoke($controller, $member, $this->caption))->toBeTrue();
    $forProduct->invoke($controller, $this->all);
    expect($canEdit->invoke($controller, $member, $this->caption))->toBeFalse()
        ->and($canEdit->invoke($controller, $member, $this->video))->toBeTrue();

    $this->actingAs($viewer)->withSession(['permissions_version' => $viewer->permissions_version]);
    $this->get('/catalog/products')->assertOk();
    $this->get("/catalog/products/{$this->all->id}")->assertOk();
    $this->get("/catalog/products/{$this->all->id}/edit")->assertForbidden();
    $this->get('/catalog/marketplace/product-master')->assertForbidden();
    $this->get('/catalog/products/quick-export')->assertForbidden();
    $this->get('/catalog/work-grids')->assertInertia(fn ($page) => $page->where('can.openProduct', true));
});

it('sends the cells of the columns the user shows only', function () {
    $user = workGridUser(['list_work_grids'], $role);
    workGridTick($role, [$this->grid->id]);
    $this->grid->update(['columns' => [$this->video->id, $this->caption->id]]);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    // nothing picked yet: the first ones
    $this->get('/catalog/work-grids')->assertInertia(fn ($page) => $page->where('current.shown_ids', [$this->video->id, $this->caption->id]));

    $this->put("/catalog/work-grids/{$this->grid->id}/shown-columns", ['columns' => [$this->caption->id, 999999]])->assertSessionHasNoErrors();
    $this->get('/catalog/work-grids')->assertInertia(fn ($page) => $page
        ->where('current.shown_ids', [$this->caption->id])
        ->has('current.columns', 2)
        ->where('rows.data', fn ($rows) => collect($rows)->every(fn ($r) => ! array_key_exists($this->video->id, (array) $r['cells']))));

    // someone who can't see the grid can't pick its columns
    $other = workGridUser([]);
    $this->actingAs($other)->withSession(['permissions_version' => $other->permissions_version]);
    $this->put("/catalog/work-grids/{$this->grid->id}/shown-columns", ['columns' => []])->assertForbidden();
});

it('signs custom role members in again when a grid they reach through is deleted', function () {
    $member = workGridUser([]);
    workGridCustomRole('SR', [$member->id], [$this->grid->id => ['access' => 'edit', 'field_mode' => 'all']]);
    $version = $member->fresh()->permissions_version;
    $admin = workGridUser(['list_work_grids', 'delete_work_grids']);

    $this->actingAs($admin)->withSession(['permissions_version' => $admin->permissions_version]);
    $this->delete("/catalog/work-grids/{$this->grid->id}")->assertRedirect();

    $member = $member->fresh();
    expect($member->permissions_version)->not->toBe($version)
        ->and($member->hasPermission('work_grids', 'view_products'))->toBeFalse();
});

it('shows a system role only the work grids ticked for it (Advanced permissions › System roles)', function () {
    $other = WorkGridView::create(['name' => 'Other', 'columns' => []]);
    $viewer = workGridUser(['list_work_grids', 'products.list_products'], $viewerRole);
    $manager = workGridUser(['list_work_grids', 'manage_work_grids'], $managerRole);
    $version = $viewer->permissions_version;

    // List Work Grids alone, nothing ticked: no grid at all
    expect((new WorkGridService)->visibleTo($viewer)->all())->toBe([])
        ->and((new WorkGridService)->accessFor($viewer, $this->grid))->toBe('none');

    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);
    $save = fn (array $system) => $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [], 'system' => $system])
        ->assertSessionHasNoErrors();
    $save([
        ['role_id' => $viewerRole->id, 'grids' => [$this->grid->id]],
        // a Manage Work Grids role sees every grid anyway: left as is
        ['role_id' => $managerRole->id, 'grids' => [$other->id]],
    ]);

    $service = new WorkGridService;
    expect($service->visibleTo($viewer->fresh())->pluck('id')->all())->toBe([$this->grid->id])
        ->and($service->accessFor($viewer->fresh(), $other))->toBe('none')
        ->and($service->visibleTo($manager->fresh())->pluck('id')->sort()->values()->all())->toBe([$this->grid->id, $other->id])
        ->and(DB::table('work_grid_role_scope_views')->where('role_id', $managerRole->id)->exists())->toBeFalse()
        // its users sign in again
        ->and($viewer->fresh()->permissions_version)->not->toBe($version);

    $roles = collect($this->getJson('/catalog/work-grids/permissions')->json('systemRoles'))->keyBy('id');
    expect($roles[$viewerRole->id]['scope'])->toBe([$this->grid->id])
        ->and($roles[$viewerRole->id])->not->toHaveKey('scoped');

    // a grid made later isn't in it
    $later = WorkGridView::create(['name' => 'Later', 'columns' => []]);
    expect((new WorkGridService)->accessFor($viewer->fresh(), $later))->toBe('none');

    // several roles: their ticked grids together
    $second = Role::create(['label' => 'Second '.uniqid()]);
    DB::table('role_permissions')->insert(['role_id' => $second->id, 'resource' => 'work_grids', 'action' => 'list_work_grids', 'granted' => true]);
    DB::table('work_grid_role_scope_views')->insert(['role_id' => $second->id, 'work_grid_view_id' => $later->id]);
    $viewer->roles()->attach($second->id);
    expect((new WorkGridService)->visibleTo($viewer->fresh())->pluck('id')->sort()->values()->all())->toBe([$this->grid->id, $later->id]);
    $viewer->roles()->detach($second->id);

    // all unticked: none again
    $save([['role_id' => $viewerRole->id, 'grids' => []]]);
    expect((new WorkGridService)->visibleTo($viewer->fresh())->count())->toBe(0)
        ->and(DB::table('work_grid_role_scope_views')->where('role_id', $viewerRole->id)->count())->toBe(0);
});

it('hides the work grids menu while no grid is ticked, unless the user can make or reach one otherwise', function () {
    $viewer = workGridUser(['list_work_grids'], $viewerRole);
    $creator = workGridUser(['list_work_grids'], $creatorRole);
    DB::table('role_permissions')->insert(['role_id' => $creatorRole->id, 'resource' => 'work_grids', 'action' => 'create_work_grids', 'granted' => true]);
    SessionInvalidator::users([$viewer->id, $creator->id]);

    expect($viewer->fresh()->hasPermission('work_grids', 'list_work_grids'))->toBeFalse()
        ->and($creator->fresh()->hasPermission('work_grids', 'list_work_grids'))->toBeTrue();
    $this->actingAs($viewer->fresh())->withSession(['permissions_version' => $viewer->fresh()->permissions_version]);
    $this->get('/catalog/work-grids')->assertForbidden();

    // one grid ticked: the menu is back
    DB::table('work_grid_role_scope_views')->insert(['role_id' => $viewerRole->id, 'work_grid_view_id' => $this->grid->id]);
    SessionInvalidator::users([$viewer->id]);
    expect($viewer->fresh()->hasPermission('work_grids', 'list_work_grids'))->toBeTrue();

    // deleting that grid signs the role's users in again (their menu goes)
    $version = $viewer->fresh()->permissions_version;
    $admin = workGridUser(['list_work_grids', 'delete_work_grids']);
    $this->actingAs($admin)->withSession(['permissions_version' => $admin->permissions_version]);
    $this->delete("/catalog/work-grids/{$this->grid->id}")->assertRedirect();
    expect($viewer->fresh()->permissions_version)->not->toBe($version)
        ->and($viewer->fresh()->hasPermission('work_grids', 'list_work_grids'))->toBeFalse();
});

it('seeds one "ALL" grid with every attribute, owned by an Administrator, and keeps it in step on a re-run', function () {
    $admin = workGridUser(['list_work_grids', 'manage_work_grids'], $adminRole);
    $adminRole->update(['label' => Role::ADMINISTRATOR_LABEL]);

    (new WorkGridAllSeeder)->run();
    $all = WorkGridView::where('name', 'ALL')->sole();
    $live = Attribute::orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();

    expect($all->columnIds())->toBe($live)
        ->and($all->created_by)->toBe($admin->id)
        ->and($all->position)->toBeLessThan($this->grid->fresh()->position)
        ->and(app(WorkGridService::class)->visibleTo($admin)->pluck('name')->all())->toContain('ALL');

    $this->caption->delete();
    $added = Attribute::create(['code' => 'wg_added', 'type' => 'text']);
    (new WorkGridAllSeeder)->run();

    expect(WorkGridView::where('name', 'ALL')->count())->toBe(1)
        ->and(WorkGridView::where('name', 'ALL')->sole()->columnIds())
        ->toBe([...array_values(array_diff($live, [$this->caption->id])), $added->id]);
});

it('applies View permissions: All views or Specific views, for system and custom roles', function () {
    $other = WorkGridView::create(['name' => 'Other', 'columns' => []]);
    $viewer = workGridUser(['list_work_grids'], $viewerRole);
    $member = workGridUser([]);
    $manager = workGridUser(['list_work_grids', 'manage_work_grids']);
    $custom = WorkGridRole::create(['name' => 'Online', 'access' => 'edit']);
    $custom->users()->sync([$member->id]);
    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);

    // the defaults: system roles on Specific views (nothing ticked), custom roles on All views
    $body = $this->getJson('/catalog/work-grids/permissions')->assertOk()->json();
    expect(collect($body['systemRoles'])->firstWhere('id', $viewerRole->id)['view_mode'])->toBe('specific')
        ->and(collect($body['systemRoles'])->firstWhere('id', $viewerRole->id)['members'])->toBe([$viewer->id])
        ->and(collect($body['customRoles'])->firstWhere('id', $custom->id))->toMatchArray(['access' => 'edit', 'view_mode' => 'all', 'views' => []])
        // one level, in every grid it sees
        ->and((new WorkGridService)->visibleTo($member->fresh())->pluck('access', 'id')->all())->toBe([$this->grid->id => 'edit', $other->id => 'edit']);

    $version = $viewer->permissions_version;
    $this->put('/catalog/work-grids/permissions', [
        'deleted' => [],
        'system' => [['role_id' => $viewerRole->id, 'view_mode' => 'all', 'grids' => [$this->grid->id]]],
        'roles' => [[
            'id' => $custom->id, 'name' => 'Online', 'members' => [$member->id], 'access' => 'view', 'field_mode' => 'all',
            'view_mode' => 'specific', 'views' => [$other->id],
        ]],
    ])->assertSessionHasNoErrors();

    // All views: every grid, one made later too; the ticks are kept for a switch back
    $later = WorkGridView::create(['name' => 'Later', 'columns' => []]);
    expect((new WorkGridService)->visibleTo($viewer->fresh())->pluck('id')->sort()->values()->all())->toBe([$this->grid->id, $other->id, $later->id])
        ->and($viewer->fresh()->permissions_version)->not->toBe($version)
        ->and(DB::table('work_grid_role_scope_views')->where('role_id', $viewerRole->id)->pluck('work_grid_view_id')->all())->toBe([$this->grid->id]);

    // Specific views on a custom role: only the picked grid, at the role's level
    $service = new WorkGridService;
    expect($service->visibleTo($member->fresh())->pluck('access', 'id')->all())->toBe([$other->id => 'view'])
        ->and($service->accessFor($member->fresh(), $this->grid))->toBe('none')
        ->and(WorkGridService::customPermissionsFor($member->id))->toBe(['work_grids.list_work_grids', 'work_grids.view_products'])
        ->and($service->customFieldsOf($member->fresh()))->toBe(['view' => [], 'edit' => [], 'add' => []]);

    // back to Specific views on the system role: the kept ticks again
    $this->put('/catalog/work-grids/permissions', [
        'deleted' => [], 'roles' => [],
        'system' => [['role_id' => $viewerRole->id, 'view_mode' => 'specific', 'grids' => [$this->grid->id]]],
    ])->assertSessionHasNoErrors();
    expect((new WorkGridService)->visibleTo($viewer->fresh())->pluck('id')->all())->toBe([$this->grid->id]);
});

it('shares the user\'s roles for the avatar menu: role-page roles, then work grid custom roles', function () {
    $user = workGridUser(['list_work_grids'], $role);
    workGridCustomRole('SR team', [$user->id], []);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->get('/catalog/work-grids')->assertOk()
        ->assertInertia(fn ($page) => $page->where('auth_roles', [
            ['name' => $role->label, 'kind' => 'system'],
            ['name' => 'SR team', 'kind' => 'custom'],
        ]));
});

it('gives custom role members Record permissions: add and delete records (products)', function () {
    $manager = workGridUser(['list_work_grids', 'manage_work_grids']);
    $editor = workGridUser([]);
    $viewer = workGridUser([]);
    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);
    $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [
        ['id' => null, 'name' => 'SR', 'members' => [$editor->id], 'access' => 'edit', 'field_mode' => 'all', 'can_add_records' => true, 'can_delete_records' => true],
        // a level without writes can't add / delete, whatever is sent
        ['id' => null, 'name' => 'Look', 'members' => [$viewer->id], 'access' => 'view', 'field_mode' => 'all', 'can_add_records' => true, 'can_delete_records' => true],
    ]])->assertSessionHasNoErrors();

    $roles = collect($this->getJson('/catalog/work-grids/permissions')->json('customRoles'))->keyBy('name');
    expect($roles['SR'])->toMatchArray(['can_add_records' => true, 'can_delete_records' => true])
        ->and($roles['Look'])->toMatchArray(['can_add_records' => false, 'can_delete_records' => false])
        ->and(WorkGridService::customPermissionsFor($editor->id))->toContain('work_grids.create_products', 'work_grids.delete_products')
        ->and(WorkGridService::customPermissionsFor($viewer->id))->not->toContain('work_grids.create_products')
        ->and(WorkGridService::customPermissionsFor($viewer->id))->not->toContain('work_grids.delete_products');

    $editor = $editor->fresh();
    $this->actingAs($editor)->withSession(['permissions_version' => $editor->permissions_version]);
    $this->get('/catalog/products/create')->assertOk();
    // a new product, and a copy of one — both are "add records"
    $this->post('/catalog/products', ['sku' => 'WG-NEW', 'type' => 'simple', 'enabled' => false])->assertSessionHasNoErrors()->assertRedirect();
    expect(Product::where('sku', 'WG-NEW')->exists())->toBeTrue();
    $this->post("/catalog/products/{$this->all->id}/duplicate", ['sku' => 'WG-COPY'])->assertSessionHasNoErrors()->assertRedirect();
    expect(Product::where('sku', 'WG-COPY')->exists())->toBeTrue();
    $this->delete("/catalog/products/{$this->none->id}")->assertRedirect();
    expect(Product::find($this->none->id))->toBeNull();

    $viewer = $viewer->fresh();
    $this->actingAs($viewer)->withSession(['permissions_version' => $viewer->permissions_version]);
    $this->get('/catalog/products/create')->assertForbidden();
    $this->post('/catalog/products', ['sku' => 'WG-NO', 'type' => 'simple', 'enabled' => false])->assertForbidden();
    $this->delete("/catalog/products/{$this->some->id}")->assertForbidden();
});

it('lets a grid manager (Can manage by a custom role) set roles only within their grids and people', function () {
    $other = WorkGridView::create(['name' => 'Other', 'columns' => [$this->caption->id]]);
    $lead = workGridUser([], $leadRole);
    $peer = workGridUser([]);
    $under = workGridUser([]);
    $under->forceFill(['manager_id' => $lead->id])->save();
    $outsider = workGridUser([]);
    $leads = workGridCustomRole('Lead', [$lead->id, $peer->id], [$this->grid->id => ['access' => 'manage', 'field_mode' => 'all']]);
    $hidden = workGridCustomRole('Hidden', [$peer->id], [$other->id => ['access' => 'edit', 'field_mode' => 'all']]);

    $lead = $lead->fresh();
    $this->actingAs($lead)->withSession(['permissions_version' => $lead->permissions_version]);
    $this->get('/catalog/work-grids')->assertOk()->assertInertia(fn ($page) => $page->where('can.permissions', true));

    $body = $this->getJson('/catalog/work-grids/permissions')->assertOk()->json();
    expect(collect($body['grids'])->pluck('id')->all())->toBe([$this->grid->id])
        ->and(collect($body['systemRoles'])->pluck('id')->all())->toBe([$leadRole->id])
        ->and(collect($body['customRoles'])->pluck('edit', 'name')->all())->toBe(['Lead' => 'members'])
        ->and($body['scope'])->toBe(['grids' => [$this->grid->id], 'assignable' => [$under->id]]);

    $this->put('/catalog/work-grids/permissions', [
        'deleted' => [],
        // ignored for a grid manager
        'system' => [['role_id' => $leadRole->id, 'view_mode' => 'all', 'grids' => []]],
        'roles' => [
            // made by someone else: only their people — the peer stays, the outsider can't come in, the level stays
            ['id' => $leads->id, 'name' => 'Renamed', 'members' => [$under->id, $outsider->id], 'access' => 'view', 'field_mode' => 'all'],
            // their own new role: Specific views of their grids only, their people only
            [
                'id' => null, 'name' => 'Team', 'members' => [$under->id, $outsider->id], 'access' => 'edit', 'field_mode' => 'custom',
                'fields' => [['attribute_id' => $this->video->id, 'view' => true, 'edit' => true], ['attribute_id' => $this->caption->id, 'view' => true]],
                'view_mode' => 'all', 'views' => [$this->grid->id, $other->id],
            ],
        ],
    ])->assertSessionHasNoErrors();

    $leads->refresh();
    $team = WorkGridRole::where('name', 'Team')->firstOrFail();
    expect($leads->name)->toBe('Lead')
        ->and($leads->access)->toBe('manage')
        ->and($leads->users()->pluck('users.id')->sort()->values()->all())->toBe(collect([$lead->id, $peer->id, $under->id])->sort()->values()->all())
        ->and($team->created_by)->toBe($lead->id)
        ->and($team->view_mode)->toBe('specific')
        ->and($team->visibleViews()->pluck('work_grid_views.id')->all())->toBe([$this->grid->id])
        ->and($team->users()->pluck('users.id')->all())->toBe([$under->id])
        ->and(DB::table('work_grid_system_role_settings')->where('role_id', $leadRole->id)->exists())->toBeFalse();

    // only their own roles go; a role they can't see can't be touched
    $this->put('/catalog/work-grids/permissions', ['deleted' => [$leads->id], 'roles' => []])->assertForbidden();
    $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [
        ['id' => $hidden->id, 'name' => 'Hidden', 'members' => [], 'access' => 'none', 'field_mode' => 'all'],
    ]])->assertForbidden();
    $this->put('/catalog/work-grids/permissions', ['deleted' => [$team->id], 'roles' => []])->assertSessionHasNoErrors();
    expect(WorkGridRole::find($team->id))->toBeNull();

    // no grid to manage: no Advanced permissions
    $this->actingAs($peer = $peer->fresh())->withSession(['permissions_version' => $peer->permissions_version]);
    $this->getJson('/catalog/work-grids/permissions')->assertOk();
    $this->actingAs($outsider = $outsider->fresh())->withSession(['permissions_version' => $outsider->permissions_version]);
    $this->getJson('/catalog/work-grids/permissions')->assertForbidden();
});

it('narrows the product list to a custom role member\'s Field permissions', function () {
    $member = workGridUser([]);
    $role = workGridCustomRole('SR', [$member->id], [$this->grid->id => ['access' => 'view', 'field_mode' => 'custom']]);
    DB::table('work_grid_role_fields')->insert(['work_grid_role_id' => $role->id, 'attribute_id' => $this->video->id, 'can_view' => true, 'can_add' => false, 'can_edit' => false]);

    $member = $member->fresh();
    $this->actingAs($member)->withSession(['permissions_version' => $member->permissions_version]);
    $this->get('/catalog/products?per_page=100')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('attributes', fn ($attributes) => collect($attributes)->pluck('id')->all() === [$this->video->id])
            ->where('gridData.data', fn ($rows) => collect($rows)->every(fn ($row) => collect($row['attribute_values'] ?? [])->keys()->diff([(string) $this->video->id, $this->video->id])->isEmpty())));

    $summary = $this->getJson('/catalog/products/summary')->assertOk()->json('products');
    expect(collect($summary)->flatMap(fn ($p) => collect($p['attributes'])->pluck('id'))->unique()->values()->all())->toBe([$this->video->id]);
});

it('keeps the history of Advanced permissions: role changes, system views and Customize Field', function () {
    $manager = workGridUser(['list_work_grids', 'manage_work_grids']);
    $member = workGridUser([]);
    workGridUser(['list_work_grids'], $viewerRole);
    $this->actingAs($manager)->withSession(['permissions_version' => $manager->permissions_version]);

    $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [
        ['id' => null, 'name' => 'SR', 'members' => [$member->id], 'access' => 'view', 'field_mode' => 'all'],
    ]])->assertSessionHasNoErrors();
    $role = WorkGridRole::where('name', 'SR')->firstOrFail();
    $this->put('/catalog/work-grids/permissions', [
        'deleted' => [],
        'system' => [['role_id' => $viewerRole->id, 'view_mode' => 'specific', 'grids' => [$this->grid->id]]],
        'roles' => [[
            'id' => $role->id, 'name' => 'SR team', 'members' => [], 'access' => 'edit', 'field_mode' => 'custom',
            'fields' => [['attribute_id' => $this->video->id, 'view' => true, 'edit' => true]],
        ]],
    ])->assertSessionHasNoErrors();
    // saving again with nothing changed adds nothing
    $this->put('/catalog/work-grids/permissions', ['deleted' => [], 'roles' => [[
        'id' => $role->id, 'name' => 'SR team', 'members' => [], 'access' => 'edit', 'field_mode' => 'custom',
        'fields' => [['attribute_id' => $this->video->id, 'view' => true, 'edit' => true]],
    ]]])->assertSessionHasNoErrors();
    $this->put("/catalog/work-grids/{$this->grid->id}/columns", ['columns' => [$this->video->id]])->assertSessionHasNoErrors();
    $this->put('/catalog/work-grids/permissions', ['deleted' => [$role->id], 'roles' => []])->assertSessionHasNoErrors();

    $entries = collect($this->getJson('/catalog/work-grids/permissions/history')->assertOk()->json('entries'));
    expect($entries->pluck('event')->all())->toBe([
        WorkGridPermissionLog::ROLE_DELETED,
        WorkGridPermissionLog::COLUMNS,
        WorkGridPermissionLog::SYSTEM_VIEWS,
        WorkGridPermissionLog::ROLE_UPDATED,
        WorkGridPermissionLog::ROLE_CREATED,
    ]);
    $updated = $entries->firstWhere('event', WorkGridPermissionLog::ROLE_UPDATED);
    expect($updated['old'])->toMatchArray(['name' => 'SR', 'access' => 'view', 'field_mode' => 'all', 'fields' => ['wg_video' => '']])
        ->and($updated['new'])->toMatchArray(['name' => 'SR team', 'access' => 'edit', 'field_mode' => 'custom', 'members' => [], 'fields' => ['wg_video' => 'view,edit']])
        ->and($entries->firstWhere('event', WorkGridPermissionLog::COLUMNS))->toMatchArray([
            'old' => ['name' => 'Online: Video', 'columns' => ['wg_caption']],
            'new' => ['name' => 'Online: Video', 'columns' => [], 'count' => 1],
        ])
        ->and($entries->firstWhere('event', WorkGridPermissionLog::SYSTEM_VIEWS)['new']['grids'])->toBe(['Online: Video'])
        ->and($entries->first()['user'])->not->toBeNull();

    // someone who manages no grid: no history
    $this->actingAs($member = $member->fresh())->withSession(['permissions_version' => $member->permissions_version]);
    $this->getJson('/catalog/work-grids/permissions/history')->assertForbidden();
});

it('keeps the history of grids made, renamed and deleted', function () {
    $user = workGridUser(['list_work_grids', 'create_work_grids', 'manage_work_grids', 'delete_work_grids']);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->post('/catalog/work-grids', ['name' => 'RD', 'columns' => [$this->caption->id, $this->video->id]])->assertRedirect();
    $grid = WorkGridView::where('name', 'RD')->firstOrFail();
    $this->put("/catalog/work-grids/{$grid->id}", ['name' => 'RD team'])->assertSessionHasNoErrors();
    // the same name again: nothing to record
    $this->put("/catalog/work-grids/{$grid->id}", ['name' => 'RD team'])->assertSessionHasNoErrors();
    $this->post('/catalog/work-grids', ['name' => 'Shop', 'is_ecommerce' => true])->assertRedirect();
    $this->delete("/catalog/work-grids/{$grid->id}")->assertRedirect();

    $entries = collect($this->getJson('/catalog/work-grids/permissions/history')->assertOk()->json('entries'));
    expect($entries->pluck('event')->all())->toBe([
        WorkGridPermissionLog::GRID_DELETED,
        WorkGridPermissionLog::GRID_CREATED,
        WorkGridPermissionLog::GRID_UPDATED,
        WorkGridPermissionLog::GRID_CREATED,
    ])
        ->and($entries[0]['old'])->toBe(['name' => 'RD team', 'kind' => 'products', 'count' => 2])
        ->and($entries[1]['new'])->toBe(['name' => 'Shop', 'kind' => 'ecommerce', 'columns' => []])
        ->and($entries[2])->toMatchArray(['old' => ['name' => 'RD'], 'new' => ['name' => 'RD team']])
        ->and($entries[3]['new'])->toBe(['name' => 'RD', 'kind' => 'products', 'columns' => ['wg_caption', 'wg_video']])
        ->and($entries->pluck('user')->unique()->all())->toHaveCount(1)->not->toContain(null);
});
