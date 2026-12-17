import { router } from '@inertiajs/react';

type Props = Record<string, unknown>;
type PageLike = { props: Props; onceProps?: Record<string, unknown> };

/**
 * The server sends the signed-in user's permission codes as the top-level `permissions` prop, once
 * (Inertia once prop — see HandleInertiaRequests), and the client carries the remembered copy into
 * every later page. Pages read them as `auth.permissions`, so they're copied in there.
 */
export function liftPermissions(props: Props | undefined): void {
    if (!props || !Array.isArray(props.permissions)) return;
    const auth = props.auth;
    if (auth && typeof auth === 'object') {
        props.auth = { ...(auth as Props), permissions: props.permissions };
    }
}

/**
 * On a signed-out page, drop the remembered permissions key. Otherwise signing back in as the same
 * user (same key) would make the client tell the server it already has them, and the server would
 * skip them — leaving the guest page's empty list in place.
 */
export function forgetPermissionsWhenSignedOut(page: PageLike): void {
    const user = (page.props.auth as { user?: unknown } | undefined)?.user;
    if (user || !page.onceProps) return;
    for (const key of Object.keys(page.onceProps)) {
        if (key.startsWith('permissions:')) delete page.onceProps[key];
    }
}

/** Keeps `auth.permissions` filled on every page: runs after the remembered once props are merged, before render. */
export function installPermissionsLift(initialProps: Props | undefined): void {
    liftPermissions(initialProps);
    router.on('beforeUpdate', (event) => {
        const page = event.detail.page as unknown as PageLike;
        forgetPermissionsWhenSignedOut(page);
        liftPermissions(page.props);
    });
}
