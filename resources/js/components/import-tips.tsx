import { Link, Title } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

/**
 * "เคล็ดลับ" beside the product import wizard (like Shopee's mass upload page): how a product file
 * is filled in, and the pages listing the codes it takes — opened in a new tab so the wizard keeps
 * its choices.
 */
export function ImportTips({ className }: { className?: string }) {
    const { t } = useTranslation('import_export');
    const links = [
        { key: 'Categories', href: '/import-export/imports/reference/categories' },
        { key: 'Brands', href: '/import-export/imports/reference/brands' },
        { key: 'Options', href: '/import-export/imports/reference/options' },
    ];

    return (
        <aside className={className} aria-label={t('tipsTitle')}>
            <Title level="H4" size="H4" wrappingType="Normal">
                {t('tipsTitle')}
            </Title>
            <hr style={{ border: 0, borderTop: '1px solid var(--sapGroup_ContentBorderColor)', margin: '0.75rem 0 1rem' }} />

            <section style={{ marginBottom: '1.25rem' }}>
                <Title level="H5" size="H6" wrappingType="Normal">
                    {t('tipsHowTitle')}
                </Title>
                <ol style={{ margin: '0.5rem 0 0', paddingInlineStart: '1.25rem', color: 'var(--sapContent_LabelColor)', lineHeight: 1.6 }}>
                    {['tipsHow1', 'tipsHow2', 'tipsHow3', 'tipsHow4', 'tipsHow5'].map((key) => (
                        <li key={key}>{t(key)}</li>
                    ))}
                </ol>
            </section>

            {links.map((link) => (
                <section key={link.key} style={{ marginBottom: '1.25rem' }}>
                    <Title level="H5" size="H6" wrappingType="Normal">
                        {t(`tips${link.key}Title`)}
                    </Title>
                    <div style={{ marginTop: '0.375rem', color: 'var(--sapContent_LabelColor)' }}>
                        {t(`tips${link.key}Text`)}{' '}
                        <Link href={link.href} target="_blank">
                            {t('tipsSeeMore')}
                        </Link>
                    </div>
                </section>
            ))}
        </aside>
    );
}
