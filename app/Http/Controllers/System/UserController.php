<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\StoreUserRequest;
use App\Http\Requests\System\UpdateUserRequest;
use App\Models\AuditLog;
use App\Models\Department;
use App\Models\JobPosition;
use App\Models\Locale;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\WorkGridRole;
use App\Services\Catalog\WorkGridService;
use Illuminate\Support\Facades\DB;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use App\Services\GridManager;
use App\Services\Lark\LarkEmployeeDirectory;
use App\Services\SessionInvalidator;

class UserController extends Controller
{
    public function index(Request $request)
    {
        $grid = new GridManager('user_grid');

        return Inertia::render('system/user/index', [
            'gridConfig' => $grid->getConfig(),
            'gridData' => $grid->getData($request),
            'filters' => [...$request->only(['search', 'sort', 'dir']), 'f' => $grid->headerFilters($request)],
            'managerOptions' => User::orderBy('first_name')->orderBy('last_name')
                ->get(['id', 'first_name', 'last_name', 'username'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => trim("{$u->first_name} {$u->last_name}") ?: $u->username]),
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'group_id' => ['sometimes', 'integer', 'exists:user_groups,id'],
            'role_id' => ['sometimes', 'integer', 'exists:roles,id'],
        ]);

        $query = $this->summaryQuery();

        if (! empty($validated['group_id'])) {
            $groupId = $validated['group_id'];
            $query->whereHas('groups', fn ($q) => $q->where('user_groups.id', $groupId));
        }

        if (! empty($validated['role_id'])) {
            $roleId = $validated['role_id'];
            $query->where(function ($q) use ($roleId) {
                $q->whereHas('roles', fn ($q2) => $q2->where('roles.id', $roleId))
                    ->orWhereHas('groups.roles', fn ($q2) => $q2->where('roles.id', $roleId));
            });
        }

        $users = $query->orderBy('username')->get(['id', 'username', 'first_name', 'last_name', 'email', 'enabled']);

        return response()->json([
            'total_users' => $users->count(),
            'total_groups' => UserGroup::count(),
            'total_roles' => Role::count(),
            'filters' => $validated,
            'users' => $users->map(fn (User $user) => $this->transformUserSummary($user))->values(),
        ]);
    }

    public function summaryShow(User $user): JsonResponse
    {
        $user->load($this->summaryRelations());

        return response()->json($this->transformUserSummary($user));
    }

    /**
     * @return array<string, mixed>
     */
    private function summaryRelations(): array
    {
        return [
            'roles:id,label,is_active',
            'roles.permissions' => function ($query) {
                $query->where('granted', true)->select(['id', 'role_id', 'resource', 'action']);
            },
            'groups:id,name,is_active',
            'groups.roles:id,label,is_active',
            'groups.roles.permissions' => function ($query) {
                $query->where('granted', true)->select(['id', 'role_id', 'resource', 'action']);
            },
        ];
    }

    private function summaryQuery(): Builder
    {
        return User::query()->with($this->summaryRelations());
    }

    private function mapRoleSummary(Role $role): array
    {
        return [
            'id' => $role->id,
            'label' => $role->label,
            // An inactive role grants nothing (see User::getAllPermissions()).
            'permissions' => ($role->is_active ? $role->permissions : collect())->map(fn (RolePermission $permission) => [
                'resource' => $permission->resource,
                'action' => $permission->action,
            ])->values(),
        ];
    }

    private function transformUserSummary(User $user): array
    {
        return array_merge([
            'id' => $user->id,
            'username' => $user->username,
            'name' => $user->name,
            'email' => $user->email,
            'enabled' => $user->enabled,
        ], $this->permissionsPayload($user));
    }

    /**
     * Roles/groups a user has, each with the permissions they grant, plus a
     * flattened "resource.action" list of everything the user can do.
     */
    private function permissionsPayload(User $user): array
    {
        return [
            'roles' => $user->roles->map(fn (Role $role) => $this->mapRoleSummary($role))->values(),
            'groups' => $user->groups->map(fn (UserGroup $group) => [
                'id' => $group->id,
                'name' => $group->name,
                // An inactive group grants nothing (see User::getAllPermissions()).
                'roles' => $group->is_active
                    ? $group->roles->map(fn (Role $role) => $this->mapRoleSummary($role))->values()
                    : [],
            ])->values(),
            'effective_permissions' => $user->getAllPermissions(),
        ];
    }

    public function store(StoreUserRequest $request, LarkEmployeeDirectory $directory): RedirectResponse
    {
        $user = User::create([
            'username' => $request->username,
            'employee_id' => $request->employee_id,
            // found by "ดึงข้อมูล" in Lark's directory (larkEmployee())
            'lark_employee_id' => $request->lark_employee_id ?: null,
            'lark_enterprise_email' => $request->lark_enterprise_email ?: null,
            'password_hash' => $request->password,
            'first_name' => $request->first_name,
            'last_name' => $request->last_name,
            'email' => $request->email,
            // หน้าสร้างผู้ใช้ส่งชื่อแผนก/ตำแหน่งเป็นข้อความ (ดึงมาจาก Lark หรือพิมพ์เอง)
            // ไม่ใช่ id จาก select แล้ว — ผูกเข้า master เดิมตามชื่อ ถ้ายังไม่มีก็สร้าง
            // ให้ หน้าแก้ไขผู้ใช้/รายงานที่ยังใช้ department_id/job_position_id อยู่
            // เลยทำงานได้เหมือนเดิม
            'department_id' => $this->resolveByName(Department::class, $request->department_name),
            'job_position_id' => $this->resolveByName(JobPosition::class, $request->job_position_name),
            'manager_id' => $request->manager_id,
        ]);

        // รูปที่อัปโหลดเองในหน้าสร้างผู้ใช้ชนะรูปจาก HR เสมอ
        if ($request->hasFile('avatar')) {
            $user->update(['avatar_path' => $request->file('avatar')->store('avatars', 'public')]);

            return to_route('system.user.index')->with('success', 'User created successfully.');
        }

        // ติ๊ก "ใช้รูปจากระบบ HR" ไว้หลังกดดึงข้อมูล — โหลด EMP_PHOTO มาเป็นรูปโปรไฟล์
        // ถ้าโหลดไม่ได้ (Lark ล่ม/ไม่มีรูปแล้ว) ก็ยังสร้างผู้ใช้ตามปกติ แค่ไม่มีรูป
        // ไม่ควรให้เรื่องรูปมาทำให้การสร้างผู้ใช้ทั้งคนล้ม
        if ($request->boolean('use_lark_photo') && $request->employee_id) {
            try {
                $photo = $directory->downloadPhoto(trim($request->employee_id));
                if ($photo) {
                    $path = 'avatars/'.Str::random(40).'.'.$photo['extension'];
                    Storage::disk('public')->put($path, $photo['contents']);
                    $user->update(['avatar_path' => $path]);
                }
            } catch (\RuntimeException $e) {
                report($e);

                return to_route('system.user.index')->with('warning', 'User created, but the HR photo could not be downloaded — upload one from the edit page.');
            }
        }

        return to_route('system.user.index')->with('success', 'User created successfully.');
    }

    /**
     * รูปพนักงานจาก Lark สำหรับพรีวิวในหน้าสร้างผู้ใช้หลังกด "ดึงข้อมูล" — ต้อง
     * ผ่าน backend เพราะ URL ของ Lark ใช้ tenant token ที่ห้ามส่งให้ browser
     */
    public function larkEmployeePhoto(Request $request, LarkEmployeeDirectory $directory): \Symfony\Component\HttpFoundation\Response
    {
        $validated = $request->validate(['employee_id' => ['required', 'string', 'max:50']]);

        try {
            $photo = $directory->downloadPhoto(trim($validated['employee_id']));
        } catch (\RuntimeException $e) {
            report($e);
            abort(502);
        }

        abort_unless($photo, 404);

        return response($photo['contents'], 200, [
            'Content-Type' => $photo['mime'],
            'Cache-Control' => 'private, max-age=600',
        ]);
    }

    /**
     * ปุ่ม "ดึงข้อมูล" ข้างช่อง Employee ID บนหน้าสร้างผู้ใช้ — ค้นพนักงานจาก
     * ตาราง HR ใน Lark Base ด้วย PRS_NO แล้วคืนค่าไว้เติมฟอร์ม (ไม่บันทึกอะไร)
     */
    public function larkEmployee(Request $request, LarkEmployeeDirectory $directory): JsonResponse
    {
        $validated = $request->validate(['employee_id' => ['required', 'string', 'max:50']]);

        try {
            $employee = $directory->findByEmployeeId(trim($validated['employee_id']));
        } catch (\RuntimeException $e) {
            report($e);

            return response()->json(['message' => $e->getMessage()], 502);
        }

        if (! $employee) {
            return response()->json(['message' => "ไม่พบพนักงานรหัส {$validated['employee_id']} ในระบบ HR"], 404);
        }

        // and them in Lark's directory (the second app, LARK_APP_ID_EMP), by the HR email or name —
        // never stops the form filling: found / not_found (none, or two of that name) / failed
        $employee['lark_employee_id'] = null;
        $employee['lark_enterprise_email'] = null;
        $employee['lark_lookup'] = 'not_configured';
        if ($directory->directoryConfigured()) {
            try {
                $lark = $directory->findLarkEmployee($employee['first_name'], $employee['last_name'], $employee['email']);
                $employee['lark_employee_id'] = $lark['employee_id'] ?? null;
                $employee['lark_enterprise_email'] = $lark['enterprise_email'] ?? null;
                $employee['lark_lookup'] = $lark ? 'found' : 'not_found';
            } catch (\RuntimeException|\Illuminate\Http\Client\ConnectionException $e) {
                report($e);
                $employee['lark_lookup'] = 'failed';
            }
        }

        return response()->json(['employee' => $employee]);
    }

    /**
     * @param  class-string<Department|JobPosition>  $model
     */
    private function resolveByName(string $model, ?string $name): ?int
    {
        $name = trim(preg_replace('/\s+/u', ' ', (string) $name));
        if ($name === '') {
            return null;
        }

        $existing = $model::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->first();

        return ($existing ?? $model::create(['name' => $name, 'enabled' => true]))->id;
    }

    public function edit(Request $request, User $user): Response
    {
        $this->authorizeUserAccess($request, $user);

        $user->load($this->summaryRelations());

        return Inertia::render('system/user/edit', [
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'name_prefix' => $user->name_prefix,
                'first_name' => $user->first_name,
                'last_name' => $user->last_name,
                'phone' => $user->phone,
                'email' => $user->email,
                'department_id' => $user->department_id,
                'job_position_id' => $user->job_position_id,
                'manager_id' => $user->manager_id,
                'enabled' => $user->enabled,
                'avatar_url' => $user->avatar_url,
                'ui_locale_id' => $user->ui_locale_id,
                'timezone' => $user->timezone,
                'created_at' => $user->created_at,
                'updated_at' => $user->updated_at,
                'last_login_at' => $user->last_login_at,
                'login_count' => $user->login_count,
                'group_ids' => $user->groups->pluck('id'),
                'role_ids' => $user->roles->pluck('id'),
                'work_grid_role_ids' => DB::table('work_grid_role_user')->where('user_id', $user->id)->pluck('work_grid_role_id'),
            ],
            'groups' => UserGroup::orderBy('name')->get(['id', 'name']),
            // the work grids' custom roles (Advanced permissions), and what the user gets in each grid
            'workGridRoles' => WorkGridRole::orderBy('position')->orderBy('id')->get(['id', 'name']),
            'workGrids' => fn () => app(WorkGridService::class)->summaryFor($user),
            'canManageWorkGrids' => $request->user()->hasPermission('work_grids', 'manage_work_grids'),
            'roles' => Role::orderBy('label')->get(['id', 'label']),
            // Named apart from the "locales" prop HandleInertiaRequests shares
            // globally (the active-only list the header's language switcher
            // reads) — page props with the same key would silently shadow
            // the shared one, and this picker intentionally lists every
            // locale (an admin may want to pre-assign one to a user before
            // it's switched on for everybody else).
            'localeOptions' => Locale::orderBy('code')->get(['id', 'code']),
            'timezones' => timezone_identifiers_list(),
            'departments' => Department::where('enabled', true)->orderBy('name')->get(['id', 'name']),
            'jobPositions' => JobPosition::where('enabled', true)->orderBy('name')->get(['id', 'name']),
            'canManageAccess' => $request->user()->hasPermission('users', 'edit_users'),
            'canEditPassword' => $request->user()->isAdministrator(),
            'permissions' => $this->permissionsPayload($user),
            ...$this->managerPickerProps($user),
        ]);
    }

    /**
     * Data for the "reports to" picker on the edit form: every user that
     * could be this one's manager (everyone except themselves and anyone
     * already below them — that would loop), each with the flattened list of
     * permissions they hold. The form uses the latter to warn when the user
     * being edited can do things their chosen manager can't.
     *
     * @return array{managerOptions: \Illuminate\Support\Collection, managerPermissionsById: array<int, array<int, string>>}
     */
    private function managerPickerProps(User $user): array
    {
        $excludedIds = array_merge([$user->id], $user->descendantIds());

        // `permissions_version` must be loaded: getAllPermissions() keys its
        // forever-cache by it, so selecting without it caches every
        // candidate's permissions under a versionless key that SessionInvalidator
        // never busts — the excess-permission warning would then stay frozen
        // even after the manager's roles change.
        $candidates = User::whereNotIn('id', $excludedIds)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'username', 'permissions_version']);

        return [
            'managerOptions' => $candidates->map(fn (User $u) => [
                'id' => $u->id,
                'name' => trim("{$u->first_name} {$u->last_name}") ?: $u->username,
            ])->values(),
            'managerPermissionsById' => $candidates->mapWithKeys(
                fn (User $u) => [$u->id => $u->getAllPermissions()],
            )->all(),
        ];
    }

    /**
     * Events recorded straight against the user record (login/logout are
     * flagged separately from account changes downstream).
     */
    private const TIMELINE_SIGNIN_EVENTS = ['login', 'logout', 'login_failed'];

    /**
     * Full activity timeline for this user, newest first, split into three
     * streams the UI can filter by:
     *  - signin : login / logout / failed sign-in attempts
     *  - account: changes to this user's own record (profile, password,
     *             group & role assignments)
     *  - work   : things this user did as the actor elsewhere in the app
     *             (created/edited a product, a category, ...)
     */
    public function history(Request $request, User $user): JsonResponse
    {
        $this->authorizeUserAccess($request, $user);

        $logs = AuditLog::query()
            ->where(function ($q) use ($user) {
                // audited against this user's own record
                $q->where(fn ($sub) => $sub
                    ->where('auditable_type', $user->getMorphClass())
                    ->where('auditable_id', $user->getKey()))
                    // actions this user performed as the actor
                    ->orWhere('user_id', $user->getKey())
                    // failed sign-ins carry no actor/auditable, only the
                    // attempted email (see AuditAuthEventSubscriber)
                    ->orWhere(fn ($sub) => $sub
                        ->where('event', 'login_failed')
                        ->where('new_values->email', $user->email));
            })
            ->orderByDesc('created_at')
            ->with('user:id,first_name,last_name,email')
            ->limit(400)
            ->get();

        return response()->json([
            'timeline' => $logs->map(function (AuditLog $log) use ($user) {
                $category = $this->timelineCategory($log, $user);

                return [
                    'event' => $log->event,
                    'category' => $category,
                    // for 'work' rows: what was acted on, e.g. Product #123
                    'subject_type' => $category === 'work' && $log->auditable_type
                        ? class_basename($log->auditable_type)
                        : null,
                    'subject_id' => $category === 'work' ? $log->auditable_id : null,
                    // ISO 8601 with an explicit UTC offset — see the same fix
                    // in HasVersionHistory::versionHistoryFor().
                    'created_at' => $log->created_at?->toIso8601String(),
                    'actor' => $log->user ? ($log->user->name ?: $log->user->email) : 'System',
                    'diff' => $this->diffFor($log),
                ];
            })->values(),
        ]);
    }

    private function timelineCategory(AuditLog $log, User $user): string
    {
        if (in_array($log->event, self::TIMELINE_SIGNIN_EVENTS, true)) {
            return 'signin';
        }

        if ($log->auditable_type === $user->getMorphClass() && (int) $log->auditable_id === $user->getKey()) {
            return 'account';
        }

        return 'work';
    }

    private function diffFor(AuditLog $log): array
    {
        $old = $log->old_values ?? [];
        $new = $log->new_values ?? [];

        // Some events store a bare list rather than a field => value map
        // (e.g. permissions_granted → [{resource, action}, ...]). A per-key
        // table over 0, 1, 2, ... is meaningless there — and would blow up
        // the frontend's humanize() — so collapse it to a single row.
        $oldIsList = ! empty($old) && array_is_list($old);
        $newIsList = ! empty($new) && array_is_list($new);
        if ($oldIsList || $newIsList) {
            return [[
                'key' => 'items',
                'old' => $old ?: null,
                'new' => $new ?: null,
            ]];
        }

        $keys = array_unique(array_merge(array_keys($old), array_keys($new)));

        return collect($keys)->map(fn ($key) => [
            'key' => (string) $key,
            'old' => $old[$key] ?? null,
            'new' => $new[$key] ?? null,
        ])->values()->all();
    }

    public function update(UpdateUserRequest $request, User $user): RedirectResponse
    {
        $this->authorizeUserAccess($request, $user);

        // Only holders of `users.edit_users` may change account access (status, groups,
        // roles). Anyone editing their own profile without that permission may only
        // change their own personal details, never their own privileges.
        $canManageAccess = $request->user()->hasPermission('users', 'edit_users');

        $fields = ['name_prefix', 'first_name', 'last_name', 'phone', 'email', 'department_id', 'job_position_id', 'ui_locale_id', 'timezone'];
        if ($canManageAccess) {
            // The reporting line is org structure, not a personal detail —
            // same gate as enabled/groups/roles.
            $fields[] = 'enabled';
            $fields[] = 'manager_id';
        }
        $data = $request->safe()->only($fields);

        if ($request->hasFile('avatar')) {
            if ($user->avatar_path) {
                Storage::disk('public')->delete($user->avatar_path);
            }

            $data['avatar_path'] = $request->file('avatar')->store('avatars', 'public');
        }

        // Only Administrators may set/change a password from this form — a
        // regular user can't edit their own or anyone else's here, admin or
        // not the account being edited (see User::isAdministrator()).
        $passwordChanged = $request->user()->isAdministrator() && $request->filled('password');
        if ($passwordChanged) {
            $data['password_hash'] = $request->password;
        }

        $wasEnabled = $user->enabled;

        $user->update($data);

        if ($passwordChanged) {
            AuditLog::record('password_reset', $user);
        }

        // A disabled account must be logged out immediately, not just
        // blocked from logging in again — an already-open session shouldn't
        // keep working. Group/role changes trigger the same invalidation, but
        // those are saved through updateAccess() now, not here.
        $justDisabled = $canManageAccess && $wasEnabled && ! $user->enabled;

        if ($justDisabled) {
            SessionInvalidator::usersExceptCurrentActor([$user->id]);
        }

        if ($request->user()->hasPermission('users', 'list_users')) {
            return to_route('system.user.index')->with('success', 'User updated successfully.');
        }

        return to_route('system.user.edit', $user)->with('success', 'User updated successfully.');
    }

    /**
     * Saves just the user's group and role assignments — the "Groups and Roles"
     * tab on the edit screen has its own Save, independent of the main profile
     * form. Route-gated by `users.edit_users`; the check is repeated here so the
     * guarantee lives with the action too.
     */
    public function updateAccess(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('users', 'edit_users'), 403);

        // Groups and roles are both optional — an account may be saved with
        // neither (it just can't do anything until one is assigned; the
        // dashboard is the only page such a user can reach).
        $validated = $request->validate([
            'groups' => ['array'],
            'groups.*' => ['integer', 'exists:user_groups,id'],
            'roles' => ['array'],
            'roles.*' => ['integer', 'exists:roles,id'],
            'work_grid_roles' => ['sometimes', 'array'],
            'work_grid_roles.*' => ['integer', 'exists:work_grid_roles,id'],
        ]);

        // the work grids' custom roles (Advanced permissions) — only Manage Work Grids changes them,
        // checked before anything is written
        $workGridRolesChanged = false;
        $oldWorkGridRoleIds = $newWorkGridRoleIds = [];
        if (array_key_exists('work_grid_roles', $validated)) {
            $oldWorkGridRoleIds = DB::table('work_grid_role_user')->where('user_id', $user->id)->pluck('work_grid_role_id')->map(fn ($id) => (int) $id)->all();
            $newWorkGridRoleIds = array_values(array_unique(array_map('intval', $validated['work_grid_roles'])));
            $workGridRolesChanged = $this->idsChanged($oldWorkGridRoleIds, $newWorkGridRoleIds);
            abort_if($workGridRolesChanged && ! $request->user()->hasPermission('work_grids', 'manage_work_grids'), 403);
        }

        $oldGroupIds = $user->groups->pluck('id')->all();
        $newGroupIds = array_map('intval', $validated['groups'] ?? []);
        $user->groups()->sync($newGroupIds);
        $groupsChanged = $this->idsChanged($oldGroupIds, $newGroupIds);
        if ($groupsChanged) {
            AuditLog::record('groups_updated', $user, ['group_ids' => $oldGroupIds], ['group_ids' => $newGroupIds]);
        }

        $oldRoleIds = $user->roles->pluck('id')->all();
        $newRoleIds = array_map('intval', $validated['roles']);
        $user->roles()->sync($newRoleIds);
        $rolesChanged = $this->idsChanged($oldRoleIds, $newRoleIds);
        if ($rolesChanged) {
            AuditLog::record('roles_updated', $user, ['role_ids' => $oldRoleIds], ['role_ids' => $newRoleIds]);
        }

        if ($workGridRolesChanged) {
            DB::transaction(function () use ($user, $newWorkGridRoleIds) {
                DB::table('work_grid_role_user')->where('user_id', $user->id)->delete();
                DB::table('work_grid_role_user')->insert(array_map(fn ($id) => ['work_grid_role_id' => $id, 'user_id' => $user->id], $newWorkGridRoleIds));
            });
            AuditLog::record('work_grid_roles_updated', $user, ['work_grid_role_ids' => $oldWorkGridRoleIds], ['work_grid_role_ids' => $newWorkGridRoleIds]);
        }

        // Same reasoning as update()'s $justDisabled path: a change to what an
        // account can do must not keep applying to sessions already open.
        if ($groupsChanged || $rolesChanged || $workGridRolesChanged) {
            SessionInvalidator::usersExceptCurrentActor([$user->id]);
        }

        return back()->with('success', 'Groups and roles updated successfully.');
    }

    /**
     * "Give the manager these too" from the edit form's reporting-line
     * warning: mirrors this user's access onto their chosen manager (on top
     * of whatever the manager already has) so the manager can do at least as
     * much as the person reporting to them — same group memberships, plus the
     * user's directly-assigned roles. Roles the user only holds through a
     * group come along via the shared group membership, so they aren't also
     * pinned directly.
     */
    public function copyAccessToManager(Request $request, User $user): RedirectResponse
    {
        abort_unless($request->user()->hasPermission('users', 'edit_users'), 403);

        $validated = $request->validate([
            'manager_id' => ['required', 'integer', 'exists:users,id', 'different:'.$user->id],
        ]);

        $manager = User::findOrFail($validated['manager_id']);

        $subGroupIds = $user->groups()->pluck('user_groups.id')->all();
        $subRoleIds = $user->roles()->pluck('roles.id')->all();

        $oldGroupIds = $manager->groups()->pluck('user_groups.id')->all();
        $manager->groups()->syncWithoutDetaching($subGroupIds);
        $newGroupIds = $manager->groups()->pluck('user_groups.id')->all();
        $groupsChanged = $this->idsChanged($oldGroupIds, $newGroupIds);

        $oldRoleIds = $manager->roles()->pluck('roles.id')->all();
        $manager->roles()->syncWithoutDetaching($subRoleIds);
        $newRoleIds = $manager->roles()->pluck('roles.id')->all();
        $rolesChanged = $this->idsChanged($oldRoleIds, $newRoleIds);

        if (! $groupsChanged && ! $rolesChanged) {
            return back()->with('success', 'The manager already had all of that access.');
        }

        if ($groupsChanged) {
            AuditLog::record('groups_updated', $manager, ['group_ids' => $oldGroupIds], ['group_ids' => $newGroupIds]);
        }
        if ($rolesChanged) {
            AuditLog::record('roles_updated', $manager, ['role_ids' => $oldRoleIds], ['role_ids' => $newRoleIds]);
        }
        SessionInvalidator::usersExceptCurrentActor([$manager->id]);

        return back()->with('success', "Copied {$user->name}'s groups and roles to {$manager->name}.");
    }

    /**
     * A user may always view/edit their own account. Viewing or editing anyone
     * else's account requires the `users.edit_users` permission.
     */
    private function authorizeUserAccess(Request $request, User $user): void
    {
        $currentUser = $request->user();

        abort_unless(
            $currentUser->id === $user->id || $currentUser->hasPermission('users', 'edit_users'),
            403,
            'You do not have permission to perform this action.'
        );
    }

    private function idsChanged(array $old, array $new): bool
    {
        sort($old);
        sort($new);

        return $old !== $new;
    }

    public function destroy(User $user): RedirectResponse
    {
        abort_if(
            $user->roles()->where('label', 'Administrator')->exists(),
            403,
            'Users with the Administrator role cannot be deleted.'
        );

        if ($user->avatar_path) {
            Storage::disk('public')->delete($user->avatar_path);
        }

        $user->delete();

        return to_route('system.user.index');
    }
}
