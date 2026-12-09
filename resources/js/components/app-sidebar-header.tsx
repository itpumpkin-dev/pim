import { AppearanceMenu, appearanceIcon } from '@/components/appearance-dropdown';
import { LocaleMenu } from '@/components/locale-dropdown';
import { NavUserMenu, UserAvatar } from '@/components/nav-user';
import { NotificationPopover, useNotifications } from '@/components/notification-bell';
import { ShellSearch } from '@/components/shell-search';
import { ToolHeader, toolHeaderOpener } from '@/components/tool-header';
import { useAppearance } from '@/hooks/use-appearance';
import { useLocale } from '@/hooks/use-locale';
import { useSidebar } from '@/hooks/use-sidebar';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/business-objects-experience.js';
import '@ui5/webcomponents-icons/dist/globe.js';
import '@ui5/webcomponents-icons/dist/home.js';
import '@ui5/webcomponents-icons/dist/menu2.js';
import { ToolbarButton } from '@ui5/webcomponents-react';
import { useCallback, useState } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';

type OpenPopup = { kind: 'notifications' | 'locale' | 'appearance' | 'user'; opener: HTMLElement } | null;

/**
 * The system's top bar — a Tool Header (sap.tnt.sample.ToolHeader, see
 * tool-header.tsx) placed in NavigationLayout's `header` slot by AppShell:
 * menu button (toggles the side navigation), logo (→ dashboard), "PIM Pumpkin"
 * with the Home / PIM Pumpkin dropdown, Shell Search, language and theme
 * switches, the notifications bell (realtime count) and the profile avatar
 * opening the User Menu.
 *
 * Every popover hangs off the item that opened it (or the bar, when the item
 * sits in the overflow menu); they're portalled to <body>.
 */
export function AppSidebarHeader({ slot }: { slot?: string }) {
    const { t } = useTranslation('common');
    const { auth } = usePage<SharedData>().props;
    const { toggleSidebar } = useSidebar();
    const { appearance } = useAppearance();
    const { locale, locales } = useLocale();
    const feed = useNotifications();

    const [popup, setPopup] = useState<OpenPopup>(null);
    const close = useCallback(() => setPopup(null), []);
    const toggle = (kind: NonNullable<OpenPopup>['kind'], opener: HTMLElement | null) => {
        if (!opener) return;
        setPopup((prev) => (prev?.kind === kind && prev.opener === opener ? null : { kind, opener }));
    };

    const currentLocale = locales.find((l) => l.code === locale);
    const unread = feed.unreadCount;

    return (
        <>
            <ToolHeader
                slot={slot}
                flat
                startButton={{ icon: 'menu2', tooltip: t('toggleSidebar'), onClick: toggleSidebar }}
                onLogoClick={() => router.visit('/dashboard')}
                logoTooltip="PIM Pumpkin"
                title="PIM Pumpkin"
                secondTitle={t('shellSecondTitle')}
                titleMenu={[
                    { text: 'Home', icon: 'home', description: t('shellMenuHomeDescription'), onSelect: () => router.visit('/') },
                    {
                        text: 'PIM Pumpkin',
                        icon: 'business-objects-experience',
                        description: t('shellMenuDashboardDescription'),
                        onSelect: () => router.visit('/dashboard'),
                    },
                ]}
                search={<ShellSearch />}
                actions={
                    <>
                        <ToolbarButton
                            icon="globe"
                            design="Transparent"
                            text={currentLocale?.display_name ?? t('language')}
                            tooltip={t('language')}
                            showOverflowText
                            onClick={(e) => toggle('locale', toolHeaderOpener(e.target))}
                        />
                        <ToolbarButton
                            icon={appearanceIcon(appearance)}
                            design="Transparent"
                            text="Theme"
                            tooltip="Theme"
                            showOverflowText
                            onClick={(e) => toggle('appearance', toolHeaderOpener(e.target))}
                        />
                    </>
                }
                notifications={{
                    count: unread > 0 ? (unread > 99 ? '99+' : String(unread)) : undefined,
                    tooltip: t('notifications'),
                    onClick: (opener) => toggle('notifications', opener),
                }}
                profile={
                    auth.user ? (
                        <UserAvatar user={auth.user} active={popup?.kind === 'user'} onClick={(opener) => toggle('user', opener)} />
                    ) : undefined
                }
            />

            {createPortal(
                <>
                    <NotificationPopover feed={feed} open={popup?.kind === 'notifications'} opener={popup?.opener ?? null} onClose={close} />
                    <LocaleMenu open={popup?.kind === 'locale'} opener={popup?.opener ?? null} onClose={close} />
                    <AppearanceMenu open={popup?.kind === 'appearance'} opener={popup?.opener ?? null} onClose={close} />
                    <NavUserMenu open={popup?.kind === 'user'} opener={popup?.opener ?? null} onClose={close} />
                </>,
                document.body,
            )}
        </>
    );
}
