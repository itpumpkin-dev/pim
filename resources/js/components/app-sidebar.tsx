import { filterNavItemsByPermission, useMainNavItems } from '@/hooks/use-nav-items';
import { useSidebar } from '@/hooks/use-sidebar';
import { APP_VERSION_TEXT } from '@/lib/app-version';
import { type NavItem, type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { addCustomCSS } from '@ui5/webcomponents-base/dist/Theming.js';
// Every glyph named by NavItem.icon in hooks/use-nav-items.ts must be
// registered once — UI5 renders nothing for an icon whose module was never
// imported. Keep this list in sync with that file.
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/badge.js';
import '@ui5/webcomponents-icons/dist/building.js';
import '@ui5/webcomponents-icons/dist/cart.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/collapse-all.js';
import '@ui5/webcomponents-icons/dist/course-book.js';
import '@ui5/webcomponents-icons/dist/database.js';
import '@ui5/webcomponents-icons/dist/direction-arrows.js';
import '@ui5/webcomponents-icons/dist/download-from-cloud.js';
import '@ui5/webcomponents-icons/dist/employee.js';
import '@ui5/webcomponents-icons/dist/expand-all.js';
import '@ui5/webcomponents-icons/dist/globe.js';
import '@ui5/webcomponents-icons/dist/group.js';
import '@ui5/webcomponents-icons/dist/hint.js';
import '@ui5/webcomponents-icons/dist/history.js';
import '@ui5/webcomponents-icons/dist/home.js';
import '@ui5/webcomponents-icons/dist/key.js';
import '@ui5/webcomponents-icons/dist/process.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/retail-store.js';
import '@ui5/webcomponents-icons/dist/role.js';
import '@ui5/webcomponents-icons/dist/settings.js';
import '@ui5/webcomponents-icons/dist/supplier.js';
import '@ui5/webcomponents-icons/dist/switch-classes.js';
import '@ui5/webcomponents-icons/dist/tag.js';
import '@ui5/webcomponents-icons/dist/task.js';
import '@ui5/webcomponents-icons/dist/translate.js';
import '@ui5/webcomponents-icons/dist/tree.js';
import '@ui5/webcomponents-icons/dist/upload-to-cloud.js';
import '@ui5/webcomponents-icons/dist/write-new.js';
import {
    Button,
    Menu,
    MenuItem,
    SideNavigation,
    SideNavigationGroup,
    SideNavigationItem,
    SideNavigationSubItem,
    type SideNavigationDomRef,
    type SideNavigationPropTypes,
} from '@ui5/webcomponents-react';
import { useEffect, useLayoutEffect, useMemo, useRef, useState, type CSSProperties } from 'react';
import { createPortal } from 'react-dom';
import { useTranslation } from 'react-i18next';

/*
 * Extra CSS inside the side navigation's shadow DOM — UI5's official hook, applied to every
 * instance of the tag (including the copies UI5 puts in the collapsed rail's popup):
 *  - a thin scrollbar on the scrolling item list (`scrollbar-width` isn't inherited)
 *  - sap.tnt "SideNavigationWrapping": long texts wrap in the collapsed rail's popup too
 *    (UI5 keeps them on one line there and stretches the popup) — the popup is capped at
 *    20rem and the texts break onto more lines
 */
addCustomCSS(
    'ui5-side-navigation',
    `.ui5-sn-list { scrollbar-width: thin; }
     .ui5-side-navigation-popover .ui5-side-navigation-in-popover { max-width: 20rem; }`,
);
const POPUP_WRAP_CSS = `:host([in-popover]) .ui5-sn-item-text { white-space: normal; overflow-wrap: anywhere; }
    :host([in-popover]) .ui5-sn-item { height: auto; padding-block: 0.375rem; }`;
// a branch nested one level deeper than SideNavigation allows (มาสเตอร์ > เวนเดอร์ > …, lifted by toItems)
// is indented under the item it belongs to — not in the collapsed rail's popup, which lists one item only
const NESTED_ITEM_CSS = `:host([data-nested]:not([in-popover]):not([side-nav-collapsed])) .ui5-sn-item.ui5-sn-item-level1 { padding-inline-start: 1rem; }`;
const NESTED_SUB_CSS = `:host([data-nested]:not([in-popover]):not([side-nav-collapsed])) .ui5-sn-item.ui5-sn-item-level2 { padding-inline-start: calc(var(--_ui5_side_navigation_group_icon_width) + 1rem); }`;
// The item that just became selected (data-just-selected, set by AppSidebar only when the selection
// moved to it) eases in: its selection background fades in, an accent bar flashes at its start edge,
// the icon pops and the text slides in. Plain re-visits of the same menu don't replay it.
const SELECT_ANIM_CSS = `
    @keyframes pim-sn-select {
        from { background-color: transparent; box-shadow: inset 0 0 0 0 var(--sapList_SelectionBorderColor); }
        35% { box-shadow: inset 0.1875rem 0 0 0 var(--sapList_SelectionBorderColor); }
        to { box-shadow: inset 0 0 0 0 transparent; }
    }
    @keyframes pim-sn-pop { from { transform: scale(0.7); opacity: 0.4; } 60% { transform: scale(1.12); } to { transform: none; opacity: 1; } }
    @keyframes pim-sn-slide { from { transform: translateX(-0.375rem); opacity: 0.4; } to { transform: none; opacity: 1; } }
    :host([data-just-selected]) .ui5-sn-item.ui5-sn-item-selected { animation: pim-sn-select 0.6s ease-out; }
    :host([data-just-selected]) .ui5-sn-item-selected .ui5-sn-item-icon { animation: pim-sn-pop 0.5s cubic-bezier(0.22, 1, 0.36, 1); }
    :host([data-just-selected]) .ui5-sn-item-selected .ui5-sn-item-text { animation: pim-sn-slide 0.5s cubic-bezier(0.22, 1, 0.36, 1); }
    @media (prefers-reduced-motion: reduce) {
        :host([data-just-selected]) .ui5-sn-item.ui5-sn-item-selected,
        :host([data-just-selected]) .ui5-sn-item-selected .ui5-sn-item-icon,
        :host([data-just-selected]) .ui5-sn-item-selected .ui5-sn-item-text { animation: none; }
    }`;
// sample look: top-level items (icon + text) in bold dark text, sub-items in grey — a selected
// or pressed sub-item turns dark again so it still stands out
addCustomCSS(
    'ui5-side-navigation-item',
    `${POPUP_WRAP_CSS}
    ${SELECT_ANIM_CSS}
    :host(:not([design="Action"])) .ui5-sn-item-level1:not(.ui5-sn-item-disabled) .ui5-sn-item-text {
        font-family: var(--sapFontFamily);
        font-weight: 700;
        color: var(--sapList_TextColor);
    }
    ${NESTED_ITEM_CSS}`,
);
addCustomCSS(
    'ui5-side-navigation-sub-item',
    `${POPUP_WRAP_CSS}
    ${SELECT_ANIM_CSS}
    ${NESTED_SUB_CSS}
    .ui5-sn-item-level2 .ui5-sn-item-text { color: var(--pim-nav-sub-text, var(--sapContent_LabelColor)); }
    .ui5-sn-item-level2.ui5-sn-item-selected .ui5-sn-item-text,
    .ui5-sn-item-level2:active .ui5-sn-item-text { color: var(--sapList_TextColor); }`,
);

/** "Quick Create" entries in the fixed area at the bottom of the nav (sap.tnt sample) — each needs its create permission */
const QUICK_CREATE = [
    { key: 'product', label: 'quickCreateProduct', icon: 'product', url: '/catalog/products/create', permission: 'products.create_products' },
    { key: 'category', label: 'quickCreateCategory', icon: 'tree', url: '/catalog/categories/create', permission: 'categories.create_categories' },
    {
        key: 'familyBinding',
        label: 'quickCreateFamilyBinding',
        icon: 'chain-link',
        url: '/catalog/family-bindings/create',
        permission: 'attribute_families.assign_default_family',
    },
    {
        key: 'import',
        label: 'quickCreateImport',
        icon: 'download-from-cloud',
        url: '/import-export/imports/create',
        permission: 'import_configs.create_import_configs',
    },
    {
        key: 'export',
        label: 'quickCreateExport',
        icon: 'upload-to-cloud',
        url: '/import-export/exports/create',
        permission: 'export_configs.create_export_configs',
    },
] as const;

const QUICK_CREATE_ID = 'pim-sidenav-quick-create';
const SETTINGS_URL = '/settings/profile';

// Selected item key of the previous render, kept in module scope because the shell remounts on every
// Inertia visit. `undefined` = first render since page load: nothing animates on a fresh load.
let lastSelectedKey: string | null | undefined;

/**
 * The nav tree as UI5's SideNavigation can render it. SideNavigation has a
 * fixed shape — optional SideNavigationGroup (a titled section) >
 * SideNavigationItem (icon + text) > SideNavigationSubItem (text only) — so
 * the free-form NavItem tree from use-nav-items.ts is mapped onto it here:
 *
 *  - a top-level leaf (Dashboard) → a plain item;
 *  - a top-level node with children (Catalog, Import/Export, System) → a group;
 *  - inside a group, each child → an item, its leaf children → sub-items;
 *  - anything nested deeper than that (Catalog > Master > Marketplace >
 *    {platform}) can't be a sub-sub-item, so that branch is lifted to its
 *    own item right after its parent (Master, then Marketplace).
 */
interface SideNode {
    key: string;
    kind: 'group' | 'item' | 'sub';
    title: string;
    icon?: string;
    url?: string;
    source: NavItem;
    children: SideNode[];
    /** a lifted branch (see toItems): key of the item it was nested in — shown only while that item is expanded, indented */
    parent?: string;
}

// A group whose only child repeats its own title (e.g. "Products" > "Products")
// is really just that one leaf — every Catalog entity is wrapped in a group
// for a uniform data shape, but a header restating the single link below it is
// noise. Unwrap it so it renders as a plain link.
function unwrap(item: NavItem): NavItem {
    let node = item;
    while (node.items && node.items.length === 1 && node.items[0].title === node.title) {
        node = node.items[0];
    }
    return node;
}

// Stable key for a node — its path down the (original) tree. `title` alone
// isn't unique across the whole tree, and a group node has no `url`.
const keyOf = (parentKey: string, item: NavItem) => `${parentKey}/${item.title}`;

function toItems(list: NavItem[], parentKey: string): SideNode[] {
    const result: SideNode[] = [];
    for (const raw of list) {
        const item = unwrap(raw);
        const key = keyOf(parentKey, item);
        const children = item.items ?? [];

        if (children.length === 0) {
            result.push({ key, kind: 'item', title: item.title, icon: item.icon ?? undefined, url: item.url, source: item, children: [] });
            continue;
        }

        const subs: SideNode[] = [];
        const lifted: SideNode[] = [];
        for (const rawChild of children) {
            const child = unwrap(rawChild);
            if (child.items && child.items.length > 0) {
                lifted.push(...toItems([child], key).map((node) => ({ ...node, parent: node.parent ?? key })));
            } else {
                subs.push({ key: keyOf(key, child), kind: 'sub', title: child.title, url: child.url, source: child, children: [] });
            }
        }

        const hasOwnItem = subs.length > 0 || !!item.url;
        if (hasOwnItem) {
            result.push({ key, kind: 'item', title: item.title, icon: item.icon ?? undefined, url: item.url, source: item, children: subs });
        }
        // nothing of the parent rendered → its lifted branches stand on their own
        result.push(...(hasOwnItem ? lifted : lifted.map((node) => (node.parent === key ? { ...node, parent: undefined } : node))));
    }
    return result;
}

function toSideNavTree(items: NavItem[]): SideNode[] {
    return items.map((raw) => {
        const item = unwrap(raw);
        const key = keyOf('', item);
        const children = item.items ?? [];
        if (children.length === 0) {
            return { key, kind: 'item', title: item.title, icon: item.icon ?? undefined, url: item.url, source: item, children: [] };
        }
        return { key, kind: 'group', title: item.title, source: item, children: toItems(children, key) };
    });
}

/**
 * How strongly `item` claims the current path — the length of the longest
 * matching URL prefix (0 = no match). Nav items only list each section's
 * top-level URL (e.g. /catalog/products), so match by path prefix with a '/'
 * boundary (nested detail pages, ?query strings), honouring
 * matchUrls/excludeUrls. The longest match wins so overlapping prefixes
 * (/catalog/attributes vs /catalog/attributes/api-sources) pick the right one.
 */
function matchScore(item: NavItem, currentPath: string): number {
    const matches = (url?: string) => !!url && (currentPath === url || currentPath.startsWith(url.endsWith('/') ? url : url + '/'));
    let score = 0;
    if (matches(item.url) && !(item.excludeUrls ?? []).some(matches)) score = item.url!.length;
    for (const url of item.matchUrls ?? []) {
        if (matches(url)) score = Math.max(score, url.length);
    }
    return score;
}

function findSelected(tree: SideNode[], currentPath: string): { key: string | null; branch: string[] } {
    let best: { key: string; branch: string[]; score: number } | null = null;
    const walk = (nodes: SideNode[], ancestors: string[]) => {
        for (const node of nodes) {
            if (node.children.length > 0) {
                walk(node.children, [...ancestors, node.key]);
            }
            if (node.kind !== 'group' && node.url) {
                const score = matchScore(node.source, currentPath);
                if (score > 0 && (!best || score > best.score)) best = { key: node.key, branch: ancestors, score };
            }
        }
    };
    // a lifted item's own parent item (and that one's) must be open too, or the selection stays hidden
    const parentOf = new Map<string, string>();
    const collect = (nodes: SideNode[]) =>
        nodes.forEach((node) => {
            if (node.parent) parentOf.set(node.key, node.parent);
            collect(node.children);
        });
    collect(tree);
    const withParents = (branch: string[]) => {
        const out = [...branch];
        for (const k of branch) for (let p = parentOf.get(k); p; p = parentOf.get(p)) out.push(p);
        return out;
    };
    walk(tree, []);
    const found = best as { key: string; branch: string[] } | null;
    return { key: found?.key ?? null, branch: found ? withParents(found.branch) : [] };
}

// Expanded/collapsed state of every group and parent item, remembered across
// navigations and reloads (the whole shell remounts on each Inertia visit).
const STORAGE_KEY = 'pim.sidenav.expanded';

function readExpanded(): Record<string, boolean> {
    try {
        const saved = window.localStorage.getItem(STORAGE_KEY);
        return saved ? (JSON.parse(saved) as Record<string, boolean>) : {};
    } catch {
        return {}; // private mode / disabled storage
    }
}

// Scroll position of the nav's item list, kept across navigations: each page renders its own
// AppLayout, so the whole shell — this sidebar included — remounts on every Inertia visit and the
// list would jump back to the top. Module scope survives the remount; sessionStorage a reload.
const SCROLL_KEY = 'pim.sidenav.scrollTop';
let savedScrollTop: number | null = null;

function readScrollTop(): number {
    if (savedScrollTop !== null) return savedScrollTop;
    try {
        return Number(window.sessionStorage.getItem(SCROLL_KEY)) || 0;
    } catch {
        return 0;
    }
}

function writeScrollTop(value: number) {
    savedScrollTop = value;
    try {
        window.sessionStorage.setItem(SCROLL_KEY, String(Math.round(value)));
    } catch {
        /* ignore */
    }
}

/**
 * Restores and then tracks the scroll position of SideNavigation's scrolling item list (in its
 * shadow DOM, rendered asynchronously — and its items may still be growing, so the restore
 * retries for a few frames until the list is tall enough to take the saved position).
 */
function useKeepNavScroll(navRef: { current: HTMLElement | null }) {
    useEffect(() => {
        const nav = navRef.current;
        if (!nav) return;
        const target = readScrollTop();
        let list: HTMLElement | null = null;
        let frame = 0;
        let tries = 0;
        const onScroll = () => list && writeScrollTop(list.scrollTop);

        const restore = () => {
            list = nav.shadowRoot?.querySelector<HTMLElement>('.ui5-sn-list.ui5-sn-flexible') ?? null;
            if (list && target > 0) list.scrollTop = target;
            const done = list !== null && (target === 0 || Math.abs(list.scrollTop - target) < 1);
            if (!done && tries++ < 60) {
                frame = window.requestAnimationFrame(restore);
                return;
            }
            // only now: the scroll events of a list still growing would save a position short of the target
            list?.addEventListener('scroll', onScroll, { passive: true });
        };
        restore();

        return () => {
            window.cancelAnimationFrame(frame);
            list?.removeEventListener('scroll', onScroll);
        };
    }, [navRef]);
}

/**
 * SAP Fiori Side Navigation on the official UI5 `SideNavigation`, placed in
 * NavigationLayout's `sideContent` slot by AppShell. Items are filtered by
 * the viewer's permissions, the item matching the current URL is selected
 * (and its branch force-expanded), and clicks go through Inertia's
 * `router.visit` so navigation stays client-side — each leaf still carries a
 * real `href`, so ctrl/⌘/shift-click opens it in a new tab as before.
 *
 * Collapsed mode (icon rail with a flyout per item) and the small-screen
 * overlay are the control's own behaviour, driven by NavigationLayout's
 * `mode` (see app-shell.tsx).
 */
export function AppSidebar({ slot }: { slot?: string }) {
    const { t } = useTranslation('nav');
    const page = usePage<SharedData>();
    const { auth } = page.props;
    const { isMobile, setOpenMobile, width, resizing, state } = useSidebar();
    const mainNavItems = useMainNavItems();
    const navRef = useRef<SideNavigationDomRef | null>(null);
    useKeepNavScroll(navRef);

    const tree = useMemo(() => toSideNavTree(filterNavItemsByPermission(mainNavItems, auth.permissions)), [mainNavItems, auth.permissions]);

    const currentPath = page.url.split('?')[0];
    const selected = useMemo(() => findSelected(tree, currentPath), [tree, currentPath]);

    // The item to animate (SELECT_ANIM_CSS): set only when the selection moved to a different item.
    // A layout effect, so the attribute is in place before UI5 renders the item's shadow DOM. Removed
    // once the animation is over (0.6s), so a later re-render of the item (e.g. collapsing the nav to
    // the icon rail) doesn't replay it.
    const [justSelectedKey, setJustSelectedKey] = useState<string | null>(null);
    useLayoutEffect(() => {
        if (lastSelectedKey !== undefined && selected.key && selected.key !== lastSelectedKey) setJustSelectedKey(selected.key);
        lastSelectedKey = selected.key;
    }, [selected.key]);
    useEffect(() => {
        if (!justSelectedKey) return;
        const timer = window.setTimeout(() => setJustSelectedKey(null), 800);
        return () => window.clearTimeout(timer);
    }, [justSelectedKey]);

    const [expanded, setExpanded] = useState<Record<string, boolean>>(() => {
        const initial = readExpanded();
        selected.branch.forEach((k) => (initial[k] = true));
        return initial;
    });

    // Keep the active branch open as the route changes without disturbing
    // whatever else the user has expanded or collapsed.
    useEffect(() => {
        setExpanded((prev) => {
            if (selected.branch.every((k) => prev[k])) return prev;
            const next = { ...prev };
            selected.branch.forEach((k) => (next[k] = true));
            return next;
        });
    }, [selected.branch]);

    const isExpanded = (node: SideNode) => expanded[node.key] ?? node.kind === 'group';

    const saveExpanded = (update: (prev: Record<string, boolean>) => Record<string, boolean>) =>
        setExpanded((prev) => {
            const next = update(prev);
            try {
                window.localStorage.setItem(STORAGE_KEY, JSON.stringify(next));
            } catch {
                /* ignore */
            }
            return next;
        });

    const onItemToggle: SideNavigationPropTypes['onItemToggle'] = (e) => {
        const item = e.detail.item as unknown as HTMLElement & { expanded: boolean };
        const key = item.dataset.key;
        if (!key) return;
        // fired *before* UI5 flips `expanded`, so the new value is the inverse
        const value = !item.expanded;
        saveExpanded((prev) => ({ ...prev, [key]: value }));
    };

    // Every node that can open/close: the groups and the items with sub-items — for the header's
    // "Expand all" / "Collapse all" buttons.
    const expandable = useMemo(() => {
        const nodes: SideNode[] = [];
        const walk = (list: SideNode[]) =>
            list.forEach((node) => {
                if (node.kind === 'group' || node.children.length > 0) nodes.push(node);
                walk(node.children);
            });
        walk(tree);
        return nodes;
    }, [tree]);
    const allExpanded = expandable.every(isExpanded);
    const allCollapsed = !expandable.some(isExpanded);
    const setAll = (value: boolean) => saveExpanded((prev) => ({ ...prev, ...Object.fromEntries(expandable.map((node) => [node.key, value])) }));

    const visit =
        (url: string) =>
        (e: { detail: { altKey?: boolean; ctrlKey?: boolean; metaKey?: boolean; shiftKey?: boolean }; preventDefault: () => void }) => {
            const { altKey, ctrlKey, metaKey, shiftKey } = e.detail;
            if (altKey || ctrlKey || metaKey || shiftKey) return; // let the real href open a new tab/window
            e.preventDefault();
            if (isMobile) setOpenMobile(false);
            router.visit(url);
        };

    const byKey = useMemo(() => {
        const map = new Map<string, SideNode>();
        const walk = (nodes: SideNode[]) => nodes.forEach((node) => (map.set(node.key, node), walk(node.children)));
        walk(tree);
        return map;
    }, [tree]);
    // a lifted branch shows only while every item it was nested in is open — except in the collapsed
    // icon rail, which has no expanded state (each item opens its own flyout)
    const railMode = !isMobile && state === 'collapsed';
    const isVisible = (node: SideNode): boolean => {
        if (railMode) return true;
        const parent = node.parent ? byKey.get(node.parent) : undefined;
        return !parent || (isExpanded(parent) && isVisible(parent));
    };

    const renderItem = (node: SideNode) => {
        if (!isVisible(node)) return null;
        const hasSubs = node.children.length > 0;
        const nested = node.parent ? '' : undefined;
        return (
            <SideNavigationItem
                key={node.key}
                data-key={node.key}
                data-nested={nested}
                data-just-selected={justSelectedKey === node.key ? '' : undefined}
                text={node.title}
                tooltip={node.title}
                icon={node.icon}
                href={node.url}
                selected={selected.key === node.key}
                expanded={hasSubs ? isExpanded(node) : undefined}
                // Parent items without a page of their own (Master, Attributes,
                // Marketplace) only expand/collapse their sub-items.
                unselectable={hasSubs && !node.url}
                onClick={node.url ? visit(node.url) : undefined}
            >
                {node.children.map((sub) => (
                    <SideNavigationSubItem
                        key={sub.key}
                        data-key={sub.key}
                        data-nested={nested}
                        data-just-selected={justSelectedKey === sub.key ? '' : undefined}
                        text={sub.title}
                        tooltip={sub.title}
                        href={sub.url}
                        selected={selected.key === sub.key}
                        onClick={sub.url ? visit(sub.url) : undefined}
                    />
                ))}
            </SideNavigationItem>
        );
    };

    const quickCreate = QUICK_CREATE.filter((entry) => auth.permissions.includes(entry.permission));
    const [quickCreateOpen, setQuickCreateOpen] = useState(false);
    const onSettingsPage = currentPath === '/settings' || currentPath.startsWith('/settings/');

    // fixed area at the bottom (sap.tnt sample): Quick Create (an action, not a page), Settings, build version
    const fixedItems = [
        quickCreate.length > 0 && (
            <SideNavigationItem
                key="quick-create"
                id={QUICK_CREATE_ID}
                design="Action"
                unselectable
                icon="write-new"
                text={t('quickCreate')}
                tooltip={t('quickCreate')}
                aria-haspopup="menu"
                // open only: a click outside (this item included) already closes the menu via onClose —
                // toggling here would reopen it on the very click that closed it
                onClick={() => setQuickCreateOpen(true)}
            />
        ),
        <SideNavigationItem
            key="settings"
            icon="settings"
            text={t('settings')}
            tooltip={t('settings')}
            href={SETTINGS_URL}
            selected={onSettingsPage}
            onClick={visit(SETTINGS_URL)}
        />,
        // Build version; disabled = greyed, not clickable.
        <SideNavigationItem key="version" icon="hint" text={APP_VERSION_TEXT} tooltip={APP_VERSION_TEXT} disabled />,
    ].filter(Boolean);

    return (
        <>
            <SideNavigation
                ref={navRef}
                slot={slot}
                data-ui5-compact-size
                // desktop width from the splitter (app-shell.tsx); no width transition while dragging
                style={
                    isMobile
                        ? undefined
                        : ({ '--_ui5_side_navigation_width': `${width}px`, ...(resizing ? { transition: 'none' } : {}) } as CSSProperties)
                }
                onItemToggle={onItemToggle}
                accessibleName={t('mainNavigation')}
                fixedItems={fixedItems}
                // shown only while the nav is expanded (UI5 hides the header slot in the collapsed rail)
                header={
                    expandable.length > 0 ? (
                        <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.25rem', padding: '0.25rem 0.5rem' }}>
                            <Button
                                design="Transparent"
                                icon="expand-all"
                                tooltip={t('expandAll')}
                                accessibleName={t('expandAll')}
                                disabled={allExpanded}
                                onClick={() => setAll(true)}
                            />
                            <Button
                                design="Transparent"
                                icon="collapse-all"
                                tooltip={t('collapseAll')}
                                accessibleName={t('collapseAll')}
                                disabled={allCollapsed}
                                onClick={() => setAll(false)}
                            />
                        </div>
                    ) : undefined
                }
            >
                {tree.map((node) =>
                    node.kind === 'group' ? (
                        <SideNavigationGroup key={node.key} data-key={node.key} text={node.title} expanded={isExpanded(node)}>
                            {node.children.map(renderItem)}
                        </SideNavigationGroup>
                    ) : (
                        renderItem(node)
                    ),
                )}
            </SideNavigation>
            {/* portal: a sibling of the nav would land in NavigationLayout's content slot */}
            {quickCreate.length > 0 &&
                createPortal(
                    <Menu opener={QUICK_CREATE_ID} open={quickCreateOpen} headerText={t('quickCreate')} onClose={() => setQuickCreateOpen(false)}>
                        {quickCreate.map((entry) => (
                            <MenuItem
                                key={entry.key}
                                icon={entry.icon}
                                text={t(entry.label)}
                                onClick={() => {
                                    setQuickCreateOpen(false);
                                    if (isMobile) setOpenMobile(false);
                                    router.visit(entry.url);
                                }}
                            />
                        ))}
                    </Menu>,
                    document.body,
                )}
        </>
    );
}
