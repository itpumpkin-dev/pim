<?php

use App\Models\Attribute;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Models\WorkGridView;
use App\Services\Catalog\WorkGridService;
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

it('shows a grid to the roles it is shared with, and every grid to its builders', function () {
    $online = workGridUser(['list_work_grids'], $onlineRole);
    $sale = workGridUser(['list_work_grids']);
    $builder = workGridUser(['list_work_grids', 'edit_work_grids']);
    $this->grid->roles()->sync([$onlineRole->id]);
    $open = WorkGridView::create(['name' => 'Everyone', 'columns' => []]);
    $service = app(WorkGridService::class);

    expect($service->visibleTo($online)->pluck('id')->all())->toBe([$this->grid->id, $open->id])
        ->and($service->visibleTo($sale)->pluck('id')->all())->toBe([$open->id])
        ->and($service->visibleTo($builder)->pluck('id')->all())->toBe([$this->grid->id, $open->id]);

    $this->actingAs($sale)->withSession(['permissions_version' => $sale->permissions_version]);
    $this->get('/catalog/work-grids?view='.$this->grid->id)->assertOk()
        ->assertInertia(fn ($page) => $page->where('current.id', $open->id)->where('views', fn ($views) => count($views) === 1));
    $this->put("/catalog/work-grids/{$this->grid->id}/status", ['product_id' => $this->none->id, 'status' => 'done'])->assertForbidden();
});

it('leaves out the columns the role cannot view', function () {
    $user = workGridUser(['list_work_grids', 'view_attributes.view_wg_video']);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->get('/catalog/work-grids?search=WG-3')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('current.columns', [['id' => $this->video->id, 'code' => 'wg_video', 'name' => 'wg_video', 'type' => 'text']])
            ->where('current.hidden_columns', 1)
            ->where('rows.data.0.sku', 'WG-3')
            ->where('rows.data.0.work_status', 'done')
            ->where('rows.data.0.cells', [(string) $this->video->id => ['text' => 'https://v/2']]));
});

it('builds, shares, sets statuses and deletes grids with the matching permissions', function () {
    $user = workGridUser(['list_work_grids', 'create_work_grids', 'edit_work_grids', 'delete_work_grids', 'edit_work_status'], $role);
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    $this->post('/catalog/work-grids', ['name' => 'RD', 'role_ids' => [$role->id]])->assertRedirect();
    $grid = WorkGridView::where('name', 'RD')->firstOrFail();
    expect($grid->roles->pluck('id')->all())->toBe([$role->id]);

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
    $user = workGridUser(['list_work_grids', 'edit_work_status']);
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
