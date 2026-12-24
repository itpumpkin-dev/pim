import { Link } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/locked.js';
import { Icon, Tag } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

import { type Platform } from '../marketplace/listing-sync-ui';
import styles from './online-product.module.css';
import { decodeImages, type PimNotSent, type PimSource } from './types';

/** where an unbound field is bound: a platform attribute on ผูกแอตทริบิวต์สินค้า, a main field on the platform's จับคู่เนื้อหา */
function bindUrl(platform: Platform, key: string, label: string): string {
    return key.startsWith('attr:')
        ? `/catalog/marketplace/attribute-binding?search=${encodeURIComponent(label)}&f[platform]=${platform}`
        : `/catalog/marketplace/${platform}/attribute-mapping`;
}

/**
 * A field's PIM source, as one of four tags: PIM: {attribute} (bound by the attribute mapping),
 * PIM (กฎระบบ): … (the push takes it from PIM on its own — the images, …), ยังไม่ผูก PIM with a link
 * to bind it, ไม่ส่งตอนอัปเดต (the push never sends it). After it, when the listing has a PIM
 * product: PIM ยังไม่มีค่า / ค่าไม่ตรงกับ PIM. Nothing for a field none of these is known for.
 */
export function PimSourceTags({
    source,
    platform,
    fieldKey,
    label,
    hasProduct,
    notSent,
}: {
    source: PimSource | null | undefined;
    platform: Platform;
    fieldKey: string;
    label: string;
    hasProduct: boolean;
    /** the push never sends it: no place for it ('field'), or nothing can be bound to it ('unbindable') */
    notSent?: PimNotSent;
}) {
    const { t } = useTranslation('catalog');
    if (notSent) {
        return (
            <span className={styles.pimTags}>
                <Tag
                    design="Neutral"
                    hideStateIcon
                    size="S"
                    title={notSent === 'unbindable' ? t('onlineProduct.pimUnbindableHint') : t('onlineProduct.pimNotSentHint')}
                >
                    {t('onlineProduct.pimNotSent')}
                </Tag>
            </span>
        );
    }
    if (source === undefined) return null;
    if (source === null) {
        return (
            <span className={styles.pimTags}>
                <Tag design="Neutral" hideStateIcon size="S" title={t('onlineProduct.pimNotBoundHint')}>
                    {t('onlineProduct.pimNotBound')}
                </Tag>
                <Link href={bindUrl(platform, fieldKey, label)} className={styles.pimLink}>
                    {t('onlineProduct.pimBind')}
                </Link>
            </span>
        );
    }
    const [first, ...rest] = source.pim;
    const names = source.pim.map((p) => `${p.name} (${p.code})`).join(', ');
    const images = fieldKey === 'images' && source.value !== null ? decodeImages(source.value).length : null;
    return (
        <span className={styles.pimTags}>
            <Tag
                design="Information"
                hideStateIcon
                size="S"
                icon={<Icon name={source.rule ? 'locked' : 'chain-link'} />}
                title={source.rule ? t('onlineProduct.pimRuleHint', { names }) : t('onlineProduct.pimBoundTo', { names })}
            >
                {t(source.rule ? 'onlineProduct.pimRule' : 'onlineProduct.pimFrom', { name: first?.name ?? '' })}
                {rest.length > 0 ? ` +${rest.length}` : ''}
                {images !== null ? ` · ${t('onlineProduct.pimImageCount', { count: images })}` : ''}
            </Tag>
            {hasProduct && source.value === null && (
                <Tag design="Critical" hideStateIcon size="S">
                    {t('onlineProduct.pimEmpty')}
                </Tag>
            )}
            {hasProduct && source.differs && (
                <Tag design="Critical" hideStateIcon size="S">
                    {t('onlineProduct.pimDiffers')}
                </Tag>
            )}
        </span>
    );
}

/** what the four tags mean, in one line above the fields */
export function PimSourceLegend() {
    const { t } = useTranslation('catalog');
    const item = (icon: string | null, design: 'Information' | 'Neutral', tag: string, text: string) => (
        <span className={styles.pimLegendItem}>
            <Tag design={design} hideStateIcon size="S" icon={icon ? <Icon name={icon} /> : undefined}>
                {tag}
            </Tag>
            {text}
        </span>
    );
    return (
        <div className={styles.pimLegend}>
            <span>{t('onlineProduct.pimLegend')}</span>
            {item('chain-link', 'Information', t('onlineProduct.pimLegendBoundTag'), t('onlineProduct.pimLegendBound'))}
            {item('locked', 'Information', t('onlineProduct.pimLegendRuleTag'), t('onlineProduct.pimLegendRule'))}
            {item(null, 'Neutral', t('onlineProduct.pimNotBound'), t('onlineProduct.pimLegendNotBound'))}
            {item(null, 'Neutral', t('onlineProduct.pimNotSent'), t('onlineProduct.pimLegendNotSent'))}
        </div>
    );
}
