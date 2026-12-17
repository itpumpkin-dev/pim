import i18n, { changeAppLanguage } from '@/lib/i18n';
import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { useEffect, useSyncExternalStore } from 'react';

function readCookie(name: string): string | null {
    const match = document.cookie.match(new RegExp('(?:^|; )' + name.replace(/[.$?*|{}()[\]\\/+^]/g, '\\$&') + '=([^;]*)'));
    return match ? decodeURIComponent(match[1]) : null;
}

// Shared across every useLocale() call site (the header dropdown, Edit
// Product, category editors, ...) instead of each holding its own
// useState. Those call sites used to be independent React state: clicking
// a language in the dropdown only updated *that* component's own state
// instantly, while every other useLocale() consumer kept showing the old
// language until router.reload() below landed and its own sync effect
// caught up — visible as a flash back to the old language everywhere except
// the dropdown itself. Routing every instance through this one store makes
// the optimistic switch land everywhere at once.
let sharedLocale: string | null = null;
let sharedSwitching = false;
const listeners = new Set<() => void>();

function emitChange() {
    listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
    listeners.add(listener);
    return () => listeners.delete(listener);
}

// Tracks which locale switch is the most recent, so an older switch's
// in-flight request can't clobber a newer one that already resolved (see
// setLocale()).
let latestRequestedLocale: string | null = null;

export function useLocale() {
    const { locale: serverLocale, locales } = usePage<SharedData>().props;
    const locale = useSyncExternalStore(subscribe, () => sharedLocale ?? serverLocale);
    // True from the moment setLocale() is called until the background
    // router.reload() below (or an earlier bail-out) settles. Server-resolved
    // labels baked into the current page's props (e.g. an attribute/category
    // name via app()->getLocale()) don't update until that reload lands, so
    // callers needing to show a loading state during that gap (e.g. Edit
    // Product's field area) can key off this instead of building their own
    // tracking for a switch this hook already owns.
    const switchingLocale = useSyncExternalStore(subscribe, () => sharedSwitching);

    // Stay in sync with the server-resolved locale after a real page visit
    // (e.g. a normal link click, or the very first load), in case it was
    // set some other way than setLocale() below (a fresh session's cookie,
    // for instance).
    useEffect(() => {
        if (serverLocale && serverLocale !== sharedLocale) {
            sharedLocale = serverLocale;
            emitChange();
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [serverLocale]);

    const setLocale = (code: string) => {
        // UI strings live client-side (see lib/i18n.ts — a language not used yet
        // is one small chunk to fetch), so switching language doesn't need a
        // server round-trip — flip it as soon as its texts are there. Going through Inertia's router here used to
        // force a full reload of the current page just to re-render it in
        // the new language, which made every switch feel like a full
        // navigation for no real reason.
        sharedLocale = code;
        sharedSwitching = true;
        emitChange();
        void changeAppLanguage(code);
        latestRequestedLocale = code;

        fetch('/locale', {
            method: 'PUT',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-XSRF-TOKEN': readCookie('XSRF-TOKEN') ?? '',
            },
            body: JSON.stringify({ code }),
        })
            .then((response) => {
                // fetch() only rejects on network-level failures — a 419
                // (stale CSRF token), 422, or 500 still resolves here. Don't
                // reload on a failed persist: the server's locale didn't
                // actually change, so refetching props now would pull stale-
                // language data and the sync effect below would silently
                // flip the whole app's displayed language back.
                if (!response.ok) {
                    sharedSwitching = false;
                    emitChange();
                    return;
                }

                // A newer switch may have already been requested (and even
                // resolved) while this one was in flight — e.g. two clicks
                // in quick succession completing out of order. Only the
                // latest one should ever trigger a reload; an older one
                // finishing last would otherwise drag the UI back to a
                // language the user already switched away from.
                if (latestRequestedLocale !== code) {
                    return;
                }

                // Some of the current page's props were computed server-side
                // in the *old* locale (e.g. a product name resolved via
                // app()->getLocale()) — those won't catch up on their own
                // since nothing re-ran that PHP code. A partial reload
                // re-fetches just this page's props in the background (no
                // full navigation, no scroll jump, no unmounting anything)
                // now that the fetch above has persisted the new locale
                // server-side, so this reload resolves it correctly. Chained
                // after the fetch (not fired in parallel) so the cookie/user
                // preference is guaranteed to be in place before it runs.
                // reload() always preserves scroll/state (that's what makes
                // it a "reload" rather than a "visit") — no options needed.
                router.reload({
                    onFinish: () => {
                        sharedSwitching = false;
                        emitChange();
                    },
                });
            })
            .catch(() => {
                // Best-effort: worst case the preference doesn't stick server-side
                // this session, and the next full page load falls back to
                // whatever cookie/user default was already there — harmless.
                sharedSwitching = false;
                emitChange();
            });
    };

    return { locale, locales, setLocale, switchingLocale } as const;
}

// Keeps i18next's active language in lockstep with the server-resolved
// locale after every Inertia navigation or language switch.
export function useSyncI18nLanguage() {
    const { locale } = useLocale();

    useEffect(() => {
        if (!locale) {
            return;
        }

        const sync = () => {
            if (typeof locale === 'string' && i18n.language !== locale) {
                void changeAppLanguage(locale);
            }
        };

        // i18n.init() (lib/i18n.ts) resolves asynchronously even with sync
        // resources — calling changeLanguage() before it settles leaves
        // i18next's internal language-utils state half-built and throws.
        if (i18n.isInitialized) {
            sync();
        } else {
            i18n.on('initialized', sync);
            return () => i18n.off('initialized', sync);
        }
    }, [locale]);
}
