import { useInitials } from '@/hooks/use-initials';
import { useIsMobile } from '@/hooks/use-mobile';
import { useMobileNavigation } from '@/hooks/use-mobile-navigation';
import { type SharedData, type User } from '@/types';
import { router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/log.js';
import '@ui5/webcomponents-icons/dist/person-placeholder.js';
import { Avatar, BusyIndicator, Link, List, ListItemStandard, Popover, type ListPropTypes } from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';

import avatarStyles from './avatar.module.css';
import styles from './nav-user.module.css';

/**
 * Profile avatar for the ShellBar `profile` slot. Shows the user's photo
 * when they have one, otherwise their initials — with a border, and in the
 * active state while the User Menu is open (sap.m.sample.AvatarActiveState).
 */
export function UserAvatar({
    user,
    slot,
    active = false,
    onClick,
}: {
    user: User;
    slot?: string;
    active?: boolean;
    /** makes the avatar pressable (Tool Header profile); gets the avatar element as the menu opener */
    onClick?: (opener: HTMLElement) => void;
}) {
    const getInitials = useInitials();

    return (
        <Avatar
            slot={slot}
            size="XS"
            initials={user.avatar_url ? undefined : getInitials(user.name)}
            accessibleName={user.name}
            className={`${avatarStyles.bordered}${active ? ` ${avatarStyles.active}` : ''}`}
            accessibilityAttributes={{ hasPopup: 'menu' }}
            interactive={Boolean(onClick)}
            onClick={onClick ? (e) => onClick(e.currentTarget as HTMLElement) : undefined}
        >
            {user.avatar_url ? <img src={user.avatar_url} alt={user.name} /> : null}
        </Avatar>
    );
}

interface NavUserMenuProps {
    open: boolean;
    opener: HTMLElement | null;
    onClose: () => void;
}

type MenuAction = 'profile' | 'settings' | 'logout';

/**
 * User menu opened from the ShellBar avatar.
 *  - Desktop: a Popover under the avatar like sap.m.sample.AvatarActiveState —
 *    arrow, centred name + email title, one list: View profile, Settings, Log out.
 *  - Mobile (< 768px): a bottom sheet sliding up from the screen edge with a
 *    drag handle, centred avatar/name and a "View profile" link.
 * Built from UI5 parts (Popover, Avatar, List) because UI5's UserMenu can't
 * do this layout. Navigation goes through Inertia so it stays client-side.
 */
export function NavUserMenu({ open, opener, onClose }: NavUserMenuProps) {
    const { t } = useTranslation('common');
    const { auth, auth_roles } = usePage<SharedData>().props;
    const cleanup = useMobileNavigation();
    const getInitials = useInitials();
    const isMobile = useIsMobile();
    const [loggingOut, setLoggingOut] = useState(false);

    const sheetOpen = open && isMobile;
    useEffect(() => {
        if (!sheetOpen) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key === 'Escape') onClose();
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [sheetOpen, onClose]);

    if (!auth.user) return null;
    const user = auth.user;

    const close = () => {
        cleanup();
        onClose();
    };

    const logout = () => {
        if (loggingOut) return;
        setLoggingOut(true);
        router.post(
            route('logout'),
            {},
            {
                // On success Inertia swaps to the post-logout page and this
                // component unmounts with the overlay; only a failed request
                // gets here with the shell still on screen.
                onFinish: () => setLoggingOut(false),
            },
        );
    };

    const run = (action: MenuAction) => {
        close();
        if (action === 'profile') router.visit(route('system.user.edit', user.id));
        else if (action === 'settings') router.visit(route('profile.edit'));
        else logout();
    };

    const onItemClick: ListPropTypes['onItemClick'] = (e) => {
        const action = (e.detail.item as HTMLElement).dataset.action as MenuAction | undefined;
        if (action) run(action);
    };

    const avatar = (size: 'L') => (
        <Avatar
            size={size}
            initials={user.avatar_url ? undefined : getInitials(user.name)}
            colorScheme="Accent6"
            accessibleName={user.name}
            className={avatarStyles.bordered}
        >
            {user.avatar_url ? <img src={user.avatar_url} alt={user.name} /> : null}
        </Avatar>
    );

    /** the user's roles: role-page roles, then work grid custom roles (outlined) */
    const roles = auth_roles ?? [];
    const roleChips =
        roles.length > 0 ? (
            <div className={styles.roles} aria-label={t('myRoles')}>
                {roles.map((r, i) => (
                    <span
                        key={`${r.kind}-${i}`}
                        className={`${styles.role}${r.kind === 'custom' ? ` ${styles.roleCustom}` : ''}`}
                        title={r.kind === 'custom' ? t('workGridRole') : t('systemRole')}
                    >
                        {r.name}
                    </span>
                ))}
            </div>
        ) : null;

    const settingsAndLogout = (
        <>
            <List separators="None" className={styles.list} onItemClick={onItemClick}>
                <ListItemStandard icon="action-settings" data-action="settings">
                    {t('settings')}
                </ListItemStandard>
            </List>
            <div className={styles.divider} role="separator" />
            <List separators="None" className={styles.list} onItemClick={onItemClick}>
                <ListItemStandard icon="log" data-action="logout">
                    {t('logout')}
                </ListItemStandard>
            </List>
        </>
    );

    return (
        <>
            {loggingOut &&
                createPortal(
                    <div
                        role="status"
                        aria-live="assertive"
                        style={{
                            position: 'fixed',
                            inset: 0,
                            zIndex: 10000,
                            display: 'flex',
                            flexDirection: 'column',
                            alignItems: 'center',
                            justifyContent: 'center',
                            gap: '1rem',
                            background: 'color-mix(in srgb, var(--sapBackgroundColor) 75%, transparent)',
                            color: 'var(--sapTextColor)',
                            fontFamily: 'var(--sapFontFamily)',
                            fontSize: 'var(--sapFontHeader5Size)',
                        }}
                    >
                        <BusyIndicator active size="L" />
                        <span>{t('loggingOut')}</span>
                    </div>,
                    document.body,
                )}

            {!isMobile && (
                // sap.m.sample.AvatarActiveState: a Popover under the (active) avatar, its arrow
                // pointing at it, a centred title and one list of menu items with separators
                <Popover
                    className={styles.popover}
                    open={open && !!opener}
                    opener={opener ?? undefined}
                    onClose={onClose}
                    placement="Bottom"
                    horizontalAlign="Center"
                    accessibleName={user.name}
                    header={
                        <div className={styles.popoverHeader}>
                            <span className={styles.name}>{user.name}</span>
                            <span className={styles.email}>{user.email}</span>
                            {roleChips}
                        </div>
                    }
                >
                    <List separators="All" onItemClick={onItemClick}>
                        <ListItemStandard icon="person-placeholder" data-action="profile">
                            {t('viewProfile')}
                        </ListItemStandard>
                        <ListItemStandard icon="action-settings" data-action="settings">
                            {t('settings')}
                        </ListItemStandard>
                        <ListItemStandard icon="log" data-action="logout">
                            {t('logout')}
                        </ListItemStandard>
                    </List>
                </Popover>
            )}

            {sheetOpen &&
                createPortal(
                    <>
                        <div className={styles.backdrop} onClick={onClose} />
                        <div className={styles.sheet} role="dialog" aria-modal="true" aria-label={user.name}>
                            <div className={styles.handle} />
                            <div className={styles.sheetHeader}>
                                {avatar('L')}
                                <span className={styles.name}>{user.name}</span>
                                {roleChips}
                                <Link onClick={() => run('profile')}>{t('viewProfile')}</Link>
                            </div>
                            {settingsAndLogout}
                        </div>
                    </>,
                    document.body,
                )}
        </>
    );
}
