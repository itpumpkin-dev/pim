import { describe, expect, it } from 'vitest';
import { forgetPermissionsWhenSignedOut, liftPermissions } from './shared-permissions';

describe('liftPermissions', () => {
    it('copies the top-level permissions into auth.permissions', () => {
        const props: Record<string, unknown> = { auth: { user: { id: 1 } }, permissions: ['products.list_products'] };
        liftPermissions(props);
        expect(props.auth).toEqual({ user: { id: 1 }, permissions: ['products.list_products'] });
    });

    it('gives a guest an empty list', () => {
        const props: Record<string, unknown> = { auth: { user: null }, permissions: [] };
        liftPermissions(props);
        expect(props.auth).toEqual({ user: null, permissions: [] });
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
        const page = { props: { auth: { user: null } }, onceProps: { 'permissions:1:v70': { prop: 'permissions' }, other: { prop: 'x' } } };
        forgetPermissionsWhenSignedOut(page);
        expect(Object.keys(page.onceProps)).toEqual(['other']);
    });

    it('keeps it while signed in', () => {
        const page = { props: { auth: { user: { id: 1 } } }, onceProps: { 'permissions:1:v70': { prop: 'permissions' } } };
        forgetPermissionsWhenSignedOut(page);
        expect(Object.keys(page.onceProps)).toEqual(['permissions:1:v70']);
    });
});
