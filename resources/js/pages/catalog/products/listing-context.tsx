import { formatDateTime } from '@/lib/format';
import { MessageStrip, ObjectStatus } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

import styles from './listing-context.module.css';

/**
 * The product page / edit page opened from the E-Commerce work grid (?listing=): what that
 * marketplace listing has now, next to each PIM field its push reads (ProductController::
 * listingContext(), ListingFieldComparison) — the platform side as of the last sync.
 */

export type ListingFieldState = 'same' | 'different' | 'no_platform' | 'no_pim' | 'info';
export interface ListingField {
    /** the push field (name, price, …), `attribute` for a platform attribute, `images` */
    target: string;
    label: string;
    platform: { text?: string; images?: string[] } | null;
    state: ListingFieldState;
}
export interface ListingContext {
    listing: {
        id: number;
        platform: string;
        platform_label: string;
        shop: string | null;
        item_id: string;
        variant_id: string;
        seller_sku: string | null;
        url: string | null;
        status: string | null;
        is_active: boolean;
        pack_quantity: number | null;
    };
    synced_at: string | null;
    detail_fetched: boolean;
    /** by PIM attribute id */
    fields: Record<string, ListingField[]>;
    summary: { same: number; different: number };
}

/** "?listing=…&platform=…" to keep on links and saves (empty without a listing) */
export function listingQuery(context: ListingContext | null | undefined): string {
    return context ? `?listing=${context.listing.id}&platform=${context.listing.platform}` : '';
}

export function ListingContextBanner({ context, exitHref }: { context: ListingContext; exitHref: string }) {
    const { t } = useTranslation('catalog');
    const l = context.listing;
    const { different, same } = context.summary;
    return (
        <MessageStrip design={different > 0 ? 'Critical' : 'Information'} hideCloseButton className={styles.banner}>
            <div className={styles.bannerBody}>
                <strong>{t('listingContext.title', { platform: l.platform_label, shop: l.shop ?? '-' })}</strong>
                <span>
                    {t('listingContext.ids', { item: l.item_id, variant: l.variant_id || '-', sku: l.seller_sku ?? '-' })}
                    {l.pack_quantity && l.pack_quantity > 1 ? ` · ${t('listingContext.pack', { count: l.pack_quantity })}` : ''}
                </span>
                <span>
                    {different > 0 ? t('listingContext.different', { count: different }) : t('listingContext.allSame', { count: same })}
                    {' · '}
                    {context.synced_at ? t('listingContext.syncedAt', { at: formatDateTime(context.synced_at) }) : t('listingContext.neverSynced')}
                    {!context.detail_fetched && ` · ${t('listingContext.noDetail')}`}
                </span>
                <span className={styles.bannerLinks}>
                    {l.url && (
                        <a href={l.url} target="_blank" rel="noreferrer">
                            {t('listingContext.openStore')}
                        </a>
                    )}
                    <a href={exitHref}>{t('listingContext.exit')}</a>
                </span>
            </div>
        </MessageStrip>
    );
}

/** under a field: what the platform has for it now, and whether PIM matches */
export function MarketplaceValue({ fields, platformLabel }: { fields?: ListingField[]; platformLabel: string }) {
    const { t } = useTranslation('catalog');
    if (!fields || fields.length === 0) return null;
    return (
        <div className={styles.values}>
            {fields.map((f, i) => (
                <div key={`${f.target}-${i}`} className={`${styles.value} ${styles[`state_${f.state}`] ?? ''}`}>
                    <span className={styles.valueHead}>
                        <span className={styles.valueLabel}>{t('listingContext.onStore', { platform: platformLabel, field: f.label })}</span>
                        <StateTag state={f.state} />
                    </span>
                    {f.platform?.images ? (
                        <span className={styles.images}>
                            {f.platform.images.slice(0, 8).map((src) => (
                                <a key={src} href={src} target="_blank" rel="noreferrer">
                                    <img src={src} alt="" loading="lazy" />
                                </a>
                            ))}
                            {f.platform.images.length > 8 && <span className={styles.more}>{`+${f.platform.images.length - 8}`}</span>}
                        </span>
                    ) : f.platform?.text ? (
                        <span className={styles.text}>{f.platform.text}</span>
                    ) : (
                        <span className={styles.none}>{t('listingContext.none')}</span>
                    )}
                </div>
            ))}
        </div>
    );
}

function StateTag({ state }: { state: ListingFieldState }) {
    const { t } = useTranslation('catalog');
    switch (state) {
        case 'same':
            return (
                <ObjectStatus state="Positive" showDefaultIcon>
                    {t('listingContext.state_same')}
                </ObjectStatus>
            );
        case 'different':
            return (
                <ObjectStatus state="Critical" showDefaultIcon>
                    {t('listingContext.state_different')}
                </ObjectStatus>
            );
        case 'no_pim':
            return <ObjectStatus state="Negative">{t('listingContext.state_no_pim')}</ObjectStatus>;
        case 'no_platform':
            return <ObjectStatus state="None">{t('listingContext.state_no_platform')}</ObjectStatus>;
        default:
            return <ObjectStatus state="Information">{t('listingContext.state_info')}</ObjectStatus>;
    }
}
