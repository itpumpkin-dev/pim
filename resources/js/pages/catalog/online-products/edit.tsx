import { FioriFormGroup, FioriMessageStrip, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import RichTextEditor from '@/components/rich-text-editor';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-down.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import { Button, Icon, Input, Label, ObjectStatus, Option, Select, Switch, Tab, TabContainer, Tag, Text, Title } from '@ui5/webcomponents-react';
import { type FormEvent, type ReactNode, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { PlatformBadge } from '../marketplace/listing-sync-ui';
import styles from '../products/edit.module.css';
import { ImageEditor } from './image-editor';
import pimStyles from './online-product.module.css';
import { PimSourceLegend, PimSourceTags } from './pim-source';
import { currentValue, decodeImages, type ExtraField, extraText, NUMBER_FIELDS, type OnlineProductProps, sameValue } from './types';

const PRICE_FIELDS = ['price', 'special_price'];
/** the scroll-spy offset: the sticky group tab bar's height */
const GROUP_SCROLL_MARGIN = 64;

/**
 * มาสเตอร์สินค้าออนไลน์ — แก้ไขสินค้าบนหน้าร้าน (OnlineProductController::edit): the PIM product edit
 * page's layout (products/edit.tsx: tab bar, toolbar, group tabs, group cards, sidebar) for the
 * fields the store has. Saving keeps a draft (OnlineProductFields::saveDraft() — only what differs
 * from the store); nothing is sent to the platform from here. Stock is not edited here.
 */
export default function OnlineProductEdit(props: OnlineProductProps) {
    const { listing, detail, store, attributes, itemLevel, maxImages, extraFields, pimSources, pimNotSent, pimProduct } = props;
    const { t } = useTranslation('catalog');
    const base = `/catalog/online-products/${listing.id}`;
    const keys = ['name', 'description', 'images', ...NUMBER_FIELDS, ...attributes.map((a) => a.key), ...extraFields.map((f) => f.key)];
    const initial = Object.fromEntries(keys.map((k) => [k, currentValue(props, k) ?? '']));
    // HTML fields are compared as they read: the editor reformats the HTML it is given (wraps plain
    // text in <p>, rewrites empty lines), which is no edit
    const htmlKeys = new Set(['description', ...extraFields.filter((f) => f.type === 'html').map((f) => f.key)]);
    const same = (key: string, a: string, b: string) => sameValue(htmlKeys.has(key), a, b);
    const { data, setData, transform, put, processing, errors } = useForm<{ values: Record<string, string> }>({ values: initial });
    // only the fields edited here
    transform((d) => ({ values: Object.fromEntries(Object.entries(d.values).filter(([k, v]) => !same(k, v, initial[k] ?? ''))) }));
    const dirty = keys.some((k) => !same(k, data.values[k] ?? '', initial[k] ?? ''));

    const [collapsed, setCollapsed] = useState<Record<string, boolean>>({});
    const [groupTab, setGroupTab] = useState(0);
    const scrollBodyRef = useRef<HTMLDivElement>(null);
    const groupRefs = useRef<(HTMLDivElement | null)[]>([]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('onlineProduct.breadcrumb'), href: '#' },
        { title: listing.seller_sku ?? listing.item_id, href: base },
        { title: t('editAction'), href: '#' },
    ];
    // from the latest state, not this render's: an image upload ends after other edits
    const set = (key: string, value: string) => setData((prev) => ({ ...prev, values: { ...prev.values, [key]: value } }));
    const error = (key: string) => (errors as Record<string, string | undefined>)[`values.${key}`];
    const shared = (detail?.variants.length ?? 0) > 1;
    const changed = (key: string) => !same(key, data.values[key] ?? '', store[key] ?? '');

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        put(base, { preserveScroll: true });
    };

    // a field the way the PIM edit page draws one: label (+ chips) above, the control, then what the store has
    const fieldHeader = (key: string, label: string) => (
        <div className={styles.fieldHeader}>
            <span className={styles.fieldLabelText}>{label}</span>
            {itemLevel.includes(key) && shared && (
                <Tag design="Information" hideStateIcon>
                    {t('onlineProduct.allVariants')}
                </Tag>
            )}
            {changed(key) && (
                <Tag design="Critical" hideStateIcon>
                    {t('onlineProduct.draftTag')}
                </Tag>
            )}
            <PimSourceTags
                source={pimSources[key]}
                platform={listing.platform}
                fieldKey={key}
                label={label}
                hasProduct={!!pimProduct}
                notSent={pimNotSent[key]}
            />
        </div>
    );
    // PIM's value under the control, with a button putting it in, when it isn't what the field has
    const pimNote = (key: string) => {
        const source = pimSources[key];
        if (!source || source.value === null || same(key, source.value, data.values[key] ?? '')) return null;
        return (
            <div className={styles.caption} style={{ display: 'flex', alignItems: 'center', gap: '0.5rem', flexWrap: 'wrap' }}>
                {!htmlKeys.has(key) && key !== 'images' && (
                    <span className={pimStyles.pimValue}>{t('onlineProduct.pimValue', { value: source.value })}</span>
                )}
                <Button design="Transparent" onClick={() => set(key, source.value ?? '')}>
                    {t('onlineProduct.pimUse')}
                </Button>
            </div>
        );
    };
    const storeNote = (key: string) =>
        changed(key) ? <div className={styles.caption}>{t('onlineProduct.storeHas', { value: store[key] ?? t('onlineProduct.empty') })}</div> : null;
    const errorNote = (key: string) => (error(key) ? <div className={styles.errorText}>{error(key)}</div> : null);

    const field = (key: string, label: string) => (
        <div key={key}>
            {fieldHeader(key, label)}
            <Input
                style={{ width: '100%' }}
                type={(NUMBER_FIELDS as readonly string[]).includes(key) ? 'Number' : 'Text'}
                value={data.values[key] ?? ''}
                valueState={ui5ValueState(valueStateOf(error(key)))}
                icon={PRICE_FIELDS.includes(key) ? <span className={styles.currencyAdornment}>฿</span> : undefined}
                placeholder={t('enterFieldPlaceholder', { label: label.toLowerCase() })}
                accessibleName={label}
                onInput={(e) => set(key, e.target.value)}
            />
            {pimNote(key)}
            {storeNote(key)}
            {errorNote(key)}
        </div>
    );
    const readOnly = (label: string, value: string, note?: string) => (
        <div>
            <Label showColon={false} className={styles.fieldLabel}>
                {label}
            </Label>
            <Input style={{ width: '100%' }} value={value} disabled />
            {note && <div className={styles.caption}>{note}</div>}
        </div>
    );

    // an extra field of the platform (OnlineProductExtras), by its type
    const extraField = (f: ExtraField) => {
        const value = data.values[f.key] ?? '';
        const note = changed(f.key) ? (
            <div className={styles.caption}>
                {t('onlineProduct.storeHas', {
                    value:
                        f.type === 'html'
                            ? t('onlineProduct.htmlValue')
                            : (extraText(f, store[f.key] ?? null, t('onlineProduct.yes'), t('onlineProduct.no')) ?? t('onlineProduct.empty')),
                })}
            </div>
        ) : null;
        let control: ReactNode;
        if (f.type === 'html') {
            control = <RichTextEditor value={value} onChange={(v) => set(f.key, v)} />;
        } else if (f.type === 'boolean') {
            control = <Switch checked={value === '1'} accessibleName={f.label} onChange={(e) => set(f.key, e.target.checked ? '1' : '0')} />;
        } else if (f.type === 'select') {
            control = (
                <Select
                    style={{ width: '100%' }}
                    value={value}
                    accessibleName={f.label}
                    onChange={(e) => set(f.key, e.detail.selectedOption.value ?? '')}
                >
                    {value === '' && <Option value="">-</Option>}
                    {Object.entries(f.options ?? {}).map(([v, label]) => (
                        <Option key={v} value={v}>
                            {label}
                        </Option>
                    ))}
                </Select>
            );
        } else {
            control = (
                <Input
                    style={{ width: '100%' }}
                    type="Number"
                    value={value}
                    valueState={ui5ValueState(valueStateOf(error(f.key)))}
                    accessibleName={f.label}
                    onInput={(e) => set(f.key, e.target.value)}
                />
            );
        }
        return (
            <div key={f.key}>
                {fieldHeader(f.key, f.label)}
                {control}
                {pimNote(f.key)}
                {note}
                {errorNote(f.key)}
            </div>
        );
    };

    const groups: { id: string; title: string; body: ReactNode }[] = [
        {
            id: 'general',
            title: t('onlineProduct.sectionGeneral'),
            body: (
                <>
                    <PimSourceLegend />
                    {readOnly(t('onlineProduct.sellerSku'), listing.seller_sku ?? '')}
                    {field('name', t('onlineProduct.name'))}
                    <div>
                        {fieldHeader('description', t('onlineProduct.description'))}
                        <RichTextEditor value={data.values.description ?? ''} onChange={(v) => set('description', v)} />
                        {pimNote('description')}
                        {errorNote('description')}
                    </div>
                </>
            ),
        },
        {
            id: 'images',
            title: t('onlineProduct.images'),
            body: (
                <div>
                    {fieldHeader('images', t('onlineProduct.images'))}
                    <ImageEditor
                        images={decodeImages(data.values.images)}
                        onChange={(update) =>
                            setData((prev) => {
                                const list = update(decodeImages(prev.values.images));
                                return { ...prev, values: { ...prev.values, images: list.length > 0 ? JSON.stringify(list) : '' } };
                            })
                        }
                        max={maxImages}
                        uploadUrl={`${base}/images`}
                    />
                    {pimNote('images')}
                    {changed('images') && (
                        <div className={styles.caption}>{t('onlineProduct.imagesStoreHas', { count: decodeImages(store.images).length })}</div>
                    )}
                    {errorNote('images')}
                </div>
            ),
        },
        ...(extraFields.length > 0
            ? [
                  {
                      id: 'extra',
                      title: t('onlineProduct.sectionExtraEdit', { platform: listing.platform_label }),
                      body: <>{extraFields.map(extraField)}</>,
                  },
              ]
            : []),
        {
            id: 'price',
            title: t('onlineProduct.sectionPrice'),
            body: (
                <>
                    {field('price', t('onlineProduct.price'))}
                    {field('special_price', t('onlineProduct.specialPrice'))}
                    {readOnly(t('onlineProduct.stock'), String(listing.quantity ?? ''), t('onlineProduct.stockNote'))}
                    {field('weight', t('onlineProduct.weight'))}
                    {field('length', t('onlineProduct.length'))}
                    {field('width', t('onlineProduct.width'))}
                    {field('height', t('onlineProduct.height'))}
                </>
            ),
        },
        {
            id: 'attributes',
            title: t('onlineProduct.sectionAttributes'),
            body:
                attributes.length === 0 ? (
                    <div className={styles.emptyText}>{t('onlineProduct.noAttributes')}</div>
                ) : (
                    <>
                        <div className={styles.caption} style={{ marginTop: 0 }}>
                            {t('onlineProduct.attributesNote')}
                        </div>
                        {attributes.map((a) => field(a.key, a.name))}
                    </>
                ),
        },
    ];

    const scrollToGroup = (index: number) => {
        setGroupTab(index);
        groupRefs.current[index]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };
    // scroll-spy: the group tab follows the card at the top of the scroll box
    const onScroll = () => {
        const box = scrollBodyRef.current;
        if (!box) return;
        const top = box.getBoundingClientRect().top + GROUP_SCROLL_MARGIN + 8;
        let current = 0;
        groupRefs.current.forEach((el, i) => {
            if (el && el.getBoundingClientRect().top <= top) current = i;
        });
        if (current !== groupTab) setGroupTab(current);
    };

    const fact = (label: string, value: ReactNode) => (
        <div>
            <Label showColon={false} className={styles.fieldLabel}>
                {label}
            </Label>
            {value}
        </div>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('onlineProduct.editTitle', { sku: listing.seller_sku ?? listing.item_id })} />
            <form
                onSubmit={submit}
                style={{ background: 'var(--sapBackgroundColor)', height: '100%', minHeight: 0, display: 'flex', flexDirection: 'column' }}
            >
                <div className={styles.pagePad} style={{ background: 'var(--sapGroup_ContentBackground)' }}>
                    <TabContainer collapsed contentBackgroundDesign="Transparent" headerBackgroundDesign="Transparent">
                        <Tab text={t('generalTitle')} selected />
                    </TabContainer>
                </div>

                {/* toolbar: back · heading · save draft */}
                <div
                    className={styles.pagePad}
                    style={{
                        paddingTop: '0.75rem',
                        paddingBottom: '0.75rem',
                        background: 'var(--sapGroup_ContentBackground)',
                        borderBottom: '1px solid var(--sapGroup_ContentBorderColor)',
                        marginBottom: '0.25rem',
                    }}
                >
                    <div className={styles.toolbar}>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.5rem' }}>
                            <Button
                                design="Transparent"
                                icon="nav-back"
                                tooltip={t('back')}
                                accessibleName={t('back')}
                                onClick={() => router.visit(base)}
                            />
                            <Title level="H3" size="H4" wrappingType="Normal">
                                {t('onlineProduct.editTitle', { sku: listing.seller_sku ?? listing.item_id })}
                            </Title>
                            <PlatformBadge platform={listing.platform} label={listing.platform_label} />
                        </div>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', flexWrap: 'wrap' }}>
                            <Button onClick={() => router.visit(base)}>{t('onlineProduct.cancel')}</Button>
                            <Button
                                design="Emphasized"
                                disabled={processing || !dirty}
                                loading={processing}
                                loadingDelay={0}
                                onClick={() => submit()}
                            >
                                {processing ? t('onlineProduct.saving') : t('onlineProduct.saveDraft')}
                            </Button>
                        </div>
                    </div>
                </div>

                {/* the only scroll box of the page, as on the PIM edit page */}
                <div ref={scrollBodyRef} onScroll={onScroll} style={{ flex: 1, minHeight: 0, overflowY: 'auto', paddingBottom: '3rem' }}>
                    <div className={styles.pagePad} style={{ marginBottom: '1rem', marginTop: '0.75rem' }}>
                        <FioriMessageStrip severity="information">{t('onlineProduct.editNote')}</FioriMessageStrip>
                    </div>
                    {Object.keys(errors).length > 0 && (
                        <div className={styles.pagePad} style={{ marginBottom: '1.5rem' }}>
                            <FioriMessageStrip severity="error">
                                <div style={{ fontWeight: 700 }}>{t('correctErrorsBeforeSaving')}</div>
                                {Object.entries(errors).map(([key, message]) => (
                                    <div key={key}>{message}</div>
                                ))}
                            </FioriMessageStrip>
                        </div>
                    )}

                    <div className={styles.pagePad}>
                        <div
                            style={{
                                marginBottom: '0.5rem',
                                background: 'var(--sapGroup_ContentBackground)',
                                border: '1px solid var(--sapGroup_ContentBorderColor)',
                                position: 'sticky',
                                top: 0,
                                zIndex: 1,
                            }}
                        >
                            <TabContainer
                                collapsed
                                contentBackgroundDesign="Transparent"
                                headerBackgroundDesign="Transparent"
                                style={{ padding: '0 1rem' }}
                                onTabSelect={(e) => scrollToGroup(e.detail.tabIndex)}
                            >
                                {groups.map((g, i) => (
                                    <Tab key={g.id} text={g.title} selected={groupTab === i} />
                                ))}
                            </TabContainer>
                        </div>

                        <div className={styles.mainGrid}>
                            {/* group cards */}
                            <div style={{ display: 'flex', flexDirection: 'column', gap: '1.5rem', minWidth: 0 }}>
                                {groups.map((g, i) => (
                                    <div
                                        key={g.id}
                                        ref={(el: HTMLDivElement | null) => {
                                            groupRefs.current[i] = el;
                                        }}
                                        className={styles.card}
                                        style={{ scrollMarginTop: `${GROUP_SCROLL_MARGIN}px` }}
                                    >
                                        <div
                                            onClick={() => setCollapsed((c) => ({ ...c, [g.id]: !c[g.id] }))}
                                            style={{
                                                display: 'flex',
                                                alignItems: 'center',
                                                gap: '0.25rem',
                                                marginBottom: collapsed[g.id] ? 0 : '1.25rem',
                                                cursor: 'pointer',
                                                userSelect: 'none',
                                            }}
                                        >
                                            <Icon
                                                name={collapsed[g.id] ? 'slim-arrow-right' : 'slim-arrow-down'}
                                                style={{ padding: '0.25rem', color: 'var(--sapContent_IconColor)' }}
                                            />
                                            <Title level="H4" size="H5" wrappingType="Normal">
                                                {g.title}
                                            </Title>
                                        </div>
                                        {!collapsed[g.id] && <div style={{ display: 'flex', flexDirection: 'column', gap: '1.25rem' }}>{g.body}</div>}
                                    </div>
                                ))}
                            </div>

                            {/* sidebar: the listing on its store (read-only) */}
                            <div style={{ minWidth: 0 }}>
                                <div style={{ display: 'flex', flexDirection: 'column', gap: '1.5rem' }}>
                                    <FioriFormGroup title={t('onlineProduct.storeInfo')}>
                                        {fact(
                                            t('onlineProduct.platform'),
                                            <PlatformBadge platform={listing.platform} label={listing.platform_label} />,
                                        )}
                                        {fact(t('onlineProduct.shop'), <Text>{listing.shop ?? '-'}</Text>)}
                                        {fact('Item ID', <Text>{listing.item_id}</Text>)}
                                        {listing.variant_id && fact(t('onlineProduct.variantId'), <Text>{listing.variant_id}</Text>)}
                                        {fact(
                                            t('onlineProduct.status'),
                                            <ObjectStatus state={listing.is_active ? 'Positive' : 'Negative'} showDefaultIcon>
                                                {listing.status ?? '-'}
                                            </ObjectStatus>,
                                        )}
                                        {fact(t('onlineProduct.brand'), <Text>{detail?.brand ?? '-'}</Text>)}
                                        {fact(t('onlineProduct.category'), <Text>{detail?.category ?? '-'}</Text>)}
                                        {fact(
                                            t('onlineProduct.syncedAt'),
                                            <Text>{detail?.fetched_at ? formatDateTime(detail.fetched_at) : t('onlineProduct.neverFetched')}</Text>,
                                        )}
                                        {fact(
                                            t('onlineProduct.source'),
                                            <Tag design={listing.managed_on_store ? 'Critical' : 'Information'} hideStateIcon>
                                                {listing.managed_on_store ? t('onlineProduct.managedOnStore') : t('onlineProduct.managedByPim')}
                                            </Tag>,
                                        )}
                                    </FioriFormGroup>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>
        </AppLayout>
    );
}
