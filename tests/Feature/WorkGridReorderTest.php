<?php

use App\Models\Role;
use App\Models\User;
use App\Models\WorkGridView;
use Illuminate\Support\Facades\DB;

/**
 * ตารางงานแผนก › the tabs dragged into another order (WorkGridController::reorder()): one order
 * for everyone, set only by who manages every grid.
 */
function wgrUser(array $actions): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'WGR '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($actions as $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'work_grids', 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function wgrOrder(): array
{
    return WorkGridView::orderBy('position')->orderBy('id')->pluck('name')->all();
}

beforeEach(function () {
    WorkGridView::query()->delete();
    $this->owner = User::factory()->create();
    foreach (['ALL', 'Sourcing', 'R&D', 'Online'] as $i => $name) {
        $this->{str_replace('&', '', $name)} = WorkGridView::create(['name' => $name, 'created_by' => $this->owner->id, 'position' => $i + 1]);
    }
});

test('who manages every grid drags the tabs into an order everyone sees', function () {
    wgrUser(['list_work_grids', 'manage_work_grids']);

    $this->put('/catalog/work-grids/order', ['ids' => [$this->Online->id, $this->ALL->id, $this->RD->id, $this->Sourcing->id]])->assertRedirect();

    expect(wgrOrder())->toBe(['Online', 'ALL', 'R&D', 'Sourcing'])
        ->and(WorkGridView::orderBy('position')->pluck('position')->all())->toBe([1, 2, 3, 4]);
    // the page says who may
    expect(inertiaPropsWithDeferred($this->get('/catalog/work-grids'))['can']['reorder'])->toBeTrue();
});

test('without managing every grid the order stays', function () {
    wgrUser(['list_work_grids', 'create_work_grids']);

    $this->put('/catalog/work-grids/order', ['ids' => [$this->Online->id, $this->ALL->id]])->assertForbidden();

    expect(wgrOrder())->toBe(['ALL', 'Sourcing', 'R&D', 'Online']);
});

test('a list that is not the tabs the user sees is refused', function () {
    wgrUser(['list_work_grids', 'manage_work_grids']);

    // one missing; one twice; a grid that isn't there
    $this->put('/catalog/work-grids/order', ['ids' => [$this->Online->id, $this->ALL->id, $this->RD->id]])->assertStatus(422);
    $this->put('/catalog/work-grids/order', ['ids' => [$this->Online->id, $this->Online->id, $this->RD->id, $this->ALL->id]])->assertSessionHasErrors('ids.0');
    $this->put('/catalog/work-grids/order', ['ids' => [999999, $this->ALL->id, $this->RD->id, $this->Sourcing->id]])->assertStatus(422);

    expect(wgrOrder())->toBe(['ALL', 'Sourcing', 'R&D', 'Online']);
});
