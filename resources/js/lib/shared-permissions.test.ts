import { describe, expect, it } from 'vitest';
import { forgetPermissionsWhenSignedOut, liftPermissions } from './shared-permissions';

describe('liftPermissions', () => {
    it('copies the top-level permissions into auth.permissions', () => {
        const props: Record<string, unknown> = { auth: { user: { id: 1 } }, auth_permissions: ['products.list_products'] };
        liftPermissions(props);
        expect(props.auth).toEqual({ user: { id: 1 }, permissions: ['products.list_products'] });
    });

    it('gives a guest an empty list', () => {
        const props: Record<string, unknown> = { auth: { user: null }, auth_permissions: [] };
        liftPermissions(props);
        expect(props.auth).toEqual({ user: null, permissions: [] });
    });

    it("ignores a page's own `permissions` prop", () => {
        const own = { roles: [], groups: [], effective_permissions: [] };
        const props: Record<string, unknown> = { auth: { user: { id: 1 } }, auth_permissions: ['users.edit_users'], permissions: own };
        liftPermissions(props);
        expect(props.auth).toEqual({ user: { id: 1 }, permissions: ['users.edit_users'] });
        expect(props.permissions).toBe(own);
    });

    it('leaves pages without the props alone', () => {
        const props: Record<string, unknown> = { auth: { user: null } };
        liftPermissions(props);
        expect(props.auth).toEqual({ user: null });
        expect(() => liftPermissions(undefined)).not.toThrow();
    });
});

describe('forgetPermissionsWhenSignedOut', () => {
    it('drops the remembered permissions key on a signed-out page', () => {
        const page = { props: { auth: { user: null } }, onceProps: { 'auth_permissions:1:v70': { prop: 'auth_permissions' }, other: { prop: 'x' } } };
        forgetPermissionsWhenSignedOut(page);
        expect(Object.keys(page.onceProps)).toEqual(['other']);
    });

    it('keeps it while signed in', () => {
        const page = { props: { auth: { user: { id: 1 } } }, onceProps: { 'auth_permissions:1:v70': { prop: 'auth_permissions' } } };
        forgetPermissionsWhenSignedOut(page);
        expect(Object.keys(page.onceProps)).toEqual(['auth_permissions:1:v70']);
    });
});
