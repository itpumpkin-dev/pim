import { router } from '@inertiajs/react';
import { Option, Select } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

/** WooCommerceSiteContext::selectorProps() — the sites, and which one this page shows. */
export interface WooSites {
    current: number;
    sites: { id: number; name: string; url: string; is_primary: boolean }[];
}

/** `{ woo_site }` for router visits / query strings, so every call stays on the page's site. */
export function wooSiteParam(wooSites?: WooSites | null): { woo_site?: number } {
    return wooSites?.current ? { woo_site: wooSites.current } : {};
}

/** Appends `woo_site` to a URL (save / sync / fetch endpoints of a WooCommerce mapping page). */
export function withWooSite(url: string, wooSites?: WooSites | null): string {
    if (!wooSites?.current) return url;
    return `${url}${url.includes('?') ? '&' : '?'}woo_site=${wooSites.current}`;
}

/**
 * Site picker of the WooCommerce mapping pages — every site has its own synced categories / brands /
 * attributes and mappings. Hidden while there is only one site. Switching reloads the page for it.
 */
export function WooSiteSelect({ wooSites }: { wooSites?: WooSites | null }) {
    const { t } = useTranslation('catalog');
    if (!wooSites || wooSites.sites.length < 2) return null;

    return (
        <Select
            accessibleName={t('wooSiteSelect')}
            tooltip={t('wooSiteSelect')}
            value={String(wooSites.current)}
            onChange={(e) => router.get(window.location.pathname, { woo_site: Number(e.detail.selectedOption.value) })}
        >
            {wooSites.sites.map((site) => (
                <Option key={site.id} value={String(site.id)}>
                    {site.is_primary ? `${site.name} (${t('wooSitePrimary')})` : site.name}
                </Option>
            ))}
        </Select>
    );
}
