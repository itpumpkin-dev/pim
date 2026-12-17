import { describe, expect, it } from 'vitest';
import i18n, { changeAppLanguage, loadLanguage } from './i18n';

describe('i18n', () => {
    it('initializes the shared i18next singleton, defaulting to English', () => {
        expect(i18n.isInitialized).toBe(true);
        expect(i18n.language).toBe('en');
        expect(i18n.options.fallbackLng).toEqual(['en']);
        expect(i18n.options.defaultNS).toBe('common');
    });

    it('bundles English (the fallback) and loads other languages on demand', async () => {
        expect(i18n.getResourceBundle('en', 'common')).toBeTruthy();
        expect(i18n.hasResourceBundle('ja', 'common')).toBe(false);

        await loadLanguage('ja');
        expect(i18n.hasResourceBundle('ja', 'common')).toBe(true);
        expect(i18n.hasResourceBundle('ja', 'catalog')).toBe(true);
    });

    it('switches language only once its texts are loaded', async () => {
        await changeAppLanguage('th');
        expect(i18n.language).toBe('th');
        expect(i18n.t('search')).toBe('ค้นหา');
        await changeAppLanguage('en');
    });

    it('lets the latest of two quick switches win', async () => {
        const first = changeAppLanguage('zh');
        const second = changeAppLanguage('en');
        await Promise.all([first, second]);
        expect(i18n.language).toBe('en');
    });

    it('keeps isInitialized guard idempotent — importing the module again reuses the same instance', async () => {
        const again = await import('./i18n');
        expect(again.default).toBe(i18n);
        expect(again.default.isInitialized).toBe(true);
    });
});
