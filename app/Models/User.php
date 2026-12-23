<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Database\Eloquent\SoftDeletes;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use Auditable, HasFactory, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'username',
        'name_prefix',
        'employee_id',
        'lark_employee_id',
        'lark_enterprise_email',
        'password_hash',
        'first_name',
        'last_name',
        'phone',
        'email',
        'avatar_path',
        'department_id',
        'job_position_id',
        'manager_id',
        'enabled',
        'catalog_locale_id',
        'ui_locale_id',
        'catalog_scope_id',
        'default_tree_id',
        'timezone',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password_hash',
        'remember_token',
    ];

    /**
     * The accessors to append to the model's array/JSON form.
     *
     * @var list<string>
     */
    protected $appends = [
        'name',
        'avatar_url',
    ];

    /**
     * Per-instance memoized result of getAllPermissions() — see that
     * method's docblock for why.
     */
    private ?array $permissionsCache = null;

    /**
     * getAllPermissions() as lookups, built once with it: `all` "resource.action" => true, and
     * `resources` every "resource" some permission starts with ("resource.") => true. A page can
     * check one permission per field and group (the work grids: thousands of checks against
     * thousands of permissions) — a hash lookup each instead of a scan of the list.
     *
     * @var array{all: array<string, true>, resources: array<string, true>}|null
     */
    private ?array $permissionIndex = null;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password_hash' => 'hashed',
            'enabled' => 'boolean',
            'last_login_at' => 'datetime',
            'login_count' => 'integer',
            'permissions_version' => 'integer',
        ];
    }

    /**
     * Get the password column used for authentication.
     */
    public function getAuthPassword(): string
    {
        return $this->password_hash;
    }

    /**
     * The user's full display name, derived from first_name + last_name.
     */
    protected function name(): Attribute
    {
        return Attribute::make(
            get: fn () => trim("{$this->first_name} {$this->last_name}"),
        );
    }

    protected function avatarUrl(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->avatar_path ? Storage::disk('public')->url($this->avatar_path) : null,
        );
    }

    public function catalogLocale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'catalog_locale_id');
    }

    public function uiLocale(): BelongsTo
    {
        return $this->belongsTo(Locale::class, 'ui_locale_id');
    }

    public function catalogScope(): BelongsTo
    {
        return $this->belongsTo(Channel::class, 'catalog_scope_id');
    }

    public function defaultTree(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'default_tree_id');
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function jobPosition(): BelongsTo
    {
        return $this->belongsTo(JobPosition::class);
    }

    /** The user this user reports to (their manager / supervisor). */
    public function manager(): BelongsTo
    {
        return $this->belongsTo(self::class, 'manager_id');
    }

    /** Users who report directly to this user. */
    public function subordinates(): HasMany
    {
        return $this->hasMany(self::class, 'manager_id');
    }

    /**
     * IDs of every user below this one in the reporting tree (direct and
     * indirect). Used to keep the manager picker from creating a loop.
     *
     * @return array<int, int>
     */
    public function descendantIds(): array
    {
        $ids = [];
        $frontier = [$this->id];

        while ($frontier !== []) {
            $children = self::whereIn('manager_id', $frontier)
                ->whereNotIn('id', $ids)
                ->pluck('id')
                ->all();

            if ($children === []) {
                break;
            }

            $ids = array_merge($ids, $children);
            $frontier = $children;
        }

        return $ids;
    }

    public function roles(): BelongsToMany
    {
        return $this->belongsToMany(Role::class, 'user_role');
    }

    /**
     * All of this user's "resource.action" permission strings (own roles
     * plus roles inherited through a group), cached per-user until their
     * `permissions_version` changes. SessionInvalidator bumps that version
     * the moment a role/group/permission change could affect them — so
     * keying the cache on it needs no separate invalidation: the next read
     * after a change misses the old entry and builds the new list.
     *
     * Every permission check in the app (hasPermission(),
     * hasAnyPermissionForResource()) reads from this single cached list
     * instead of its own fresh query — previously each one re-queried role/
     * group/role_permissions from scratch, which added up fast on pages
     * that check dozens of attributes/groups in a loop (e.g. the product
     * grid and edit page), and ran unconditionally on every single
     * navigation via HandleInertiaRequests' shared `auth.permissions` prop.
     *
     * Also memoized on the instance itself: `$request->user()` resolves to
     * the same object for the whole request, so a page checking permissions
     * dozens of times in a loop hits this in-memory array after the first
     * call instead of round-tripping to the cache store every time.
     */
    public function getAllPermissions(): array
    {
        if ($this->permissionsCache !== null) {
            return $this->permissionsCache;
        }

        return $this->permissionsCache = Cache::rememberForever(
            "user:{$this->id}:permissions:v{$this->permissions_version}",
            function () {
                $directPermissions = $this->roles()
                    ->where('roles.is_active', true)
                    ->join('role_permissions', 'roles.id', '=', 'role_permissions.role_id')
                    ->where('role_permissions.granted', true)
                    ->select('role_permissions.resource', 'role_permissions.action')
                    ->get()
                    ->map(function ($item) {
                        return $item->resource . '.' . $item->action;
                    });

                $groupPermissions = $this->groups()
                    ->where('user_groups.is_active', true)
                    ->join('role_user_group', 'user_groups.id', '=', 'role_user_group.group_id')
                    ->join('roles', 'role_user_group.role_id', '=', 'roles.id')
                    ->where('roles.is_active', true)
                    ->join('role_permissions', 'roles.id', '=', 'role_permissions.role_id')
                    ->where('role_permissions.granted', true)
                    ->select('role_permissions.resource', 'role_permissions.action')
                    ->get()
                    ->map(function ($item) {
                        return $item->resource . '.' . $item->action;
                    });

                // Plain array merge+dedupe, not $collection->concat()->unique() —
                // ->map() above returns an Eloquent\Collection whenever the
                // source list was empty (Eloquent's map() only downgrades to a
                // base Support\Collection via toBase() when it finds at least
                // one non-Model item — see Eloquent\Collection::map()). If
                // $directPermissions ends up empty (e.g. this user has no
                // directly-assigned role, only group-assigned ones) it stays
                // an Eloquent\Collection of strings, and concat() then keeps
                // that same class ("new static($this)"), so the merged
                // collection's ->unique() (no $key given) runs Eloquent
                // Collection's own override — which assumes every item is a
                // Model and calls $item->getKey() on it — and crashes with
                // "Call to a member function getKey() on string" the first
                // time this permission set has to be computed fresh (a cache
                // miss after permissions_version bumps, e.g. right after a
                // role/group change). Working with plain arrays here sidesteps
                // the Eloquent\Collection type entirely, so this can't recur.
                // a member of a work grids custom role (Advanced permissions) opens the work grids and,
                // by their level there, the product list / edit page — without any role; which grids
                // and fields: the custom roles (WorkGridService)
                $permissions = array_merge(
                    $directPermissions->all(),
                    $groupPermissions->all(),
                    \App\Services\Catalog\WorkGridService::customPermissionsFor($this->id),
                );

                // a role set to "only the chosen work grids" with none chosen: no work grids menu
                return \App\Services\Catalog\WorkGridService::withoutEmptyGridMenu($this->id, array_values(array_unique($permissions)));
            }
        );
    }

    public function hasPermission(string $resource, string $action): bool
    {
        return isset($this->permissionIndex()['all']["{$resource}.{$action}"]);
    }

    /** @return array{all: array<string, true>, resources: array<string, true>} */
    private function permissionIndex(): array
    {
        if ($this->permissionIndex !== null) {
            return $this->permissionIndex;
        }
        $all = [];
        $resources = [];
        foreach ($this->getAllPermissions() as $permission) {
            $all[$permission] = true;
            // every prefix ending before a dot, as str_starts_with($permission, "{$resource}.") would match
            $dot = -1;
            while (($dot = strpos($permission, '.', $dot + 1)) !== false) {
                $resources[substr($permission, 0, $dot)] = true;
            }
        }

        return $this->permissionIndex = ['all' => $all, 'resources' => $resources];
    }

    /**
     * Whether this user holds the built-in "Administrator" role, directly or
     * through a group. Only Administrators may set/change a password on the
     * user edit form — a regular user can't edit their own or anyone else's
     * from there (see UserController::update()).
     */
    public function isAdministrator(): bool
    {
        if ($this->roles->contains(fn (Role $role) => $role->label === 'Administrator' && $role->is_active)) {
            return true;
        }

        return $this->groups()->where('user_groups.is_active', true)->whereHas('roles', fn ($q) => $q->where('label', 'Administrator')->where('roles.is_active', true))->exists();
    }

    public function hasAnyPermissionForResource(string $resource): bool
    {
        return isset($this->permissionIndex()['resources'][$resource]);
    }

    public function groups(): BelongsToMany
    {
        return $this->belongsToMany(UserGroup::class, 'user_group_user', 'user_id', 'group_id');
    }

    /**
     * Per-instance memoization of allowedShopIds(), keyed by platform id —
     * same rationale as $permissionsCache: a single request can call
     * canAccessShop() once per shop row rendered (product mapping pages list
     * every shop for a platform), so this avoids re-querying
     * role_sales_platform_shop on every one of them.
     *
     * @var array<int, array<int, int>|null>
     */
    private array $allowedShopIdsCache = [];

    /**
     * This user's shop whitelist for one platform (own roles + roles
     * inherited through a group, same union as getAllPermissions()) — null
     * means unrestricted (every shop of that platform is allowed), an array
     * means only those shop ids are (which can legitimately be empty — a
     * role that turned the restriction on but picked zero shops is blocked
     * from the whole platform, not unrestricted). Whether a role restricts a
     * platform at all is its own toggle (Role::restrictedPlatforms()), kept
     * separate from the whitelist itself (Role::salesPlatformShops()) so
     * "restricted to zero shops" and "not restricted" can't collapse into
     * the same state. Any role held that hasn't turned the restriction on
     * for this platform makes the whole result unrestricted (same "most
     * permissive role wins" logic hasPermission() already uses via
     * getAllPermissions()'s union).
     *
     * @return array<int, int>|null
     */
    public function allowedShopIds(int $salesPlatformId): ?array
    {
        if (array_key_exists($salesPlatformId, $this->allowedShopIdsCache)) {
            return $this->allowedShopIdsCache[$salesPlatformId];
        }

        $roleIds = array_values(array_unique(array_merge(
            $this->roles()->where('roles.is_active', true)->pluck('roles.id')->all(),
            $this->groups()
                ->where('user_groups.is_active', true)
                ->join('role_user_group', 'user_groups.id', '=', 'role_user_group.group_id')
                ->join('roles', 'roles.id', '=', 'role_user_group.role_id')
                ->where('roles.is_active', true)
                ->pluck('role_user_group.role_id')
                ->all()
        )));

        if ($roleIds === []) {
            // No role at all — hasPermission() already denies every action
            // for this user regardless, so this result is never actually
            // consulted; kept unrestricted rather than [] purely so an empty
            // role list can't accidentally read as "blocked from everything".
            return $this->allowedShopIdsCache[$salesPlatformId] = null;
        }

        $restrictedRoleIds = DB::table('role_sales_platform_restrictions')
            ->where('sales_platform_id', $salesPlatformId)
            ->whereIn('role_id', $roleIds)
            ->pluck('role_id')
            ->unique();

        $hasUnrestrictedRole = collect($roleIds)->diff($restrictedRoleIds)->isNotEmpty();
        if ($hasUnrestrictedRole) {
            return $this->allowedShopIdsCache[$salesPlatformId] = null;
        }

        $allowed = DB::table('role_sales_platform_shop')
            ->join('sales_platform_shops', 'sales_platform_shops.id', '=', 'role_sales_platform_shop.sales_platform_shop_id')
            ->where('sales_platform_shops.sales_platform_id', $salesPlatformId)
            ->whereIn('role_sales_platform_shop.role_id', $roleIds)
            ->pluck('sales_platform_shops.id')
            ->unique()
            ->values()
            ->all();

        return $this->allowedShopIdsCache[$salesPlatformId] = $allowed;
    }

    public function canAccessShop(SalesPlatformShop $shop): bool
    {
        $allowed = $this->allowedShopIds($shop->sales_platform_id);

        return $allowed === null || in_array($shop->id, $allowed, true);
    }
}
