<?php

use App\Models\Attribute;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;

/**
 * The attribute list's "ผูกกับมาสเตอร์" column: true when the attribute's options mirror a
 * catalog Master (master_source), filterable and sortable like the other yes/no columns.
 */
beforeEach(function () {
    $user = User::factory()->create();
    $user->forceFill(['enabled' => true])->save();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'attributes', 'action' => 'list_attributes', 'granted' => true]);
    $user = $user->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    Attribute::create(['code' => 'hm_bound', 'name' => 'HM Bound', 'type' => 'select', 'master_source' => 'brands']);
    Attribute::create(['code' => 'hm_free', 'name' => 'HM Free', 'type' => 'select', 'master_source' => null]);
});

/** the codes and has_master values of the hm_* rows the list returns, in order */
function hmRows(AssertableInertia $page): array
{
    return collect($page->toArray()['props']['gridData']['data'])
        ->filter(fn ($row) => str_starts_with($row['code'], 'hm_'))
        ->mapWithKeys(fn ($row) => [$row['code'] => $row['has_master']])
        ->all();
}

test('the list shows whether each attribute is bound to a master', function () {
    $this->get('/catalog/attributes?per_page=50&search=hm_')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => expect(hmRows($page))->toBe(['hm_bound' => true, 'hm_free' => false]));
});

test('it filters and sorts on it', function () {
    $this->get('/catalog/attributes?search=hm_&filters[has_master]=1')
        ->assertInertia(fn (AssertableInertia $page) => expect(hmRows($page))->toBe(['hm_bound' => true]));
    $this->get('/catalog/attributes?search=hm_&filters[has_master]=0')
        ->assertInertia(fn (AssertableInertia $page) => expect(hmRows($page))->toBe(['hm_free' => false]));

    $this->get('/catalog/attributes?search=hm_&sort=has_master&dir=desc')
        ->assertInertia(fn (AssertableInertia $page) => expect(array_keys(hmRows($page)))->toBe(['hm_bound', 'hm_free']));
    $this->get('/catalog/attributes?search=hm_&sort=has_master&dir=asc')
        ->assertInertia(fn (AssertableInertia $page) => expect(array_keys(hmRows($page)))->toBe(['hm_free', 'hm_bound']));
});

test('the export has the column and honours its filter', function () {
    $response = $this->get('/catalog/attributes/export?format=csv&search=hm_&filters[has_master]=1')->assertOk();
    $csv = file_get_contents($response->baseResponse->getFile()->getPathname());

    expect($csv)->toContain('has_master')->toContain('hm_bound')->not->toContain('hm_free');
});

test('sorting by it is reported back to the page', function () {
    $this->get('/catalog/attributes?search=hm_&sort=has_master&dir=desc')
        ->assertInertia(fn (AssertableInertia $page) => $page->where('filters.sort', 'has_master')->where('filters.dir', 'desc'));
});
