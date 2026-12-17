import { createContext, useCallback, useContext, useMemo, useState, type ReactNode } from 'react';

/*
 * Keeps the app shell (ShellBar, side navigation, the scrolling content area) mounted from page to
 * page; see AppSidebarLayout. This module is in the entry bundle, so it holds no shell code itself:
 * the layout module registers how to draw the shell (registerShell) when a page that uses it is
 * loaded, and the shell's code stays in the chunk those pages share — the login and storefront
 * pages don't download it.
 */

export interface ShellSlot {
    /** the element pages portal into — created up front, attached inside the shell's content area */
    slot: HTMLElement;
    /** a page using the shell is mounted; returns its release */
    acquire: () => () => void;
}

const ShellContext = createContext<ShellSlot | null>(null);

let renderShell: ((slot: HTMLElement) => ReactNode) | null = null;

/** Called by the layout module as it loads — before any page using it renders. */
export function registerShell(render: (slot: HTMLElement) => ReactNode) {
    renderShell = render;
}

export function useShellSlot(): ShellSlot | null {
    return useContext(ShellContext);
}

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
            {users > 0 && renderShell?.(slot)}
            {children}
        </ShellContext.Provider>
    );
}
