<?php

namespace App\Services;

use App\Events\UserPermissionsChanged;
use App\Models\Role;
use App\Models\User;
use App\Models\UserGroup;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Marks users' effective permissions as changed, by bumping
 * `users.permissions_version`: their cached permission list (keyed by that
 * version, server and client) is rebuilt on their next request, and an open
 * page is told to refresh (UserPermissionsChanged). They stay signed in —
 * EnsureFreshPermissions only syncs the session's copy of the version.
 * (The name is from when a change signed them out.)
 */
class SessionInvalidator
{
    /**
     * Bump the permissions version for a set of user ids: their next
     * request reads a fresh permission list, and an open page is told to
     * refresh.
     *
     * @param  iterable<int>  $userIds
     */
    public static function users(iterable $userIds): void
    {
        $ids = Collection::make($userIds)->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isNotEmpty()) {
            User::whereIn('id', $ids)->increment('permissions_version');

            // Bust the permissions cache for the affected users
            foreach ($ids as $id) {
                $user = User::find($id);
                if ($user) {
                    Cache::forget("user:{$id}:permissions:v{$user->permissions_version}");
                    Cache::forget("user:{$id}:permissions:v".($user->permissions_version - 1));
                    Cache::forget("user:{$id}:permissions:v".($user->permissions_version + 1));
                }
            }

            $ids->each(fn (int $id) => event(new UserPermissionsChanged($id)));
        }
    }

    /**
     * Same as {@see self::users()}, but without the "refresh the page"
     * notice for whoever is making the change themselves — they already know
     * what they just changed. Everyone else affected is notified as normal.
     *
     * If the actor is themselves in the affected set (e.g. editing a role
     * they hold, directly or via a group), their `getAllPermissions()`
     * result is still cached forever under the *old* `permissions_version`
     * — skipping them entirely would leave them looking at stale (e.g.
     * read-only) permissions for the rest of the session. So their version
     * is bumped too, busting that cache, but their session's stored version
     * is synced to match right away.
     *
     * @param  iterable<int>  $userIds
     */
    public static function usersExceptCurrentActor(iterable $userIds): void
    {
        $actingUserId = auth()->id();
        $ids = Collection::make($userIds)->map(fn ($id) => (int) $id)->unique()->values();

        static::users($ids->reject(fn (int $id) => $id === $actingUserId));

        if ($actingUserId !== null && $ids->contains($actingUserId)) {
            $actor = User::find($actingUserId);

            if ($actor) {
                $actor->increment('permissions_version');
                request()->session()->put('permissions_version', $actor->permissions_version);

                // Bust the permissions cache for the acting user
                Cache::forget("user:{$actingUserId}:permissions:v{$actor->permissions_version}");
                Cache::forget("user:{$actingUserId}:permissions:v".($actor->permissions_version - 1));
                Cache::forget("user:{$actingUserId}:permissions:v".($actor->permissions_version + 1));
            }
        }
    }

    /**
     * All user ids affected by a role: users assigned to it directly, plus
     * users who inherit it through a user group.
     *
     * @return array<int>
     */
    public static function roleUserIds(Role $role): array
    {
        $directUserIds = $role->users()->pluck('users.id');

        $groupUserIds = $role->userGroups()
            ->with('users:id')
            ->get()
            ->flatMap(fn (UserGroup $group) => $group->users->pluck('id'));

        return $directUserIds->merge($groupUserIds)->unique()->values()->all();
    }

    /**
     * @return array<int>
     */
    public static function userGroupUserIds(UserGroup $group): array
    {
        return $group->users()->pluck('users.id')->all();
    }
}
