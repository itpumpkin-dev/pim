import i18n from 'i18next';
import { initReactI18next } from 'react-i18next';

type Bundle = Record<string, string>;

// English is the fallback language, so it is bundled with the app: a key missing from another
// language (or a language still loading) always has something to show. Every other language is
// loaded on demand — bundling all seven made ~900 KB of the app's first download, while a user
// only ever reads one. vite.config.ts (manualChunks) puts each language's namespaces into one
// chunk, so loading a language is a single request.
const FALLBACK = 'en';
const bundled = import.meta.glob('../locales/en/*.json', { eager: true, import: 'default' }) as Record<string, Bundle>;
const lazy = import.meta.glob(['../locales/*/*.json', '!../locales/en/*.json'], { import: 'default' }) as Record<string, () => Promise<Bundle>>;

const PATH = /\.\.\/locales\/([^/]+)\/([^/]+)\.json$/;

const resources: Record<string, Record<string, Bundle>> = {};
for (const path in bundled) {
    const match = path.match(PATH);
    if (!match) continue;
    const [, lng, ns] = match;
    resources[lng] ??= {};
    resources[lng][ns] = bundled[path];
}

// Guard against re-initializing the shared i18next singleton: in dev, this
// module has no HMR boundary of its own (it exports no React component, so
// Fast Refresh can't hot-swap it in place) — an edit anywhere in its import
// chain re-executes this file, and calling init() again mid-flight on an
// already-initializing instance corrupts its internal language-resolution
// state (surfaces as "codes.forEach is not a function" from changeLanguage).
if (!i18n.isInitialized) {
    i18n.use(initReactI18next).init({
        resources,
        lng: FALLBACK,
        fallbackLng: FALLBACK,
        defaultNS: 'common',
        interpolation: { escapeValue: false },
    });
}

const loading = new Map<string, Promise<void>>();

/** Loads every namespace of `lng` into i18next (once; later calls reuse the same promise). */
export function loadLanguage(lng: string): Promise<void> {
    if (lng === FALLBACK) return Promise.resolve();
    let pending = loading.get(lng);
    if (!pending) {
        const files = Object.entries(lazy).filter(([path]) => path.match(PATH)?.[1] === lng);
        pending = Promise.all(
            files.map(async ([path, load]) => {
                const ns = path.match(PATH)![2];
                i18n.addResourceBundle(lng, ns, await load(), true, true);
            }),
        ).then(() => undefined);
        // a failed load (offline, deploy swapped the chunk) may be retried by the next call
        pending.catch(() => loading.delete(lng));
        loading.set(lng, pending);
    }
    return pending;
}

let latestRequested: string | null = null;

/** Switches the UI language once its texts are loaded — use this instead of i18n.changeLanguage(). */
export async function changeAppLanguage(lng: string): Promise<void> {
    latestRequested = lng;
    try {
        await loadLanguage(lng);
    } catch {
        // texts couldn't load: switch anyway — every key falls back to English
    }
    // a newer switch was asked for while this language was loading: that one wins
    if (latestRequested !== lng) return;
    if (i18n.language !== lng) await i18n.changeLanguage(lng);
}

export default i18n;
