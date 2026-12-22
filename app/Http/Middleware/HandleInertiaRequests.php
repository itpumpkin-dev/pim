<?php

namespace App\Http\Middleware;

use App\Models\Locale;
use App\Models\User;
use Closure;
use Illuminate\Foundation\Inspiring;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Middleware;
use Symfony\Component\HttpFoundation\Response;

class HandleInertiaRequests extends Middleware
{
    /**
     * Inertia's JSON page responses go out with Thai (and every other non-ASCII) text as is instead
     * of \uXXXX escapes — a Thai character is 3 bytes in UTF-8 but 6 escaped, so product data shrinks
     * by about a third (≈10% after gzip) and the browser has less to parse. The first, full-HTML
     * load is left alone: its JSON sits in a <script> tag, where the default escaping is the safe one.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = parent::handle($request, $next);

        if ($response instanceof JsonResponse && $response->headers->has('X-Inertia')) {
            $response->setEncodingOptions($response->getEncodingOptions() | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }

        return $response;
    }

    /**
     * The root template that's loaded on the first page visit.
     *
     * @see https://inertiajs.com/server-side-setup#root-template
     *
     * @var string
     */
    protected $rootView = 'app';

    /**
     * Determines the current asset version.
     *
     * @see https://inertiajs.com/asset-versioning
     */
    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Define the props that are shared by default.
     *
     * @see https://inertiajs.com/shared-data
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        [$message, $author] = str(Inspiring::quotes()->random())->explode('-');

        return array_merge(parent::share($request), [
            ...parent::share($request),
            'name' => config('app.name'),
            'quote' => ['message' => trim($message), 'author' => trim($author)],
            'auth' => [
                'user' => $request->user(),
                // permissions travel as the top-level `auth_permissions` prop below; app.tsx puts them back
                // here (auth.permissions) on the client, where every page reads them
            ],
            // ~1,800 permission codes (~67 KB): sent once and remembered by the client, not with every
            // visit. Keyed by user and permissions_version, so another user or a changed set of grants
            // (SessionInvalidator bumps the version) gets a fresh copy on the next visit.
            // Not named `permissions`: a page's own prop of that name (user/role/group edit) would replace it.
            'auth_permissions' => $request->user()
                ? Inertia::once(fn () => $request->user()->getAllPermissions())
                    ->as('auth_permissions:'.$request->user()->id.':v'.$request->user()->permissions_version)
                : [],
            // the user's roles, shown in the avatar menu: role-page roles (directly or by a user
            // group) and work grid custom roles — two small queries, so always current (renames too)
            'auth_roles' => fn () => $request->user() ? $this->rolesOf($request->user()) : [],
            'status' => $request->session()->get('status'),
            'success' => $request->session()->get('success'),
            'error' => $request->session()->get('error'),
            'warning' => $request->session()->get('warning'),
            // optional {url, label} shown as a link inside the flash strip
            'flash_link' => $request->session()->get('flash_link'),
            'created_option_code' => $request->session()->get('created_option_code'),
            'locale' => app()->getLocale(),
            'locales' => Locale::active(),
            // the session-timeout dialog (session-timeout-dialog.tsx): idle minutes until the
            // session ends; "remembered" users are signed back in by the remember-me cookie, so
            // they never see it
            'session_timeout' => $request->user() ? [
                'lifetime' => (int) config('session.lifetime'),
                'remembered' => $request->hasCookie(Auth::guard('web')->getRecallerName()),
            ] : null,
        ]);
    }

    /**
     * The user's roles for the avatar menu: active role-page roles, given directly or by an active
     * user group, then the work grid custom roles they are in.
     *
     * @return list<array{name: string, kind: 'system'|'custom'}>
     */
    private function rolesOf(User $user): array
    {
        $system = DB::table('roles')
            ->where('is_active', true)
            ->where(fn ($q) => $q
                ->whereIn('id', DB::table('user_role')->where('user_id', $user->id)->select('role_id'))
                ->orWhereIn('id', DB::table('role_user_group as rg')
                    ->join('user_groups as g', 'g.id', '=', 'rg.group_id')
                    ->join('user_group_user as gu', 'gu.group_id', '=', 'rg.group_id')
                    ->where('g.is_active', true)
                    ->where('gu.user_id', $user->id)
                    ->select('rg.role_id')))
            ->orderBy('label')
            ->pluck('label')
            ->map(fn ($name) => ['name' => (string) $name, 'kind' => 'system']);
        $custom = DB::table('work_grid_roles as r')
            ->join('work_grid_role_user as ru', 'ru.work_grid_role_id', '=', 'r.id')
            ->where('ru.user_id', $user->id)
            ->orderBy('r.position')->orderBy('r.id')
            ->pluck('r.name')
            ->map(fn ($name) => ['name' => (string) $name, 'kind' => 'custom']);

        return $system->merge($custom)->values()->all();
    }
}
