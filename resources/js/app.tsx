import '../css/app.css';
import { changeAppLanguage } from './lib/i18n';

import { createInertiaApp } from '@inertiajs/react';
import { setDefaultFontLoading } from '@ui5/webcomponents-base/dist/config/Fonts.js';
import { setLanguage as setUi5Language } from '@ui5/webcomponents-base/dist/config/Language.js';
import { setTheme as setUi5Theme } from '@ui5/webcomponents-base/dist/config/Theme.js';
import { ThemeProvider as Ui5ThemeProvider } from '@ui5/webcomponents-react';
import '@ui5/webcomponents-react/dist/Assets.js';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createElement, useEffect, type ComponentType, type ReactNode } from 'react';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { MessageBoxHost } from './components/fiori-message-box';
import { PermissionsChangedToast } from './components/permissions-changed-toast';
import { RequestErrorDialog } from './components/request-error-dialog';
import { SessionTimeoutDialog } from './components/session-timeout-dialog';
import { AppearanceProvider, useResolvedAppearance } from './hooks/use-appearance';
import { useLocale, useSyncI18nLanguage } from './hooks/use-locale';
import { PersistentAppShell } from './layouts/app/persistent-shell';
import { initFocusModality } from './lib/focus-modality';
import './lib/illustrations';
import { installPermissionsLift } from './lib/shared-permissions';
import './lib/ui5-i18n-overrides';
// import { LocaleProvider } from './hooks/use-locale';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'Laravel';

initFocusModality();
// UI5's "72" font is self-hosted (resources/css/ui5-fonts.css) instead of UI5's default cdn.jsdelivr.net
setDefaultFontLoading(false);

interface PageLayout {
    layout?: (page: ReactNode) => ReactNode;
}

// Renders inside Inertia's <App>, so usePage() (needed by useSyncI18nLanguage) resolves correctly —
// unlike a wrapper rendered around <App>, which sits outside Inertia's page-context provider.
function ThemedPage({ children }: { children: ReactNode }) {
    const { resolved } = useResolvedAppearance();
    useSyncI18nLanguage();
    const { locale } = useLocale();

    // The app's light/dark appearance toggle drives the UI5 theme; the legacy
    // --fiori-* tokens in app.css are mapped onto the theme's --sap* variables.
    useEffect(() => {
        setUi5Theme(resolved === 'dark' ? 'sap_horizon_dark' : 'sap_horizon');
        // app chrome colours (--pim-* tokens in app.css) switch on this
        document.documentElement.dataset.appearance = resolved;
    }, [resolved]);

    // UI5's built-in texts (MessageBox buttons, "No data", date pickers) follow
    // their own language config, separate from i18next.
    useEffect(() => {
        if (typeof locale === 'string' && locale) {
            setUi5Language(locale);
        }
    }, [locale]);

    return (
        <Ui5ThemeProvider>
            <PermissionsChangedToast />
            <SessionTimeoutDialog />
            <RequestErrorDialog />
            {/* the app shell stays mounted across pages; each page's <AppLayout> portals into it */}
            <PersistentAppShell>{children}</PersistentAppShell>
            {/* messageBox.confirm / alert / error … (sap.m.MessageBox) */}
            <MessageBoxHost />
        </Ui5ThemeProvider>
    );
}

createInertiaApp({
    title: (title) => `${title} - ${appName}`,
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        // auth.permissions from the once-sent `permissions` prop, before the first render and every later one
        installPermissionsLift(props.initialPage.props as Record<string, unknown>);
        const root = createRoot(el);
        const render = () =>
            root.render(
                <AppearanceProvider>
                    <App {...props}>
                        {({ Component, props: pageProps, key }) => {
                            const layout = (Component as ComponentType & PageLayout).layout;
                            const page = createElement(Component, { key, ...pageProps });

                            return <ThemedPage>{typeof layout === 'function' ? layout(page) : page}</ThemedPage>;
                        }}
                    </App>
                </AppearanceProvider>,
            );

        // the user's language is a separate chunk (lib/i18n.ts): load it before the first paint
        // so the page doesn't flash English first
        const initialLocale = (props.initialPage.props as { locale?: unknown }).locale;
        if (typeof initialLocale === 'string' && initialLocale) {
            changeAppLanguage(initialLocale).finally(render);
        } else {
            render();
        }
    },
    // The skeleton in RouteLoadingSkeleton (rendered via AppContentFrame) is now
    // the app's single navigation-loading indicator, replacing Inertia's
    // default top progress bar.
    progress: false,
});
