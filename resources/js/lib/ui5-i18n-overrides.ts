import { registerI18nLoader } from '@ui5/webcomponents-base/dist/asset-registries/i18n.js';

/**
 * Our wording on top of UI5 Web Components for React's own translations.
 * Must load after '@ui5/webcomponents-react/dist/Assets.js' (registering a loader again replaces it).
 *
 * th: FilterBar "Go" is "ไป" in UI5's bundle — we say "ค้นหา".
 */
registerI18nLoader('@ui5/webcomponents-react', 'th', async () => {
    const base = (await import('@ui5/webcomponents-react/dist/assets/i18n/messagebundle_th.json')).default;
    return { ...base, GO: 'ค้นหา' };
});
