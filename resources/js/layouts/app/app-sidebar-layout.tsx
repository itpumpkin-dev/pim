import { AppContentFrame, AppPageHeader } from '@/components/app-content';
import { AppShell } from '@/components/app-shell';
import { AppSidebar } from '@/components/app-sidebar';
import { AppSidebarHeader } from '@/components/app-sidebar-header';
import { FileExportDialogHost } from '@/components/file-export-dialog';
import { FlashToast } from '@/components/flash-toast';
import { type BreadcrumbItem } from '@/types';
import { useLayoutEffect, type ReactNode } from 'react';
import { createPortal } from 'react-dom';
import { registerShell, useShellSlot } from './persistent-shell';

/*
 * The app shell (ShellBar, side navigation, the scrolling content area) is mounted once, at the root
 * of the app (PersistentAppShell in app.tsx, persistent-shell.tsx), and stays mounted from page to page. Every page still
 * wraps itself in <AppLayout>, but that now only puts the page's breadcrumb bar and content into the
 * shell's content area (a portal). Before, each page brought its own copy of the shell, so every
 * navigation tore down and rebuilt the ShellBar and the whole side navigation — dozens of UI5 web
 * components — right as the new page arrived, which made clicking a menu entry feel sticky.
 */

registerShell((slot) => (
    <AppShell header={<AppSidebarHeader />} sideContent={<AppSidebar />}>
        <AppContentFrame slot={slot} />
    </AppShell>
));

export default function AppSidebarLayout({
    children,
    breadcrumbs = [],
    actions,
}: {
    children: ReactNode;
    breadcrumbs?: BreadcrumbItem[];
    actions?: ReactNode;
}) {
    const shell = useShellSlot();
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
