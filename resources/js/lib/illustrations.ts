import { registerIllustrationLoader } from '@ui5/webcomponents-base/dist/asset-registries/Illustrations.js';

// The sapIllus / tnt illustrations the app shows, registered as loaders instead of imported: each
// one carries four inline SVGs (scene, dialog, spot, dot) — tens of KB — and most are only seen
// when a table is empty or a rare dialog opens. IllustratedMessage fetches the one it needs the
// first time it renders it. Add an illustration here before using its name.
const fiori: Record<string, () => Promise<unknown>> = {
    NoData: () => import('@ui5/webcomponents-fiori/dist/illustrations/NoData.js'),
    NoEntries: () => import('@ui5/webcomponents-fiori/dist/illustrations/NoEntries.js'),
    NoFilterResults: () => import('@ui5/webcomponents-fiori/dist/illustrations/NoFilterResults.js'),
    NoSearchResults: () => import('@ui5/webcomponents-fiori/dist/illustrations/NoSearchResults.js'),
    SuccessScreen: () => import('@ui5/webcomponents-fiori/dist/illustrations/SuccessScreen.js'),
    UnableToLoad: () => import('@ui5/webcomponents-fiori/dist/illustrations/UnableToLoad.js'),
};
const tnt: Record<string, () => Promise<unknown>> = {
    SessionExpired: () => import('@ui5/webcomponents-fiori/dist/illustrations/tnt/SessionExpired.js'),
    SessionExpiring: () => import('@ui5/webcomponents-fiori/dist/illustrations/tnt/SessionExpiring.js'),
};

// "V4" is the collection these modules register under (the theme's V5 set falls back to it when it
// has no loader — the same look the app had with the direct imports)
// importing a module registers its data itself; UI5 reads the registry afterwards, not the loader's result
type Loader = Parameters<typeof registerIllustrationLoader>[1];
const loader = (load: () => Promise<unknown>) => (async () => void (await load())) as unknown as Loader;
for (const [name, load] of Object.entries(fiori)) registerIllustrationLoader(`fiori/V4/${name}`, loader(load));
for (const [name, load] of Object.entries(tnt)) registerIllustrationLoader(`tnt/V4/${name}`, loader(load));
