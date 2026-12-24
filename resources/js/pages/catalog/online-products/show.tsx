import avatarStyles from '@/components/avatar.module.css';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { FioriResponsiveColumn, FioriResponsiveTable } from '@/components/fiori-responsive-table';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/locked.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/popup-window.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import '@ui5/webcomponents-icons/dist/unlocked.js';
import {
    Avatar,
    Button,
    Form,
    FormItem,
    Label,
    MessageStrip,
    ObjectPage,
    ObjectPageHeader,
    ObjectPageSection,
    ObjectPageTitle,
    ObjectStatus,
    Tag,
    Text,
    Title,
    Toolbar,
    ToolbarButton,
} from '@ui5/webcomponents-react';
import { type ReactNode, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { PlatformBadge } from '../marketplace/listing-sync-ui';
import styles from './online-product.module.css';
import { PimSourceLegend, PimSourceTags } from './pim-source';
import { currentValue, decodeImages, extraText, type OnlineProductProps } from './types';

const FORM_LAYOUT = 'S1 M2 L2 XL3';
const WIDE_FORM_LAYOUT = 'S1 M1 L1 XL1';
const FORM_LABEL_SPAN = 'S12 M12 L12 XL12';

function HeaderFact({ label, children }: { label: ReactNode; children: ReactNode }) {
    return (
        <div className={styles.headerFact}>
            <Label showColon>{label}</Label>
            <div>{children}</div>
        </div>
    );
}

function DisplayItem({ label, children }: { label: string; children: ReactNode }) {
    return <FormItem labelContent={<Label showColon>{label}</Label>}>{children}</FormItem>;
}

/** the platform's own HTML, in a sandbox (no scripts, no same-origin) */
export function StoreHtml({ html }: { html: string }) {
    return <iframe className={styles.description} sandbox="" srcDoc={html} title="description" />;
}

/**
 * มาสเตอร์สินค้าออนไลน์ — ดูสินค้าบนหน้าร้าน (OnlineProductController::show): the PIM product page's
 * Object Page, for a marketplace listing as its store has it, with the draft not sent yet over it.
 */
export default function OnlineProductShow(props: OnlineProductProps) {
    const { listing, detail, store, attributes, itemLevel, draft, pimProduct, pimSources, pimNotSent, can, extraFields, extraSections, raw } = props;
    const { t } = useTranslation('catalog');
    const [confirm, setConfirm] = useState<'discard' | 'handBack' | null>(null);
    const [busy, setBusy] = useState(false);
    const base = `/catalog/online-products/${listing.id}`;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('onlineProduct.breadcrumb'), href: '#' },
        { title: listing.seller_sku ?? listing.item_id, href: base },
    ];
    const name = currentValue(props, 'name') ?? listing.seller_sku ?? listing.item_id;
    const headerImage = listing.image_url ?? detail?.images[0] ?? null;
    const drafted = (key: string) => !!draft && key in draft.values;
    // the draft's images, else the store's
    const images = decodeImages(currentValue(props, 'images'));

    // where the field comes from in PIM: its tags, and PIM's value when the store's isn't it
    const pimSource = (key: string) => {
        const source = pimSources[key];
        if (source === undefined && !pimNotSent[key]) return null;
        return (
            <>
                <PimSourceTags
                    source={source}
                    platform={listing.platform}
                    fieldKey={key}
                    label={attributes.find((a) => a.key === key)?.name ?? key}
                    hasProduct={!!pimProduct}
                    notSent={pimNotSent[key]}
                />
                {source?.differs && source.value !== null && (
                    <span className={styles.pimValue}>{t('onlineProduct.pimValue', { value: source.value })}</span>
                )}
            </>
        );
    };

    // a field: the draft's value with what the store has under it, else the store's — and its PIM source
    const value = (
        key: string,
        render: (v: string) => ReactNode = (v) => <Text className={styles.value}>{v}</Text>,
        storeText: (v: string | null) => string | null = (v) => v,
    ) => {
        const shown = currentValue(props, key);
        const body = shown === null || shown === '' ? <span className={styles.muted}>{t('onlineProduct.empty')}</span> : render(shown);
        const source = pimSource(key);
        if (!drafted(key)) {
            return source ? (
                <div className={styles.drafted}>
                    {body}
                    {source}
                </div>
            ) : (
                body
            );
        }
        return (
            <div className={styles.drafted}>
                <span style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                    {body}
                    <Tag design={draft?.conflicts.includes(key) ? 'Negative' : 'Critical'} hideStateIcon size="S">
                        {draft?.conflicts.includes(key) ? t('onlineProduct.draftConflict') : t('onlineProduct.draftTag')}
                    </Tag>
                </span>
                <span className={styles.storeWas}>
                    {t('onlineProduct.storeHas', { value: storeText(store[key] ?? null) ?? t('onlineProduct.empty') })}
                </span>
                {source}
            </div>
        );
    };
    const itemNote = (key: string) => (itemLevel.includes(key) && (detail?.variants.length ?? 0) > 1 ? ` (${t('onlineProduct.allVariants')})` : '');

    const run = (action: () => void) => {
        setBusy(true);
        action();
    };
    const done = { preserveScroll: true, onFinish: () => (setBusy(false), setConfirm(null)) };

    const variantColumns: FioriResponsiveColumn<NonNullable<OnlineProductProps['detail']>['variants'][number]>[] = [
        {
            key: 'sku',
            header: t('onlineProduct.sellerSku'),
            priority: 'always',
            render: (v) => (
                <span style={{ fontWeight: v.variant_id === listing.variant_id ? 700 : 400 }}>
                    {v.seller_sku ?? '-'}
                    {v.variant_id === listing.variant_id ? ` · ${t('onlineProduct.thisOne')}` : ''}
                </span>
            ),
        },
        { key: 'id', header: t('onlineProduct.variantId'), priority: 'high', render: (v) => v.variant_id || '-' },
        {
            key: 'options',
            header: t('onlineProduct.options'),
            priority: 'high',
            render: (v) =>
                Object.entries(v.options)
                    .map(([k, o]) => `${k}: ${o}`)
                    .join(', ') ||
                v.name ||
                '-',
        },
        { key: 'price', header: t('onlineProduct.price'), priority: 'always', align: 'right', render: (v) => (v.price ?? '-').toString() },
        {
            key: 'special',
            header: t('onlineProduct.specialPrice'),
            priority: 'medium',
            align: 'right',
            render: (v) => (v.special_price ?? '-').toString(),
        },
        { key: 'qty', header: t('onlineProduct.stock'), priority: 'medium', align: 'right', render: (v) => (v.quantity ?? '-').toString() },
        { key: 'status', header: t('onlineProduct.status'), priority: 'medium', render: (v) => v.status ?? '-' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('onlineProduct.viewTitle', { sku: listing.seller_sku ?? listing.item_id })} />
            <ObjectPage
                className={styles.objectPage}
                image={
                    headerImage ? (
                        <Avatar size="L" shape="Square" className={avatarStyles.bordered}>
                            <img src={headerImage} alt={listing.seller_sku ?? ''} />
                        </Avatar>
                    ) : (
                        <Avatar size="L" shape="Square" icon="product" colorScheme="Placeholder" className={avatarStyles.bordered} />
                    )
                }
                titleArea={
                    <ObjectPageTitle
                        header={
                            <Title level="H2" size="H3" wrappingType="Normal">
                                {name}
                            </Title>
                        }
                        snappedHeader={
                            <Title level="H2" size="H5" wrappingType="Normal">
                                {name}
                            </Title>
                        }
                        subHeader={
                            <Text>
                                {t('onlineProduct.subtitle', {
                                    platform: listing.platform_label,
                                    shop: listing.shop ?? '-',
                                    sku: listing.seller_sku ?? '-',
                                })}
                            </Text>
                        }
                        snappedContent={
                            <ObjectStatus state={listing.is_active ? 'Positive' : 'Negative'} showDefaultIcon>
                                {listing.status ?? (listing.is_active ? 'active' : 'inactive')}
                            </ObjectStatus>
                        }
                        navigationBar={
                            <Toolbar design="Transparent">
                                <ToolbarButton
                                    design="Transparent"
                                    icon="nav-back"
                                    tooltip={t('back')}
                                    accessibleName={t('back')}
                                    onClick={() => window.history.back()}
                                />
                            </Toolbar>
                        }
                        actionsBar={
                            <Toolbar design="Transparent">
                                {can.edit && (
                                    <ToolbarButton
                                        design="Emphasized"
                                        icon="edit"
                                        text={t('editAction')}
                                        onClick={() => router.visit(`${base}/edit`)}
                                    />
                                )}
                                <ToolbarButton
                                    design="Transparent"
                                    icon="refresh"
                                    text={t('onlineProduct.refresh')}
                                    disabled={busy}
                                    onClick={() => run(() => router.post(`${base}/refresh`, {}, done))}
                                />
                                {listing.url && (
                                    <ToolbarButton
                                        design="Transparent"
                                        icon="popup-window"
                                        text={t('onlineProduct.openStore')}
                                        onClick={() => window.open(listing.url ?? '', '_blank', 'noopener,noreferrer')}
                                    />
                                )}
                                {pimProduct && can.openPim && (
                                    <ToolbarButton
                                        design="Transparent"
                                        icon="product"
                                        text={t('onlineProduct.openPim')}
                                        onClick={() => router.visit(`/catalog/products/${pimProduct.id}?listing=${listing.id}`)}
                                    />
                                )}
                                {can.edit && listing.managed_on_store && (
                                    <ToolbarButton
                                        design="Transparent"
                                        icon="unlocked"
                                        text={t('onlineProduct.handBack')}
                                        onClick={() => setConfirm('handBack')}
                                    />
                                )}
                            </Toolbar>
                        }
                    />
                }
                headerArea={
                    <ObjectPageHeader>
                        <div className={styles.headerFacts}>
                            <HeaderFact label={t('onlineProduct.platform')}>
                                <PlatformBadge platform={listing.platform} label={listing.platform_label} />
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.shop')}>
                                <Text>{listing.shop ?? '-'}</Text>
                            </HeaderFact>
                            <HeaderFact label="Item ID">
                                <Text className={styles.mono}>{listing.item_id}</Text>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.variantId')}>
                                <Text className={styles.mono}>{listing.variant_id || '-'}</Text>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.status')}>
                                <ObjectStatus state={listing.is_active ? 'Positive' : 'Negative'} showDefaultIcon>
                                    {listing.status ?? '-'}
                                </ObjectStatus>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.stock')}>
                                <Text>{listing.quantity ?? '-'}</Text>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.brand')}>
                                <Text>{detail?.brand ?? '-'}</Text>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.category')}>
                                <Text>{detail?.category ?? '-'}</Text>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.syncedAt')}>
                                <Text>{detail?.fetched_at ? formatDateTime(detail.fetched_at) : t('onlineProduct.neverFetched')}</Text>
                            </HeaderFact>
                            <HeaderFact label={t('onlineProduct.source')}>
                                {listing.managed_on_store ? (
                                    <Tag design="Critical" hideStateIcon>
                                        {t('onlineProduct.managedOnStore')}
                                    </Tag>
                                ) : (
                                    <Tag design="Information" hideStateIcon>
                                        {t('onlineProduct.managedByPim')}
                                    </Tag>
                                )}
                            </HeaderFact>
                        </div>
                    </ObjectPageHeader>
                }
            >
                <ObjectPageSection id="general" titleText={t('onlineProduct.sectionGeneral')}>
                    <PimSourceLegend />
                    {detail?.fetch_error && (
                        <MessageStrip design="Negative" hideCloseButton className={styles.strip}>
                            {t('onlineProduct.fetchError', { error: detail.fetch_error })}
                        </MessageStrip>
                    )}
                    {!detail && (
                        <MessageStrip design="Information" hideCloseButton className={styles.strip}>
                            {t('onlineProduct.noDetail')}
                        </MessageStrip>
                    )}
                    {draft && (
                        <MessageStrip design={draft.conflicts.length > 0 ? 'Negative' : 'Critical'} hideCloseButton className={styles.strip}>
                            <span className={styles.stripBody}>
                                <span>
                                    {t('onlineProduct.draftBanner', {
                                        count: Object.keys(draft.values).length,
                                        by: draft.updated_by ?? '-',
                                        at: draft.updated_at ? formatDateTime(draft.updated_at) : '-',
                                    })}
                                </span>
                                {draft.conflicts.length > 0 && <span>{t('onlineProduct.draftConflicts', { count: draft.conflicts.length })}</span>}
                                <span>{t('onlineProduct.sendLater')}</span>
                                {can.edit && (
                                    <Button design="Transparent" onClick={() => setConfirm('discard')}>
                                        {t('onlineProduct.discard')}
                                    </Button>
                                )}
                            </span>
                        </MessageStrip>
                    )}
                    {listing.managed_on_store && (
                        <MessageStrip design="Information" hideCloseButton className={styles.strip}>
                            {t('onlineProduct.lockedBanner', {
                                by: listing.managed_on_store_by ?? '-',
                                at: listing.managed_on_store_at ? formatDateTime(listing.managed_on_store_at) : '-',
                            })}
                        </MessageStrip>
                    )}
                    <Form layout={WIDE_FORM_LAYOUT} labelSpan={FORM_LABEL_SPAN}>
                        <DisplayItem label={t('onlineProduct.name') + itemNote('name')}>{value('name')}</DisplayItem>
                        <DisplayItem label={t('onlineProduct.description') + itemNote('description')}>
                            {value('description', (v) => (
                                <StoreHtml html={v} />
                            ))}
                        </DisplayItem>
                    </Form>
                </ObjectPageSection>

                <ObjectPageSection id="price" titleText={t('onlineProduct.sectionPrice')}>
                    <Form layout={FORM_LAYOUT} labelSpan={FORM_LABEL_SPAN}>
                        <DisplayItem label={t('onlineProduct.price')}>
                            {value('price', (v) => (
                                <Text>{`฿ ${v}`}</Text>
                            ))}
                        </DisplayItem>
                        <DisplayItem label={t('onlineProduct.specialPrice')}>
                            {value('special_price', (v) => (
                                <Text>{`฿ ${v}`}</Text>
                            ))}
                        </DisplayItem>
                        <DisplayItem label={t('onlineProduct.stock')}>
                            <Text>{listing.quantity ?? '-'}</Text>
                            <Text className={styles.storeWas}>{t('onlineProduct.stockNote')}</Text>
                        </DisplayItem>
                        <DisplayItem label={t('onlineProduct.weight') + itemNote('weight')}>{value('weight')}</DisplayItem>
                        <DisplayItem label={t('onlineProduct.length') + itemNote('length')}>{value('length')}</DisplayItem>
                        <DisplayItem label={t('onlineProduct.width') + itemNote('width')}>{value('width')}</DisplayItem>
                        <DisplayItem label={t('onlineProduct.height') + itemNote('height')}>{value('height')}</DisplayItem>
                    </Form>
                </ObjectPageSection>

                <ObjectPageSection id="media" titleText={t('onlineProduct.sectionMedia')}>
                    <Form layout={WIDE_FORM_LAYOUT} labelSpan={FORM_LABEL_SPAN}>
                        <DisplayItem label={t('onlineProduct.images') + itemNote('images')}>
                            {pimSource('images')}
                            {images.length > 0 ? (
                                <div className={styles.drafted}>
                                    <div className={styles.gallery}>
                                        {images.map((src, i) => (
                                            <a
                                                key={src}
                                                href={src}
                                                target="_blank"
                                                rel="noreferrer"
                                                title={i === 0 ? t('onlineProduct.mainImage') : undefined}
                                            >
                                                <img src={src} alt="" loading="lazy" />
                                            </a>
                                        ))}
                                    </div>
                                    {drafted('images') && (
                                        <span style={{ display: 'flex', gap: '0.5rem', alignItems: 'center' }}>
                                            <Tag design={draft?.conflicts.includes('images') ? 'Negative' : 'Critical'} hideStateIcon size="S">
                                                {draft?.conflicts.includes('images') ? t('onlineProduct.draftConflict') : t('onlineProduct.draftTag')}
                                            </Tag>
                                            <span className={styles.storeWas}>
                                                {t('onlineProduct.imagesStoreHas', { count: decodeImages(store.images).length })}
                                            </span>
                                        </span>
                                    )}
                                </div>
                            ) : (
                                <span className={styles.muted}>{t('onlineProduct.empty')}</span>
                            )}
                        </DisplayItem>
                        <DisplayItem label={t('onlineProduct.video')}>
                            {detail?.video_url ? (
                                <a href={detail.video_url} target="_blank" rel="noreferrer">
                                    {detail.video_url}
                                </a>
                            ) : (
                                <span className={styles.muted}>{t('onlineProduct.empty')}</span>
                            )}
                        </DisplayItem>
                    </Form>
                </ObjectPageSection>

                <ObjectPageSection id="attributes" titleText={t('onlineProduct.sectionAttributes')}>
                    {attributes.length === 0 ? (
                        <span className={styles.muted}>{t('onlineProduct.noAttributes')}</span>
                    ) : (
                        <Form layout={FORM_LAYOUT} labelSpan={FORM_LABEL_SPAN}>
                            {attributes.map((a) => (
                                <DisplayItem key={a.key} label={a.name}>
                                    {value(a.key)}
                                </DisplayItem>
                            ))}
                        </Form>
                    )}
                </ObjectPageSection>

                {extraFields.length > 0 && (
                    <ObjectPageSection id="extra" titleText={t('onlineProduct.sectionExtraEdit', { platform: listing.platform_label })}>
                        <Form layout={WIDE_FORM_LAYOUT} labelSpan={FORM_LABEL_SPAN}>
                            {extraFields.map((f) => {
                                const text = (v: string | null) =>
                                    f.type === 'html' && v
                                        ? t('onlineProduct.htmlValue')
                                        : extraText(f, v, t('onlineProduct.yes'), t('onlineProduct.no'));
                                return (
                                    <DisplayItem key={f.key} label={f.label + itemNote(f.key)}>
                                        {value(
                                            f.key,
                                            (v) => (f.type === 'html' ? <StoreHtml html={v} /> : <Text className={styles.value}>{text(v)}</Text>),
                                            text,
                                        )}
                                    </DisplayItem>
                                );
                            })}
                        </Form>
                    </ObjectPageSection>
                )}

                <ObjectPageSection id="variants" titleText={t('onlineProduct.sectionVariants')}>
                    {detail && detail.variants.length > 0 ? (
                        <FioriResponsiveTable
                            variant="plain"
                            size="small"
                            columns={variantColumns}
                            rows={detail.variants}
                            getRowKey={(v) => v.variant_id || v.seller_sku || ''}
                        />
                    ) : (
                        <span className={styles.muted}>{t('onlineProduct.empty')}</span>
                    )}
                </ObjectPageSection>

                <ObjectPageSection id="more" titleText={t('onlineProduct.sectionMore', { platform: listing.platform_label })}>
                    {extraSections.length === 0 ? (
                        <span className={styles.muted}>{t('onlineProduct.noMore')}</span>
                    ) : (
                        <div className={styles.moreSections}>
                            {extraSections.map((section) => (
                                <Form key={section.title} headerText={section.title} layout={FORM_LAYOUT} labelSpan={FORM_LABEL_SPAN}>
                                    {section.rows.map((row) => (
                                        <DisplayItem key={row.label} label={row.label}>
                                            {/^https?:\/\/\S+$/.test(row.value) ? (
                                                <a href={row.value} target="_blank" rel="noreferrer" className={styles.value}>
                                                    {row.value}
                                                </a>
                                            ) : (
                                                <Text className={styles.value}>{row.value}</Text>
                                            )}
                                        </DisplayItem>
                                    ))}
                                </Form>
                            ))}
                        </div>
                    )}
                    {raw !== null && raw !== undefined && (
                        <details className={styles.raw}>
                            <summary>{t('onlineProduct.rawJson')}</summary>
                            <pre>{JSON.stringify(raw, null, 2)}</pre>
                        </details>
                    )}
                </ObjectPageSection>
            </ObjectPage>

            <FioriMessageBox
                open={confirm !== null}
                title={confirm === 'discard' ? t('onlineProduct.discardTitle') : t('onlineProduct.handBackTitle')}
                severity="warning"
                destructive
                confirmLoading={busy}
                confirmLabel={confirm === 'discard' ? t('onlineProduct.discard') : t('onlineProduct.handBack')}
                onCancel={() => setConfirm(null)}
                onConfirm={() =>
                    run(() => (confirm === 'discard' ? router.delete(`${base}/draft`, done) : router.put(`${base}/manage`, { managed: false }, done)))
                }
            >
                {confirm === 'discard' ? t('onlineProduct.discardBody') : t('onlineProduct.handBackBody')}
            </FioriMessageBox>
        </AppLayout>
    );
}
