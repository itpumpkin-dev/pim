import { clampSidebarWidth, SIDEBAR_WIDTH_DEFAULT, SIDEBAR_WIDTH_MAX, SIDEBAR_WIDTH_MIN, SidebarProvider, useSidebar } from '@/hooks/use-sidebar';
import '@ui5/webcomponents-icons/dist/vertical-grip.js';
import { Icon, NavigationLayout } from '@ui5/webcomponents-react';
import { useLayoutEffect, useRef, useState, type KeyboardEvent, type PointerEvent, type ReactElement, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

interface AppShellProps {
    children: ReactNode;
    /** The ShellBar (rendered into NavigationLayout's `header` slot). */
    header: ReactElement;
    /** The SideNavigation (rendered into NavigationLayout's `sideContent` slot). */
    sideContent: ReactElement;
}

const KEY_STEP = 16;

/**
 * Drag handle on the side navigation's right edge — the sap.ui.layout
 * Splitter bar (grip in the middle, col-resize cursor) for resizing the nav
 * between SIDEBAR_WIDTH_MIN and _MAX. NavigationLayout has no resizable pane
 * of its own, so this sits on top of it and drives the SideNavigation's
 * `--_ui5_side_navigation_width` (see AppSidebar). Desktop + expanded only:
 * the collapsed icon rail and the small-screen overlay keep UI5's own widths.
 *
 * Keyboard: ←/→ resize, Home/End = min/max, Enter or double-click = default.
 */
function SideNavSplitter({ top }: { top: number }) {
    const { t } = useTranslation('common');
    const { width, setWidth, commitWidth, resizing, setResizing } = useSidebar();
    const drag = useRef<{ startX: number; startWidth: number } | null>(null);
    const [hover, setHover] = useState(false);

    const onPointerDown = (e: PointerEvent<HTMLDivElement>) => {
        if (e.button !== 0) return;
        e.preventDefault();
        // pointer capture keeps the drag going over iframes (TinyMCE) and outside the window
        e.currentTarget.setPointerCapture(e.pointerId);
        drag.current = { startX: e.clientX, startWidth: width };
        setResizing(true);
    };
    const onPointerMove = (e: PointerEvent<HTMLDivElement>) => {
        if (!drag.current) return;
        setWidth(drag.current.startWidth + (e.clientX - drag.current.startX));
    };
    const endDrag = () => {
        if (!drag.current) return;
        drag.current = null;
        setResizing(false);
        commitWidth();
    };

    const setAndCommit = (px: number) => {
        setWidth(px);
        commitWidth();
    };
    const onKeyDown = (e: KeyboardEvent<HTMLDivElement>) => {
        const next =
            e.key === 'ArrowLeft'
                ? width - KEY_STEP
                : e.key === 'ArrowRight'
                  ? width + KEY_STEP
                  : e.key === 'Home'
                    ? SIDEBAR_WIDTH_MIN
                    : e.key === 'End'
                      ? SIDEBAR_WIDTH_MAX
                      : e.key === 'Enter'
                        ? SIDEBAR_WIDTH_DEFAULT
                        : null;
        if (next === null) return;
        e.preventDefault();
        setAndCommit(clampSidebarWidth(next));
    };

    const active = hover || resizing;

    return (
        <div
            role="separator"
            aria-orientation="vertical"
            aria-label={t('resizeSidebar')}
            aria-valuenow={width}
            aria-valuemin={SIDEBAR_WIDTH_MIN}
            aria-valuemax={SIDEBAR_WIDTH_MAX}
            title={t('resizeSidebar')}
            tabIndex={0}
            onPointerDown={onPointerDown}
            onPointerMove={onPointerMove}
            onPointerUp={endDrag}
            onPointerCancel={endDrag}
            onLostPointerCapture={endDrag}
            onDoubleClick={() => setAndCommit(SIDEBAR_WIDTH_DEFAULT)}
            onKeyDown={onKeyDown}
            onPointerEnter={() => setHover(true)}
            onPointerLeave={() => setHover(false)}
            style={{
                position: 'absolute',
                top,
                bottom: 0,
                // 9px hit area centred on the nav's border line
                left: width - 5,
                width: 9,
                zIndex: 4,
                cursor: 'col-resize',
                touchAction: 'none',
                display: 'flex',
                justifyContent: 'center',
                alignItems: 'center',
                outline: 'none',
            }}
        >
            {/* the bar itself — highlighted while hovered / dragged, like the sap.ui.layout Splitter bar */}
            <div
                style={{
                    position: 'absolute',
                    top: 0,
                    bottom: 0,
                    left: 4,
                    width: active ? 3 : 1,
                    marginLeft: active ? -1 : 0,
                    background: active ? 'var(--sapButton_Hover_BorderColor, var(--sapHighlightColor))' : 'transparent',
                    transition: 'background 0.15s',
                }}
            />
            <div
                style={{
                    position: 'relative',
                    display: 'flex',
                    alignItems: 'center',
                    justifyContent: 'center',
                    width: 14,
                    height: 32,
                    borderRadius: 4,
                    background: 'var(--sapButton_Background, #fff)',
                    border: '1px solid var(--sapButton_BorderColor, #bcc3ca)',
                    opacity: active ? 1 : 0.85,
                    boxShadow: active ? 'var(--sapContent_Shadow0)' : 'none',
                }}
            >
                <Icon name="vertical-grip" style={{ width: 10, height: 10, color: 'var(--sapButton_TextColor)' }} />
            </div>
        </div>
    );
}

function ShellFrame({ children, header, sideContent }: AppShellProps) {
    const { isMobile, open, openMobile, resizing } = useSidebar();
    const frameRef = useRef<HTMLDivElement>(null);
    const [navTop, setNavTop] = useState(0);

    // Desktop: the menu button flips the rail between expanded and the
    // icon-only collapsed mode. Mobile/tablet: hidden (phone) or icon rail
    // (tablet) by default, expanded on demand — NavigationLayout itself
    // turns "Expanded" into a full-width overlay below 600px.
    const expanded = isMobile ? openMobile : open;
    const showSplitter = !isMobile && open;

    // the splitter starts below the ShellBar — measure where the nav begins
    useLayoutEffect(() => {
        if (!showSplitter) return;
        const measure = () => {
            // UI5 stamps the `ui5-side-navigation` attribute on its host (NavigationLayout's own CSS keys on it)
            const nav = frameRef.current?.querySelector('[ui5-side-navigation]');
            const frame = frameRef.current?.getBoundingClientRect();
            if (nav && frame) setNavTop(nav.getBoundingClientRect().top - frame.top);
        };
        measure();
        window.addEventListener('resize', measure);
        // the ShellBar renders asynchronously (web component) — re-measure once it has
        const timer = window.setTimeout(measure, 300);
        return () => {
            window.removeEventListener('resize', measure);
            window.clearTimeout(timer);
        };
    }, [showSplitter]);

    return (
        <div ref={frameRef} style={{ position: 'absolute', inset: 0, cursor: resizing ? 'col-resize' : undefined, userSelect: resizing ? 'none' : undefined }}>
            <NavigationLayout mode={expanded ? 'Expanded' : 'Collapsed'} header={header} sideContent={sideContent}>
                {children}
            </NavigationLayout>
            {showSplitter && <SideNavSplitter top={navTop} />}
        </div>
    );
}

/**
 * SAP Fiori app shell — UI5 `NavigationLayout` (ShellBar on top, Side
 * Navigation on the left, page content in the rest). The layout positions
 * itself `absolute; inset: 0`, so it sits in a fixed full-viewport box.
 *
 * The sidebar's expanded/collapsed choice is remembered across Inertia
 * navigations for the session (`persist`) but resets to expanded on a full
 * reload; its dragged width is kept in localStorage — see hooks/use-sidebar.tsx.
 */
export function AppShell(props: AppShellProps) {
    return (
        <SidebarProvider defaultOpen persist>
            <div style={{ position: 'fixed', inset: 0, overflow: 'hidden' }}>
                <ShellFrame {...props} />
            </div>
        </SidebarProvider>
    );
}
