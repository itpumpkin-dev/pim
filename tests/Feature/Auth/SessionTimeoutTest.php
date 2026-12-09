<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

/**
 * The session-timeout dialog (resources/js/components/session-timeout-dialog.tsx): the idle
 * lifetime shared with the page, and the keep-alive ping behind "ทำงานต่อ".
 */
test('the keep-alive ping answers a signed-in user and refuses a guest', function () {
    $user = User::factory()->create()->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version])
        ->get('/session/keep-alive')->assertNoContent();

    Auth::logout();
    $this->getJson('/session/keep-alive')->assertUnauthorized();
});

test('pages share the session lifetime, and whether the user is remembered', function () {
    config(['session.lifetime' => 45]);
    $user = User::factory()->create();
    $share = function (array $cookies = []) use ($user) {
        $request = Request::create('/dashboard', 'GET', [], $cookies);
        $request->setLaravelSession(app('session.store'));
        $request->setUserResolver(fn () => $user);

        return app(HandleInertiaRequests::class)->share($request)['session_timeout'];
    };

    expect($share())->toBe(['lifetime' => 45, 'remembered' => false])
        ->and($share([Auth::guard('web')->getRecallerName() => 'x'])['remembered'])->toBeTrue();

    $guest = Request::create('/');
    $guest->setLaravelSession(app('session.store'));
    expect(app(HandleInertiaRequests::class)->share($guest)['session_timeout'])->toBeNull();
});
