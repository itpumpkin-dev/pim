<?php

use App\Models\Role;
use App\Models\User;
use App\Services\SessionInvalidator;
use Illuminate\Support\Facades\DB;

/**
 * A change of permissions no longer signs the user out: their next request
 * goes through with the new permissions and the session's version is brought
 * up to date. A disabled account is still signed out.
 */
function pcsUser(): User
{
    $user = User::factory()->create();
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

test('a permission change keeps the user signed in and applies the new permissions', function () {
    $user = pcsUser();

    // no access yet
    $this->getJson('/catalog/products/export-category-tree')->assertForbidden();

    // an admin grants list_products while the user is signed in
    $role = Role::create(['label' => 'Role '.uniqid()]);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'products', 'action' => 'list_products', 'granted' => true]);
    $user->roles()->attach($role->id);
    SessionInvalidator::users([$user->id]);
    // a real request loads the user afresh; actingAs would keep this request's object (and the
    // permissions it remembers) — the session, with its old version, carries on
    $this->actingAs($user->fresh());

    $this->getJson('/catalog/products/export-category-tree')->assertOk();
    $this->assertAuthenticatedAs($user);
    expect(session('permissions_version'))->toBe($user->fresh()->permissions_version);

    // and taking it away again applies right away too
    $user->roles()->detach($role->id);
    SessionInvalidator::users([$user->id]);
    $this->actingAs($user->fresh());

    $this->getJson('/catalog/products/export-category-tree')->assertForbidden();
    $this->assertAuthenticatedAs($user);
});

test('a disabled account is still signed out', function () {
    $user = pcsUser();
    $user->forceFill(['enabled' => false])->save();

    $this->get('/catalog/products/export-category-tree')->assertRedirect(route('login'));
    $this->assertGuest();
});
