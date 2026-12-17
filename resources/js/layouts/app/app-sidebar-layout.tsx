import { AppContentFrame, AppPageHeader } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { FileExportDialogHost } from '@/components/file-export-dialog';
import { FlashToast } from '@/components/flash-toast';
import { type BreadcrumbItem } from '@/types';
import { createContext, useCallback, useContext, useLayoutEffect, useMemo, useState, type ReactNode } from 'react';
import { createPortal } from 'react-dom';

/*
 * The app shell (ShellBar, side navigation, the scrolling content area) is mounted once, at the root
 * of the app (PersistentAppShell in app.tsx), and stays mounted from page to page. Every page still
 * wraps itself in <AppLayout>, but that now only puts the page's breadcrumb bar and content into the
 * shell's content area (a portal). Before, each page brought its own copy of the shell, so every
 * navigation tore down and rebuilt the ShellBar and the whole side navigation — dozens of UI5 web
 * components — right as the new page arrived, which made clicking a menu entry feel sticky.
 */

interface ShellSlot {
    /** the element pages portal into — created up front, attached inside the shell's content area */
    slot: HTMLElement;
    /** a page using the shell is mounted; returns its release */
    acquire: () => () => void;
}

const ShellContext = createContext<ShellSlot | null>(null);

function createSlot(): HTMLElement {
    const el = document.createElement('div');
    el.style.display = 'contents';
    return el;
}

export function PersistentAppShell({ children }: { children: ReactNode }) {
    const [users, setUsers] = useState(0);
    // Exists before any page renders, so even the first page after a full load portals its content
    // straight in (its refs are set in its own first commit) — the shell then attaches it.
    const [slot] = useState(createSlot);
    const acquire = useCallback(() => {
        setUsers((n) => n + 1);
        return () => setUsers((n) => n - 1);
    }, []);
    const value = useMemo(() => ({ slot, acquire }), [slot, acquire]);

    return (
        <ShellContext.Provider value={value}>
            {/* shown while a page using it is mounted — not on the login or storefront pages. Going from
                one app page to the next releases and acquires in the same commit, so it stays up. */}
            {users > 0 && (
                <AppShell header={<AppSidebarHeader />} sideContent={<AppSidebar />}>
                    <AppContentFrame slot={slot} />
                </AppShell>
            )}
            {children}
        </ShellContext.Provider>
    );
}

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
    actions,
}: {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    actions?: ReactNode;
}) {
    const shell = useContext(ShellContext);
    const acquire = shell?.acquire;
    useLayoutEffect(() => acquire?.(), [acquire]);

    const page = (
        <>
            <AppPageHeader breadcrumbs={breadcrumbs} actions={actions} />
            {children}
        </>
    );

    return (
        <>
            {shell ? (
                createPortal(page, shell.slot)
            ) : (
                // rendered outside PersistentAppShell (tests, a stray root): a shell of its own, as before
                <AppShell header={<AppSidebarHeader />} sideContent={<AppSidebar />}>
                    <AppContentFrame>{page}</AppContentFrame>
                </AppShell>
            )}
            {/* per page, as before: a page's flash shows on arrival even when it repeats the last one */}
            <FlashToast />
            <FileExportDialogHost />
        </>
    );
}
