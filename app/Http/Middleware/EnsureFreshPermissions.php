<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * Logs a user out the moment their account is disabled (`enabled` is
 * re-checked against the database on every request, so a disabled account
 * can't keep working off an already-open session).
 *
 * A change of permissions (role edited, role/group membership changed, ...)
 * no longer signs anyone out: every check reads the user's permissions fresh
 * (cached under the current `permissions_version`), and the client's copy is
 * keyed by that version too, so the next visit already brings the new set.
 * The session's version is just brought up to date here; the open page
 * itself is told to refresh by the UserPermissionsChanged broadcast.
 */
class EnsureFreshPermissions
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && ! $user->enabled) {
            return $this->forceLogout($request, __('auth.disabled'));
        }

        if ($user && $request->session()->get('permissions_version') !== $user->permissions_version) {
            $request->session()->put('permissions_version', $user->permissions_version);
        }

        return $next($request);
    }

    private function forceLogout(Request $request, string $message): Response
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        $request->session()->flash('status', $message);

        if ($request->header('X-Inertia')) {
            return Inertia::location(route('login'));
        }

        return redirect()->route('login');
    }
}
