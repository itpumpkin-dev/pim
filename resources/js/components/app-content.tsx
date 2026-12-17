import { Breadcrumbs } from '@/components/breadcrumbs';
import { LocaleSwitchOverlay } from '@/components/locale-switch-overlay';
import { RouteLoadingSkeleton } from '@/components/route-loading-skeleton';
import { type BreadcrumbItem } from '@/types';
import { useLayoutEffect, useRef, type ReactNode } from 'react';

/**
 * The page content area (NavigationLayout's default slot). `<main>` is the
 * scroll container — ScrollTopButton and LocaleSwitchOverlay rely on that.
 *
 * The frame is part of the app shell, which stays mounted from page to page
 * (PersistentAppShell): each page portals its breadcrumb bar (AppPageHeader)
 * and content into the `display: contents` slot (`slot`, attached here), so they still lay out as
 * <main>'s own flex children. `scroll-region` hands <main> to Inertia's
 * scroll handling — reset to the top on a new page, kept on preserveScroll
 * visits, restored on back/forward — which a remount used to do for free.
 */
export function AppContentFrame({ children, slot }: { children?: ReactNode; slot?: HTMLElement }) {
    const hostRef = useRef<HTMLDivElement>(null);
    // the shell's page slot (PersistentAppShell) lives on across remounts of this frame
    useLayoutEffect(() => {
        const host = hostRef.current;
        if (!slot || !host) return;
        host.appendChild(slot);
        return () => slot.remove();
    }, [slot]);

    return (
        // The wrapper is exactly the visible content area. RouteLoadingSkeleton
        // sits here, outside the scrolling <main>: an absolute overlay inside a
        // scroll container only covers its first screenful, so on a scrolled or
        // long page the old content showed below it during navigation.
        // `isolation: isolate` keeps the z-indexes in here (sticky breadcrumb bar,
        // overlays) local to the content area: the collapsed SideNavigation widens
        // the hovered item over the content, and without this the breadcrumb bar
        // (z-index 5) painted over it.
        <div style={{ position: 'relative', height: '100%', minWidth: 0, isolation: 'isolate' }}>
            <main
                scroll-region=""
                style={{
                    position: 'relative',
                    height: '100%',
                    minWidth: 0,
                    overflowY: 'auto',
                    // reaching the end doesn't hand the wheel/touch on to the window behind
                    overscrollBehavior: 'contain',
                    display: 'flex',
                    flexDirection: 'column',
                    boxSizing: 'border-box',
                }}
            >
                <div ref={hostRef} style={{ display: 'contents' }}>
                    {children}
                </div>
                <LocaleSwitchOverlay />
            </main>
            <RouteLoadingSkeleton />
        </div>
    );
}

/** The page's sticky breadcrumb / actions bar at the top of <main>. */
export function AppPageHeader({ breadcrumbs = [], actions }: { breadcrumbs?: BreadcrumbItem[]; actions?: ReactNode }) {
    const showBar = breadcrumbs.length > 0 || !!actions;
    if (!showBar) return null;

    return (
        <header
            style={{
                position: 'sticky',
                top: 0,
                zIndex: 5,
                display: 'flex',
                alignItems: 'center',
                gap: '0.5rem',
                minHeight: '2.75rem',
                padding: '0 1rem',
                // classic SAP GUI screen-title bar, one step bluer than the
                // ShellBar above — colours are the --pim-crumb-* tokens in
                // app.css (light: pale blue + navy text, dark: navy + light text)
                background: 'var(--pim-crumb-bg)',
                borderBottom: '1px solid var(--pim-crumb-border)',
                color: 'var(--pim-crumb-text)',
                ['--sapTextColor' as string]: 'var(--pim-crumb-text)',
                ['--sapContent_LabelColor' as string]: 'var(--pim-crumb-label)',
                ['--sapLinkColor' as string]: 'var(--pim-crumb-text)',
                ['--sapLink_Hover_Color' as string]: 'var(--pim-crumb-link-hover)',
                ['--sapLink_Active_Color' as string]: 'var(--pim-crumb-link-hover)',
                flexShrink: 0,
            }}
        >
            <div style={{ flex: 1, minWidth: 0, overflow: 'hidden' }}>
                <Breadcrumbs breadcrumbs={breadcrumbs} />
            </div>
            {actions && <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexShrink: 0 }}>{actions}</div>}
        </header>
    );
}
