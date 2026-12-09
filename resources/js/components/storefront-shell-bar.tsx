import { AppearanceMenu, appearanceIcon } from '@/components/appearance-dropdown';
import { LocaleMenu } from '@/components/locale-dropdown';
import { NavUserMenu, UserAvatar } from '@/components/nav-user';
import { ToolHeader, toolHeaderOpener } from '@/components/tool-header';
import { useAppearance } from '@/hooks/use-appearance';
import { useLocale } from '@/hooks/use-locale';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/business-objects-experience.js';
import '@ui5/webcomponents-icons/dist/globe.js';
import '@ui5/webcomponents-icons/dist/home.js';
import '@ui5/webcomponents-icons/dist/log.js';
import { ToolbarButton } from '@ui5/webcomponents-react';
import { useCallback, useState, type ReactElement } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';

type OpenPopup = { kind: 'locale' | 'appearance' | 'user'; opener: HTMLElement } | null;

interface StorefrontShellBarProps {
    /** the search field (e.g. <StorefrontSearch />) */
    searchField?: ReactElement;
}

/**
 * Storefront top bar (Home, product page) — the same Tool Header as the
 * system's own (app-sidebar-header.tsx, sap.tnt.sample.ToolHeader): logo +
 * "PIM Pumpkin" (→ Home) with the Home / PIM Pumpkin dropdown, the search
 * field, Dashboard or Sign in, language and theme, then the profile avatar +
 * User Menu for a signed-in user.
 */
export function StorefrontShellBar({ searchField }: StorefrontShellBarProps) {
    const { t } = useTranslation('common');
    const { t: tHome } = useTranslation('home');
    const { auth } = usePage<SharedData>().props;
    const { appearance } = useAppearance();
    const { locale, locales } = useLocale();

    const [popup, setPopup] = useState<OpenPopup>(null);
    const close = useCallback(() => setPopup(null), []);
    const toggle = (kind: NonNullable<OpenPopup>['kind'], opener: HTMLElement | null) => {
        if (!opener) return;
        setPopup((prev) => (prev?.kind === kind && prev.opener === opener ? null : { kind, opener }));
    };

    const currentLocale = locales.find((l) => l.code === locale);

    return (
        <>
            <ToolHeader
                onLogoClick={() => router.visit('/')}
                logoTooltip="Home"
                title="PIM Pumpkin"
                secondTitle={t('shellStorefrontTitle')}
                titleMenu={[
                    { text: 'Home', icon: 'home', description: t('shellMenuHomeDescription'), onSelect: () => router.visit('/') },
                    {
                        text: 'PIM Pumpkin',
                        icon: 'business-objects-experience',
                        description: t('shellMenuDashboardDescription'),
                        onSelect: () => router.visit('/dashboard'),
                    },
                ]}
                search={searchField}
                actions={
                    <>
                        {auth.user ? (
                            <ToolbarButton
                                icon="business-objects-experience"
                                design="Transparent"
                                text={tHome('goToDashboard')}
                                tooltip={tHome('goToDashboard')}
                                showOverflowText
                                onClick={() => router.visit(route('dashboard'))}
                            />
                        ) : (
                            <ToolbarButton
                                icon="log"
                                design="Transparent"
                                text={tHome('signIn')}
                                tooltip={tHome('signIn')}
                                showOverflowText
                                onClick={() => router.visit(route('login'))}
                            />
                        )}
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
                profile={
                    auth.user ? (
                        <UserAvatar user={auth.user} active={popup?.kind === 'user'} onClick={(opener) => toggle('user', opener)} />
                    ) : undefined
                }
            />

            {createPortal(
                <>
                    <LocaleMenu open={popup?.kind === 'locale'} opener={popup?.opener ?? null} onClose={close} />
                    <AppearanceMenu open={popup?.kind === 'appearance'} opener={popup?.opener ?? null} onClose={close} />
                    {auth.user && <NavUserMenu open={popup?.kind === 'user'} opener={popup?.opener ?? null} onClose={close} />}
                </>,
                document.body,
            )}
        </>
    );
}
