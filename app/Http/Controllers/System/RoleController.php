<?php

namespace App\Http\Controllers\System;

use App\Http\Controllers\Controller;
use App\Http\Requests\System\StoreRoleRequest;
use App\Http\Requests\System\UpdateRoleRequest;
use App\Models\Attribute;
use App\Models\AttributeGroup;
use App\Models\AuditLog;
use App\Models\FamilyAttribute;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\GridManager;
use App\Services\PermissionCatalog;
use App\Services\SessionInvalidator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class RoleController extends Controller
{
    public function index(Request $request)
    {
        $grid = new GridManager('role_grid');

        $gridData = $grid->getData($request, fn ($query) => $query->with([
            'creator:id,employee_id,username,first_name,last_name',
            'updater:id,employee_id,username,first_name,last_name',
        ]));
        $gridData->getCollection()->transform(fn (Role $role) => [
            'id' => $role->id,
            'code' => $role->code,
            'label' => $role->label,
            'is_active' => $role->is_active,
            'is_guest' => $role->is_guest,
            'created_at' => $role->created_at?->toIso8601String(),
            'created_by_code' => $role->creator?->employee_id,
            'created_by_name' => $role->creator ? ($role->creator->name ?: $role->creator->username) : null,
            'updated_at' => $role->updated_at?->toIso8601String(),
            'updated_by_code' => $role->updater?->employee_id,
            'updated_by_name' => $role->updater ? ($role->updater->name ?: $role->updater->username) : null,
        ]);

        return Inertia::render('system/role/index', [
            'gridConfig' => $grid->getConfig(),
            'gridData' => $gridData,
            'filters' => [...$request->only(['search', 'sort', 'dir']), 'f' => $grid->headerFilters($request)],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('system/role/create', [
            // Prefills the Code field; the admin may replace it.
            'suggestedCode' => CodeGenerator::sequential('roles', 'role'),
            'catalog' => (new PermissionCatalog)->getCatalog(),
            'users' => $this->userOptions(),
            'shops' => $this->shopOptions(),
            ...$this->attributeAccessProps(),
        ]);
    }

    /**
     * Every shop across every marketplace platform, for the role form's
     * "Shops" tab (see role-form.tsx) — grouped client-side by
     * sales_platform_id, so the response just needs the platform's name
     * alongside each shop.
     */
    private function shopOptions()
    {
        return SalesPlatformShop::with('platform:id,name')
            ->orderBy('name')
            ->get(['id', 'name', 'sales_platform_id'])
            ->map(fn ($shop) => [
                'id' => $shop->id,
                'name' => $shop->name,
                'sales_platform_id' => $shop->sales_platform_id,
                'platform_name' => $shop->platform->name ?? 'Other',
            ]);
    }

    /**
     * ข้อมูลป้อนให้ 2 ส่วนของ "Attribute Access" section บนหน้า role form
     * (role-form.tsx) — resource/action ("view_attribute_groups"/
     * "edit_attribute_groups"/"view_attributes"/"edit_attributes") เหมือนเดิม
     * ทุกประการ (AttributeAccessPolicy ไม่ถูกกระทบเลย) แค่แยกว่า group/attribute
     * ไหนควรไปโชว์ในตารางไหน (ทั่วไป vs platform) — ดูคอมเมนต์ของคอลัมน์
     * attribute_groups.platform (migration
     * 2026_09_08_000006_add_platform_to_attribute_groups_table) ว่าทำไมถึงเป็น
     * แค่ marker จัดหน้าจอ ไม่ใช่ permission resource ใหม่
     *
     * "platform attribute" นับจาก family_attributes — attribute ตัวไหนเคยถูก
     * ผูกกับ group ที่มี platform ไว้ (ผ่าน family ไหนก็ได้) ถือว่าเป็น platform
     * attribute ทั้งหมด ไม่ต้องมี column แยกบน attributes เอง
     */
    private function attributeAccessProps(): array
    {
        $platformAttributeIds = FamilyAttribute::whereHas('attributeGroup', fn ($q) => $q->whereNotNull('platform'))
            ->pluck('attribute_id')
            ->unique();

        // plain id/code/name(/platform) rows — the models would also carry every locale's
        // translations, which made the role pages ~750 KB heavier
        $named = fn ($m) => ['id' => $m->id, 'code' => $m->code, 'name' => $m->name];

        return [
            'attributeGroups' => AttributeGroup::whereNull('platform')->orderBy('name')->get(['id', 'code', 'name'])->map($named),
            'platformAttributeGroups' => AttributeGroup::whereNotNull('platform')->orderBy('name')->get(['id', 'code', 'name', 'platform'])
                ->map(fn (AttributeGroup $g) => $named($g) + ['platform' => $g->platform]),
            'attributes' => Attribute::whereNotIn('id', $platformAttributeIds)->orderBy('name')->get(['id', 'code', 'name'])->map($named),
            'platformAttributes' => Attribute::whereIn('id', $platformAttributeIds)->orderBy('name')->get(['id', 'code', 'name'])->map($named),
        ];
    }

    public function store(StoreRoleRequest $request): RedirectResponse
    {
        if ($request->boolean('is_guest')) {
            $this->clearOtherGuestRoles();
        }

        $role = Role::create([
            'code' => $request->code,
            'label' => $request->label,
            'is_active' => $request->boolean('is_active'),
            'is_guest' => $request->boolean('is_guest'),
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]);

        $permissions = $request->input('permissions', []);
        $this->savePermissions($role, $permissions);
        if (! empty($permissions)) {
            AuditLog::record('permissions_granted', $role, null, $permissions);
        }

        $userIds = $request->input('users', []);
        $role->users()->sync($userIds);
        if (! empty($userIds)) {
            AuditLog::record('users_assigned', $role, null, ['user_ids' => $userIds]);
            SessionInvalidator::usersExceptCurrentActor($userIds);
        }

        $role->restrictedPlatforms()->sync($request->input('restricted_platforms', []));
        $role->salesPlatformShops()->sync($request->input('shop_ids', []));

        return to_route('system.roles.index')->with('success', 'Role created successfully.');
    }

    public function edit(Role $role): Response
    {
        $role->load(['users:id']);

        return Inertia::render('system/role/edit', [
            'canEditCode' => CodeRenameGuard::canEdit('roles'),
            'catalog' => (new PermissionCatalog)->getCatalog(),
            'users' => $this->userOptions(),
            'shops' => $this->shopOptions(),
            'role' => [
                'id' => $role->id,
                'code' => $role->code,
                'label' => $role->label,
                'is_active' => $role->is_active,
                'is_guest' => $role->is_guest,
                'permissions' => $this->groupedPermissions($role),
                'user_ids' => $role->users->pluck('id'),
                'shop_ids' => $role->salesPlatformShops()->pluck('sales_platform_shops.id'),
                'restricted_platform_ids' => $role->restrictedPlatforms()->pluck('sales_platforms.id'),
            ],
            ...$this->attributeAccessProps(),
        ]);
    }

    public function destroy(Role $role): RedirectResponse
    {
        $affectedUserIds = SessionInvalidator::roleUserIds($role);

        $role->delete();

        SessionInvalidator::usersExceptCurrentActor($affectedUserIds);

        return to_route('system.roles.index');
    }

    public function update(UpdateRoleRequest $request, Role $role): RedirectResponse
    {
        // Users who currently hold this role, directly or via a group, before
        // any of the changes below are applied.
        $previouslyAffectedUserIds = SessionInvalidator::roleUserIds($role);

        if ($request->boolean('is_guest') && ! $role->is_guest) {
            $this->clearOtherGuestRoles($role->id);
        }

        // Nothing looks a role up by its code (the Administrator role is found
        // by label), so a rename needs no cascade — just roles.edit_code.
        if ($newCode = CodeRenameGuard::resolve($request, $role, 'roles')) {
            $role->code = $newCode;
        }

        $role->fill([
            'label' => $request->label,
            'is_active' => $request->boolean('is_active'),
            'is_guest' => $request->boolean('is_guest'),
        ]);
        $statusChanged = $role->isDirty('is_active');
        $roleChanged = $role->isDirty();
        // Pivot/permission edits below don't dirty the row, so the
        // updated_at/updated_by stamp is applied at the end, once we know
        // whether anything changed at all.
        $role->save();

        $oldPermissions = $this->groupedPermissions($role);
        $newPermissions = $request->input('permissions', []);

        $role->permissions()->delete();
        $this->savePermissions($role, $newPermissions);

        $permissionsChanged = $this->permissionsChanged($oldPermissions, $newPermissions);
        if ($permissionsChanged) {
            AuditLog::record('permissions_updated', $role, $oldPermissions, $newPermissions);
        }

        $oldUserIds = $role->users->pluck('id')->all();
        $newUserIds = array_map('intval', $request->input('users', []));
        $role->users()->sync($newUserIds);

        $usersChanged = $this->idsChanged($oldUserIds, $newUserIds);
        if ($usersChanged) {
            AuditLog::record('users_updated', $role, ['user_ids' => $oldUserIds], ['user_ids' => $newUserIds]);
        }

        // Not part of the re-auth trigger below — unlike permissions/users,
        // shop access (User::allowedShopIds()) is only ever memoized for the
        // lifetime of a single request, never cached across requests, so
        // there's no stale value a logged-in session could keep reading.
        $oldRestrictedPlatformIds = $role->restrictedPlatforms()->pluck('sales_platforms.id')->all();
        $newRestrictedPlatformIds = array_map('intval', $request->input('restricted_platforms', []));
        $role->restrictedPlatforms()->sync($newRestrictedPlatformIds);

        $oldShopIds = $role->salesPlatformShops()->pluck('sales_platform_shops.id')->all();
        $newShopIds = array_map('intval', $request->input('shop_ids', []));
        $role->salesPlatformShops()->sync($newShopIds);

        $shopsChanged = $this->idsChanged($oldShopIds, $newShopIds) || $this->idsChanged($oldRestrictedPlatformIds, $newRestrictedPlatformIds);
        if ($shopsChanged) {
            AuditLog::record('shops_updated', $role, [
                'shop_ids' => $oldShopIds,
                'restricted_platform_ids' => $oldRestrictedPlatformIds,
            ], [
                'shop_ids' => $newShopIds,
                'restricted_platform_ids' => $newRestrictedPlatformIds,
            ]);
        }

        if ($roleChanged || $permissionsChanged || $usersChanged || $shopsChanged) {
            $role->forceFill([
                'updated_by' => $request->user()?->id,
                'updated_at' => $role->freshTimestamp(),
            ])->saveQuietly();
        }

        if ($permissionsChanged || $usersChanged || $statusChanged) {
            // Union of who was affected before the change and who is affected
            // now, so both users who lost the role and users who gained it
            // are forced to re-authenticate. A status flip turns every
            // permission of the role on/off for all its holders.
            $nowAffectedUserIds = SessionInvalidator::roleUserIds($role);
            SessionInvalidator::usersExceptCurrentActor(array_merge($previouslyAffectedUserIds, $nowAffectedUserIds));
        }

        return to_route('system.roles.index')->with('success', 'Role updated successfully.');
    }

    /**
     * At most one role can be the guest role (see the `is_guest` migration's
     * partial unique index) — clear it off every other role first so
     * assigning it to this one doesn't trip that constraint.
     */
    private function clearOtherGuestRoles(?int $exceptRoleId = null): void
    {
        Role::where('is_guest', true)
            ->when($exceptRoleId, fn ($q) => $q->where('id', '!=', $exceptRoleId))
            ->update(['is_guest' => false]);
    }

    private function userOptions()
    {
        return User::orderBy('username')->get(['id', 'employee_id', 'username', 'email', 'first_name', 'last_name']);
    }

    private function savePermissions(Role $role, array $permissions): void
    {
        $rows = [];
        foreach ($permissions as $resource => $actions) {
            foreach ($actions as $action) {
                $rows[] = [
                    'role_id' => $role->id,
                    'resource' => $resource,
                    'action' => $action,
                    'granted' => true,
                ];
            }
        }

        if ($rows) {
            RolePermission::insert($rows);
        }
    }

    private function groupedPermissions(Role $role): array
    {
        $permissions = [];
        foreach ($role->permissions()->where('granted', true)->get() as $permission) {
            $permissions[$permission->resource][] = $permission->action;
        }

        return $permissions;
    }

    private function permissionsChanged(array $old, array $new): bool
    {
        $normalize = function (array $permissions) {
            foreach ($permissions as &$actions) {
                sort($actions);
            }
            ksort($permissions);

            return $permissions;
        };

        return $normalize($old) !== $normalize($new);
    }

    private function idsChanged(array $old, array $new): bool
    {
        sort($old);
        sort($new);

        return $old !== $new;
    }
}
