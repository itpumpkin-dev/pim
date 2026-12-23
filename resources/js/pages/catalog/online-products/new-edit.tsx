import { FioriFormGroup, FioriMessageStrip, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import RichTextEditor from '@/components/rich-text-editor';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/refresh.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-down.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import {
    Button,
    ComboBox,
    ComboBoxItem,
    Icon,
    Input,
    Label,
    Link,
    MultiComboBox,
    MultiComboBoxItem,
    Option,
    Select,
    Switch,
    Tab,
    TabContainer,
    Tag,
    Text,
    Title,
} from '@ui5/webcomponents-react';
import { useRef, useState, type FormEvent, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { PlatformBadge, type Platform } from '../marketplace/listing-sync-ui';
import styles from '../products/edit.module.css';
import { ImageEditor } from './image-editor';
import { decodeImages, type ExtraField } from './types';

const PRICE_FIELDS = ['price', 'special_price'];
const NUMBER_FIELDS = ['price', 'special_price', 'weight', 'length', 'width', 'height'];
const GROUP_SCROLL_MARGIN = 64;

/** NewOnlineProduct::attributes() — the platform category's attribute */
interface CategoryAttribute {
    key: string;
    id: string;
    name: string;
    mandatory: boolean;
    type: 'text' | 'number' | 'html' | 'date' | 'select' | 'multiselect';
    /** takes values of its own besides the options */
    custom: boolean;
    options: { value: string; label: string }[];
}

interface Props {
    draft: {
        id: number;
        platform: Platform;
        platform_label: string;
        shop: string;
        product: { id: number; sku: string | null; name: string | null };
        category: string | null;
        platform_category: string;
        brand: string | null;
        platform_brand: string | null;
        values: Record<string, string>;
        created_by: string | null;
        created_at: string | null;
        updated_by: string | null;
        updated_at: string | null;
    };
    attributes: CategoryAttribute[];
    attributesSynced: boolean;
    extraFields: ExtraField[];
    maxImages: number;
    can: { openPim: boolean };
}

/** a multi-select's value: a JSON list */
const decodeList = (value: string | undefined): string[] => {
    if (!value) return [];
    try {
        const list: unknown = JSON.parse(value);
        return Array.isArray(list) ? list.map(String) : [value];
    } catch {
        return [value];
    }
};

/**
 * มาสเตอร์สินค้าออนไลน์ — สร้างสินค้าใหม่บนหน้าร้าน (OnlineProductCreateController::edit): the draft of a
 * product not on the shop yet, in the PIM product edit page's layout (as online-products/edit.tsx):
 * its fields, the platform's extra fields and every attribute of the platform category with its
 * options. Saving keeps the draft; nothing is sent to the platform from here.
 */
export default function OnlineProductNewEdit({ draft, attributes, attributesSynced, extraFields, maxImages, can }: Props) {
    const { t } = useTranslation('catalog');
    const base = `/catalog/online-products/new/${draft.id}`;
    const initial = draft.values ?? {};
    const { data, setData, transform, put, processing, errors } = useForm<{ values: Record<string, string> }>({ values: { ...initial } });
    const keys = Array.from(new Set([...Object.keys(initial), ...Object.keys(data.values)]));
    // only what changed here (the editor reformats HTML it was given)
    transform((d) => ({
        values: Object.fromEntries(keys.filter((k) => (d.values[k] ?? '') !== (initial[k] ?? '')).map((k) => [k, d.values[k] ?? ''])),
    }));
    const dirty = keys.some((k) => (data.values[k] ?? '') !== (initial[k] ?? ''));

    const [collapsed, setCollapsed] = useState<Record<string, boolean>>({});
    const [groupTab, setGroupTab] = useState(0);
    const [discardOpen, setDiscardOpen] = useState(false);
    const [refreshing, setRefreshing] = useState(false);
    const scrollBodyRef = useRef<HTMLDivElement>(null);
    const groupRefs = useRef<(HTMLDivElement | null)[]>([]);

    const title = t('onlineProduct.new.editTitle', { sku: draft.product.sku ?? '' });
    const breadcrumbs: BreadcrumbItem[] = [
        { title: t('onlineProduct.breadcrumb'), href: '#' },
        { title: t('onlineProduct.new.breadcrumb'), href: '#' },
        { title: draft.product.sku ?? String(draft.id), href: `${base}/edit` },
    ];
    const set = (key: string, value: string) => setData((prev) => ({ ...prev, values: { ...prev.values, [key]: value } }));
    const error = (key: string) => (errors as Record<string, string | undefined>)[`values.${key}`];
    const missing = attributes.filter((a) => a.mandatory && (data.values[a.key] ?? '') === '' && decodeList(data.values[a.key]).length === 0);

    const submit = (e?: FormEvent) => {
        e?.preventDefault();
        put(base, { preserveScroll: true });
    };

    const fieldHeader = (key: string, label: string, required = false) => (
        <div className={styles.fieldHeader}>
            <span className={styles.fieldLabelText}>
                {label}
                {required && <span style={{ color: 'var(--sapField_RequiredColor)' }}> *</span>}
            </span>
            {(data.values[key] ?? '') !== (initial[key] ?? '') && (
                <Tag design="Critical" hideStateIcon>
                    {t('onlineProduct.new.unsaved')}
                </Tag>
            )}
        </div>
    );
    const errorNote = (key: string) => (error(key) ? <div className={styles.errorText}>{error(key)}</div> : null);

    const field = (key: string, label: string, required = false) => (
        <div key={key}>
            {fieldHeader(key, label, required)}
            <Input
                style={{ width: '100%' }}
                type={NUMBER_FIELDS.includes(key) ? 'Number' : 'Text'}
                value={data.values[key] ?? ''}
                valueState={ui5ValueState(valueStateOf(error(key)))}
                icon={PRICE_FIELDS.includes(key) ? <span className={styles.currencyAdornment}>฿</span> : undefined}
                placeholder={t('enterFieldPlaceholder', { label: label.toLowerCase() })}
                accessibleName={label}
                onInput={(e) => set(key, e.target.value)}
            />
            {errorNote(key)}
        </div>
    );

    const extraField = (f: ExtraField) => {
        const value = data.values[f.key] ?? '';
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
                {errorNote(f.key)}
            </div>
        );
    };

    // an attribute of the platform category, by its type
    const attributeField = (a: CategoryAttribute) => {
        const value = data.values[a.key] ?? '';
        const labelOf = (v: string) => a.options.find((o) => o.value === v)?.label ?? v;
        let control: ReactNode;
        if (a.type === 'html') {
            control = <RichTextEditor value={value} onChange={(v) => set(a.key, v)} />;
        } else if (a.type === 'select') {
            control = (
                <ComboBox
                    style={{ width: '100%' }}
                    filter="Contains"
                    showClearIcon
                    accessibleName={a.name}
                    value={value ? labelOf(value) : ''}
                    placeholder={t(a.custom ? 'onlineProduct.new.pickOrType' : 'onlineProduct.new.pick')}
                    onSelectionChange={(e) => {
                        const v = (e.detail.item as unknown as { value?: string } | null)?.value;
                        if (v) set(a.key, v);
                    }}
                    onChange={(e) => {
                        const text = (e.target.value ?? '').trim();
                        const found = a.options.find((o) => o.label === text);
                        set(a.key, found ? found.value : a.custom ? text : '');
                    }}
                >
                    {a.options.map((o) => (
                        <ComboBoxItem key={o.value} text={o.label} value={o.value} />
                    ))}
                </ComboBox>
            );
        } else if (a.type === 'multiselect') {
            const picked = decodeList(value);
            const own = picked.filter((v) => !a.options.some((o) => o.value === v));
            const write = (list: string[]) => set(a.key, list.length > 0 ? JSON.stringify(list) : '');
            control = (
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.375rem' }}>
                    <MultiComboBox
                        style={{ width: '100%' }}
                        filter="Contains"
                        accessibleName={a.name}
                        placeholder={t('onlineProduct.new.pick')}
                        onSelectionChange={(e) =>
                            write([
                                ...e.detail.items.map((item) => String((item as unknown as { value?: string }).value ?? '')).filter(Boolean),
                                ...own,
                            ])
                        }
                    >
                        {a.options.map((o) => (
                            <MultiComboBoxItem key={o.value} text={o.label} value={o.value} selected={picked.includes(o.value)} />
                        ))}
                    </MultiComboBox>
                    {a.custom && (
                        <Input
                            style={{ width: '100%' }}
                            placeholder={t('onlineProduct.new.addOwn')}
                            accessibleName={a.name}
                            onChange={(e) => {
                                const text = (e.target.value ?? '').trim();
                                if (text && !picked.includes(text)) write([...picked, text]);
                                e.target.value = '';
                            }}
                        />
                    )}
                    {own.length > 0 && (
                        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.25rem' }}>
                            {own.map((v) => (
                                <Tag key={v} design="Neutral" hideStateIcon onClick={() => write(picked.filter((p) => p !== v))}>
                                    {`${v} ✕`}
                                </Tag>
                            ))}
                        </div>
                    )}
                </div>
            );
        } else {
            control = (
                <Input
                    style={{ width: '100%' }}
                    type={a.type === 'number' ? 'Number' : 'Text'}
                    value={value}
                    placeholder={a.type === 'date' ? 'YYYY-MM-DD' : undefined}
                    accessibleName={a.name}
                    onInput={(e) => set(a.key, e.target.value)}
                />
            );
        }
        return (
            <div key={a.key}>
                {fieldHeader(a.key, a.name, a.mandatory)}
                {control}
                {errorNote(a.key)}
            </div>
        );
    };

    const groups: { id: string; title: string; body: ReactNode }[] = [
        {
            id: 'general',
            title: t('onlineProduct.sectionGeneral'),
            body: (
                <>
                    <div>
                        <Label showColon={false} className={styles.fieldLabel}>
                            {t('onlineProduct.sellerSku')}
                        </Label>
                        <Input style={{ width: '100%' }} value={draft.product.sku ?? ''} disabled />
                    </div>
                    {field('name', t('onlineProduct.name'), true)}
                    <div>
                        {fieldHeader('description', t('onlineProduct.description'), true)}
                        <RichTextEditor value={data.values.description ?? ''} onChange={(v) => set('description', v)} />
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
                    {fieldHeader('images', t('onlineProduct.images'), true)}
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
                    {errorNote('images')}
                </div>
            ),
        },
        {
            id: 'price',
            title: t('onlineProduct.sectionPrice'),
            body: (
                <>
                    {field('price', t('onlineProduct.price'), true)}
                    {field('special_price', t('onlineProduct.specialPrice'))}
                    {field('weight', t('onlineProduct.weight'), true)}
                    {field('length', t('onlineProduct.length'))}
                    {field('width', t('onlineProduct.width'))}
                    {field('height', t('onlineProduct.height'))}
                    <div className={styles.caption}>{t('onlineProduct.new.stockNote')}</div>
                </>
            ),
        },
        ...(extraFields.length > 0
            ? [
                  {
                      id: 'extra',
                      title: t('onlineProduct.sectionExtraEdit', { platform: draft.platform_label }),
                      body: <>{extraFields.map(extraField)}</>,
                  },
              ]
            : []),
        {
            id: 'attributes',
            title: t('onlineProduct.new.sectionAttributes', { count: attributes.length }),
            body: (
                <>
                    <div style={{ display: 'flex', alignItems: 'center', justifyContent: 'space-between', gap: '0.75rem', flexWrap: 'wrap' }}>
                        <Text className={styles.caption} style={{ marginTop: 0 }}>
                            {t('onlineProduct.new.attributesNote', { category: draft.platform_category, platform: draft.platform_label })}
                        </Text>
                        {draft.platform !== 'woocommerce' && (
                            <Button
                                icon="refresh"
                                design="Transparent"
                                loading={refreshing}
                                loadingDelay={0}
                                onClick={() =>
                                    router.post(
                                        `${base}/attributes`,
                                        {},
                                        { preserveScroll: true, onStart: () => setRefreshing(true), onFinish: () => setRefreshing(false) },
                                    )
                                }
                            >
                                {t('onlineProduct.new.refreshAttributes')}
                            </Button>
                        )}
                    </div>
                    {missing.length > 0 && (
                        <FioriMessageStrip severity="warning">
                            {t('onlineProduct.new.missingMandatory', { count: missing.length, names: missing.map((a) => a.name).join(', ') })}
                        </FioriMessageStrip>
                    )}
                    {attributes.length === 0 ? (
                        <div className={styles.emptyText}>
                            {draft.platform === 'woocommerce'
                                ? t('onlineProduct.new.noAttributesWoo')
                                : attributesSynced
                                  ? t('onlineProduct.noAttributes')
                                  : t('onlineProduct.new.notSynced')}
                        </div>
                    ) : (
                        attributes.map(attributeField)
                    )}
                </>
            ),
        },
    ];

    const scrollToGroup = (index: number) => {
        setGroupTab(index);
        groupRefs.current[index]?.scrollIntoView({ behavior: 'smooth', block: 'start' });
    };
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
    // the platform's one, and the PIM one bound to it if some is
    const bound = (pim: string | null, platform: string | null) => (
        <div style={{ display: 'flex', flexDirection: 'column' }}>
            <Text>{platform ?? '-'}</Text>
            {pim && (
                <Text style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)' }}>
                    {t('onlineProduct.new.pimBound', { name: pim })}
                </Text>
            )}
        </div>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <form
                onSubmit={submit}
                style={{ background: 'var(--sapBackgroundColor)', height: '100%', minHeight: 0, display: 'flex', flexDirection: 'column' }}
            >
                <div className={styles.pagePad} style={{ background: 'var(--sapGroup_ContentBackground)' }}>
                    <TabContainer collapsed contentBackgroundDesign="Transparent" headerBackgroundDesign="Transparent">
                        <Tab text={t('generalTitle')} selected />
                    </TabContainer>
                </div>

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
                                onClick={() => window.history.back()}
                            />
                            <Title level="H3" size="H4" wrappingType="Normal">
                                {title}
                            </Title>
                            <PlatformBadge platform={draft.platform} label={draft.platform_label} />
                            <Tag design="Critical" hideStateIcon>
                                {t('onlineProduct.new.draftTag')}
                            </Tag>
                        </div>
                        <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', flexWrap: 'wrap' }}>
                            <Button design="Transparent" icon="delete" onClick={() => setDiscardOpen(true)}>
                                {t('onlineProduct.new.discard')}
                            </Button>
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

                <div ref={scrollBodyRef} onScroll={onScroll} style={{ flex: 1, minHeight: 0, overflowY: 'auto', paddingBottom: '3rem' }}>
                    <div className={styles.pagePad} style={{ marginBottom: '1rem', marginTop: '0.75rem' }}>
                        <FioriMessageStrip severity="information">{t('onlineProduct.new.editNote', { shop: draft.shop })}</FioriMessageStrip>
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

                            <div style={{ minWidth: 0 }}>
                                <div style={{ display: 'flex', flexDirection: 'column', gap: '1.5rem' }}>
                                    <FioriFormGroup title={t('onlineProduct.new.info')}>
                                        {fact(t('onlineProduct.platform'), <PlatformBadge platform={draft.platform} label={draft.platform_label} />)}
                                        {fact(t('onlineProduct.shop'), <Text>{draft.shop}</Text>)}
                                        {fact(
                                            t('onlineProduct.new.product'),
                                            <div style={{ display: 'flex', flexDirection: 'column' }}>
                                                {can.openPim ? (
                                                    <Link href={`/catalog/products/${draft.product.id}`}>{draft.product.sku ?? '-'}</Link>
                                                ) : (
                                                    <Text>{draft.product.sku ?? '-'}</Text>
                                                )}
                                                <Text style={{ fontSize: 'var(--sapFontSmallSize)' }}>{draft.product.name ?? ''}</Text>
                                            </div>,
                                        )}
                                        {fact(t('onlineProduct.category'), bound(draft.category, draft.platform_category))}
                                        {fact(t('onlineProduct.brand'), bound(draft.brand, draft.platform_brand))}
                                        {fact(
                                            t('onlineProduct.new.createdBy'),
                                            <Text>{`${draft.created_by ?? '-'}${draft.created_at ? ` · ${formatDateTime(draft.created_at)}` : ''}`}</Text>,
                                        )}
                                        {fact(
                                            t('onlineProduct.new.updatedBy'),
                                            <Text>{`${draft.updated_by ?? '-'}${draft.updated_at ? ` · ${formatDateTime(draft.updated_at)}` : ''}`}</Text>,
                                        )}
                                        <Text style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)' }}>
                                            {t('onlineProduct.new.fixedNote')}
                                        </Text>
                                    </FioriFormGroup>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </form>

            <FioriMessageBox
                open={discardOpen}
                title={t('onlineProduct.new.discardTitle')}
                severity="warning"
                confirmLabel={t('onlineProduct.new.discard')}
                onConfirm={() => router.delete(base)}
                onCancel={() => setDiscardOpen(false)}
            >
                {t('onlineProduct.new.discardBody')}
            </FioriMessageBox>
        </AppLayout>
    );
}
