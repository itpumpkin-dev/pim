import { FioriFileUploader } from '@/components/fiori-file-uploader';
import { FioriField, FioriFormGroup, FioriMessageStrip, FioriSmartForm } from '@/components/fiori-form';
import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { ListReportPage } from '@/components/list-report/list-report-page';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/excel-attachment.js';
import '@ui5/webcomponents-icons/dist/message-warning.js';
import { Button, CheckBox, ComboBox, ComboBoxItem, Input, Option, SegmentedButton, SegmentedButtonItem, Select, Tag } from '@ui5/webcomponents-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { formatDateTime } from './listing-sync-ui';

type Platform = 'woocommerce' | 'shopee' | 'lazada';

interface ShopOption {
    id: number;
    name: string;
    site: string | null;
    /** the site's synced WooCommerce categories, by term id */
    categories: { id: number; name: string }[];
}

interface ShopeeShopOption {
    id: number;
    name: string;
    /** PIM holds a usable Shopee token for the shop */
    ready: boolean;
}

interface LazadaShopOption {
    id: number;
    name: string;
    /** the seller id Seller Center puts in its file names */
    seller_id: string | null;
    ready: boolean;
}

interface ExportRow {
    id: number;
    platform: Platform | null;
    status: 'pending' | 'processing' | 'completed' | 'failed' | 'cancelled';
    rows: number;
    /** Lazada: rows filled with changed data */
    changed: number | null;
    /** Lazada: rows PIM couldn't fill, listed on the job's page */
    warnings: number;
    file: string | null;
    created_at: string | null;
    completed_at: string | null;
}

interface Props {
    shops: ShopOption[];
    shopeeShops: ShopeeShopOption[];
    shopeeCategories: { id: number; name: string }[];
    lazadaShops: LazadaShopOption[];
    exports: ExportRow[];
}

const PAGE_URL = '/catalog/marketplace/export';
const STATUS_DESIGN = {
    pending: 'Information',
    processing: 'Information',
    completed: 'Positive',
    failed: 'Negative',
    cancelled: 'Critical',
} as const;
const PLATFORM_LABEL: Record<Platform, string> = { woocommerce: 'WooCommerce', shopee: 'Shopee', lazada: 'Lazada' };
const PLATFORMS = ['woocommerce', 'shopee', 'lazada'] as const;
const LAZADA_GROUPS = ['name', 'description', 'attributes', 'package', 'price', 'stock', 'images'] as const;
/** filled unless unticked — price, stock, description and images overwrite what the shop shows right away */
const LAZADA_DEFAULT_GROUPS = ['name', 'attributes', 'package'];
const LAZADA_FILTERS = ['all', 'live', 'inactive', 'sold-out', 'pending', 'rejected'] as const;
const SHOPEE_FORMS = ['basic_info', 'sales_info', 'shipping_info', 'dts_info', 'media_info'] as const;
const SHOPEE_STATUSES = ['NORMAL', 'UNLIST', 'BANNED', 'REVIEWING'] as const;

/**
 * "Export สินค้า" — a shop's live products as the platform's own export file
 * (MarketplaceExportController): WooCommerce's Products → Export CSV, Shopee Seller Center's
 * Mass Update xlsx files, or Lazada Seller Center's bulk-edit files filled with PIM's data. Files
 * are built in the background; the list below (and the bell) links to them when ready.
 */
export default function MarketplaceExport({ shops, shopeeShops, shopeeCategories, lazadaShops, exports }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const pageTitle = tNav('marketplaceExport');
    const breadcrumbs: BreadcrumbItem[] = [{ title: pageTitle, href: PAGE_URL }];
    const [platform, setPlatform] = useState<Platform>(() => {
        const asked = new URLSearchParams(window.location.search).get('platform');
        return PLATFORMS.find((p) => p === asked) ?? 'woocommerce';
    });

    // refresh the list while an export is still being built
    const running = exports.some((row) => row.status === 'pending' || row.status === 'processing');
    useEffect(() => {
        if (!running) return;
        const timer = window.setInterval(() => router.reload({ only: ['exports'] }), 4000);
        return () => window.clearInterval(timer);
    }, [running]);

    const statusLabel: Record<ExportRow['status'], string> = {
        pending: t('mxStatusPending'),
        processing: t('mxStatusProcessing'),
        completed: t('mxStatusCompleted'),
        failed: t('mxStatusFailed'),
        cancelled: t('mxStatusCancelled'),
    };

    const columns: FioriResponsiveColumn<ExportRow>[] = [
        { key: 'created_at', header: t('mxColCreated'), minWidth: 150, render: (row) => formatDateTime(row.created_at) },
        { key: 'platform', header: t('mxColPlatform'), minWidth: 120, render: (row) => (row.platform ? PLATFORM_LABEL[row.platform] : '—') },
        {
            key: 'status',
            header: t('mxColStatus'),
            minWidth: 120,
            render: (row) => <Tag design={STATUS_DESIGN[row.status] ?? 'Information'}>{statusLabel[row.status] ?? row.status}</Tag>,
        },
        {
            key: 'rows',
            header: t('mxColRows'),
            align: 'right',
            minWidth: 90,
            render: (row) =>
                row.changed !== null
                    ? t('mxLazadaChangedOf', { changed: row.changed.toLocaleString(), rows: row.rows.toLocaleString() })
                    : row.rows.toLocaleString(),
        },
        { key: 'file', header: t('mxColFile'), priority: 'medium', minWidth: 220, render: (row) => row.file ?? '—' },
        {
            key: 'actions',
            header: '',
            minWidth: 120,
            render: (row) => (
                <div style={{ display: 'flex', gap: '0.25rem' }}>
                    {row.status === 'completed' && row.file && (
                        <Button design="Transparent" icon="download" onClick={() => (window.location.href = `${PAGE_URL}/${row.id}/download`)}>
                            {t('mxDownload')}
                        </Button>
                    )}
                    {row.warnings > 0 && (
                        <Button design="Transparent" icon="message-warning" onClick={() => router.visit(`/import-export/jobs/${row.id}`)}>
                            {t('mxLazadaWarnings', { count: row.warnings })}
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage title={pageTitle} description={t('mxDescriptionAll')}>
                <div style={{ display: 'flex', flexDirection: 'column', gap: '1.5rem' }}>
                    <SegmentedButton
                        accessibleName={t('mxPlatform')}
                        onSelectionChange={(e) => setPlatform((e.detail.selectedItems[0]?.dataset.platform as Platform) ?? 'woocommerce')}
                    >
                        {PLATFORMS.map((value) => (
                            <SegmentedButtonItem key={value} data-platform={value} selected={platform === value}>
                                {PLATFORM_LABEL[value]}
                            </SegmentedButtonItem>
                        ))}
                    </SegmentedButton>

                    {platform === 'woocommerce' && <WooCommerceExportForm shops={shops} />}
                    {platform === 'shopee' && <ShopeeExportForm shops={shopeeShops} categories={shopeeCategories} />}
                    {platform === 'lazada' && <LazadaExportForm shops={lazadaShops} />}

                    <FioriFormGroup title={t('mxRecent')} description={t('mxRecentHint')}>
                        <FioriResponsiveTable columns={columns} rows={exports} getRowKey={(row) => row.id} emptyMessage={t('mxNoExports')} />
                    </FioriFormGroup>
                </div>
            </ListReportPage>
        </AppLayout>
    );
}

const PICKER_LIMIT = 50;

/**
 * A category ComboBox that renders only the first PICKER_LIMIT matches of what was typed — Shopee's
 * tree has ~2,400 categories, and mounting one UI5 ComboBoxItem per category froze the page.
 */
function CategoryPicker({ id, options, onChange }: { id: string; options: { id: number; name: string }[]; onChange: (id: number | null) => void }) {
    const { t } = useTranslation('catalog');
    const [query, setQuery] = useState('');
    const matches = useMemo(() => {
        const q = query.trim().toLowerCase();
        return (q ? options.filter((o) => o.name.toLowerCase().includes(q)) : options).slice(0, PICKER_LIMIT);
    }, [options, query]);

    return (
        <ComboBox
            id={id}
            style={{ width: '100%' }}
            placeholder={options.length > PICKER_LIMIT ? t('mxCategoryType') : t('mxAll')}
            filter="None"
            onInput={(e) => setQuery(e.target.value ?? '')}
            onChange={(e) => {
                const text = e.target.value;
                onChange(options.find((c) => c.name === text)?.id ?? null);
            }}
        >
            {matches.map((c) => (
                <ComboBoxItem key={c.id} text={c.name} />
            ))}
        </ComboBox>
    );
}

function StartButton({ disabled, onClick }: { disabled: boolean; onClick: () => void }) {
    const { t } = useTranslation('catalog');

    return (
        <div>
            <Button design="Emphasized" icon="excel-attachment" disabled={disabled} onClick={onClick}>
                {t('mxStart')}
            </Button>
        </div>
    );
}

/** WooCommerce: the live products of the shop's site as WooCommerce's own export CSV. */
function WooCommerceExportForm({ shops }: { shops: ShopOption[] }) {
    const { t } = useTranslation('catalog');
    const { data, setData, post, processing, errors } = useForm({
        shop_id: shops[0]?.id ?? null,
        status: 'any',
        type: '',
        stock_status: '',
        category: null as number | null,
        search: '',
        language: 'th',
        include_meta: true,
    });
    const shop = shops.find((s) => s.id === data.shop_id) ?? null;

    return (
        <>
            <FioriMessageStrip severity="information">{t('mxDescription')}</FioriMessageStrip>
            {shops.length === 0 && <FioriMessageStrip severity="warning">{t('mxNoShops')}</FioriMessageStrip>}
            <FioriSmartForm>
                <FioriFormGroup title="WooCommerce">
                    <FioriField label={t('mxShop')} htmlFor="mx-shop" required hint={shop?.site ?? undefined} message={errors.shop_id}>
                        <Select
                            id="mx-shop"
                            style={{ width: '100%' }}
                            onChange={(e) => {
                                setData((prev) => ({ ...prev, shop_id: Number(e.detail.selectedOption.dataset.id), category: null }));
                            }}
                        >
                            {shops.map((s) => (
                                <Option key={s.id} data-id={s.id} selected={s.id === data.shop_id}>
                                    {s.name}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxLanguage')} htmlFor="mx-language" hint={t('mxLanguageHint')}>
                        <Select
                            id="mx-language"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('language', e.detail.selectedOption.dataset.value ?? 'th')}
                        >
                            <Option data-value="th" selected={data.language === 'th'}>
                                ภาษาไทย
                            </Option>
                            <Option data-value="en" selected={data.language === 'en'}>
                                English
                            </Option>
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxIncludeMeta')} htmlFor="mx-meta" hint={t('mxIncludeMetaHint')}>
                        <CheckBox id="mx-meta" checked={data.include_meta} onChange={(e) => setData('include_meta', e.target.checked)} />
                    </FioriField>
                </FioriFormGroup>

                <FioriFormGroup title={t('mxFilters')}>
                    <FioriField label={t('mxStatus')} htmlFor="mx-status">
                        <Select
                            id="mx-status"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('status', e.detail.selectedOption.dataset.value ?? 'any')}
                        >
                            {(['any', 'publish', 'draft', 'pending', 'private'] as const).map((value) => (
                                <Option key={value} data-value={value} selected={data.status === value}>
                                    {t(`mxProductStatus_${value}`)}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxType')} htmlFor="mx-type">
                        <Select id="mx-type" style={{ width: '100%' }} onChange={(e) => setData('type', e.detail.selectedOption.dataset.value ?? '')}>
                            {(['', 'simple', 'variable', 'grouped', 'external'] as const).map((value) => (
                                <Option key={value || 'all'} data-value={value} selected={data.type === value}>
                                    {t(`mxProductType_${value || 'all'}`)}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxStock')} htmlFor="mx-stock">
                        <Select
                            id="mx-stock"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('stock_status', e.detail.selectedOption.dataset.value ?? '')}
                        >
                            {(['', 'instock', 'outofstock', 'onbackorder'] as const).map((value) => (
                                <Option key={value || 'all'} data-value={value} selected={data.stock_status === value}>
                                    {t(`mxStock_${value || 'all'}`)}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxCategory')} htmlFor="mx-category" hint={t('mxCategoryHint')} message={errors.category}>
                        <CategoryPicker
                            key={data.shop_id ?? 0}
                            id="mx-category"
                            options={shop?.categories ?? []}
                            onChange={(id) => setData('category', id)}
                        />
                    </FioriField>
                    <FioriField label={t('mxSearch')} htmlFor="mx-search" hint={t('mxSearchHint')} message={errors.search}>
                        <Input id="mx-search" style={{ width: '100%' }} value={data.search} onInput={(e) => setData('search', e.target.value)} />
                    </FioriField>
                </FioriFormGroup>
            </FioriSmartForm>
            <StartButton disabled={processing || !shop} onClick={() => post('/catalog/marketplace/export/woocommerce', { preserveScroll: true })} />
        </>
    );
}

/** Shopee: the shop's live products as Seller Center's Mass Update files (one xlsx per form, zipped when several). */
function ShopeeExportForm({ shops, categories }: { shops: ShopeeShopOption[]; categories: { id: number; name: string }[] }) {
    const { t } = useTranslation('catalog');
    const { data, setData, post, processing, errors } = useForm({
        shop_id: (shops.find((s) => s.ready) ?? shops[0])?.id ?? null,
        status: [...SHOPEE_STATUSES] as string[],
        forms: [...SHOPEE_FORMS] as string[],
        category: null as number | null,
        search: '',
    });
    const shop = shops.find((s) => s.id === data.shop_id) ?? null;
    const toggle = (field: 'status' | 'forms', value: string, checked: boolean) =>
        setData(field, checked ? [...data[field], value] : data[field].filter((v) => v !== value));

    return (
        <>
            <FioriMessageStrip severity="information">{t('mxShopeeDescription')}</FioriMessageStrip>
            {shops.length === 0 && <FioriMessageStrip severity="warning">{t('mxNoShopeeShops')}</FioriMessageStrip>}
            {shop && !shop.ready && <FioriMessageStrip severity="warning">{t('mxShopeeNotReady')}</FioriMessageStrip>}
            <FioriSmartForm>
                <FioriFormGroup title="Shopee">
                    <FioriField label={t('mxShop')} htmlFor="mxs-shop" required message={errors.shop_id}>
                        <Select
                            id="mxs-shop"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('shop_id', Number(e.detail.selectedOption.dataset.id))}
                        >
                            {shops.map((s) => (
                                <Option key={s.id} data-id={s.id} selected={s.id === data.shop_id}>
                                    {s.name}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxShopeeForms')} required hint={t('mxShopeeFormsHint')} message={errors.forms}>
                        <div style={{ display: 'flex', flexDirection: 'column' }}>
                            {SHOPEE_FORMS.map((form) => (
                                <CheckBox
                                    key={form}
                                    text={t(`mxShopeeForm_${form}`)}
                                    checked={data.forms.includes(form)}
                                    onChange={(e) => toggle('forms', form, e.target.checked)}
                                />
                            ))}
                        </div>
                    </FioriField>
                </FioriFormGroup>

                <FioriFormGroup title={t('mxFilters')}>
                    <FioriField label={t('mxShopeeStatus')} hint={t('mxShopeeStatusHint')} message={errors.status}>
                        <div style={{ display: 'flex', flexDirection: 'column' }}>
                            {SHOPEE_STATUSES.map((status) => (
                                <CheckBox
                                    key={status}
                                    text={t(`mxShopeeStatus_${status}`)}
                                    checked={data.status.includes(status)}
                                    onChange={(e) => toggle('status', status, e.target.checked)}
                                />
                            ))}
                        </div>
                    </FioriField>
                    <FioriField label={t('mxCategory')} htmlFor="mxs-category" hint={t('mxShopeeCategoryHint')} message={errors.category}>
                        <CategoryPicker id="mxs-category" options={categories} onChange={(id) => setData('category', id)} />
                    </FioriField>
                    <FioriField label={t('mxSearch')} htmlFor="mxs-search" hint={t('mxShopeeSearchHint')} message={errors.search}>
                        <Input id="mxs-search" style={{ width: '100%' }} value={data.search} onInput={(e) => setData('search', e.target.value)} />
                    </FioriField>
                </FioriFormGroup>
            </FioriSmartForm>
            <StartButton
                disabled={processing || !shop || !shop.ready || data.forms.length === 0}
                onClick={() => post('/catalog/marketplace/export/shopee', { preserveScroll: true })}
            />
        </>
    );
}

/**
 * Lazada, two ways: the shop's products as they are on Lazada now, in a plain xlsx to look at; or
 * Seller Center's own bulk-edit files filled with PIM's data, to upload back.
 */
function LazadaExportForm({ shops }: { shops: LazadaShopOption[] }) {
    const { t } = useTranslation('catalog');
    const [mode, setMode] = useState<'list' | 'fill'>('list');

    return (
        <>
            <SegmentedButton
                accessibleName={t('mxLazadaMode')}
                onSelectionChange={(e) => setMode(e.detail.selectedItems[0]?.dataset.mode === 'fill' ? 'fill' : 'list')}
            >
                <SegmentedButtonItem data-mode="list" selected={mode === 'list'}>
                    {t('mxLazadaModeList')}
                </SegmentedButtonItem>
                <SegmentedButtonItem data-mode="fill" selected={mode === 'fill'}>
                    {t('mxLazadaModeFill')}
                </SegmentedButtonItem>
            </SegmentedButton>
            {mode === 'list' ? <LazadaListForm shops={shops} /> : <LazadaFillForm shops={shops} />}
        </>
    );
}

/** Lazada, to look at only: the shop's products as they are on Lazada now, one row per SKU. */
function LazadaListForm({ shops }: { shops: LazadaShopOption[] }) {
    const { t } = useTranslation('catalog');
    const { data, setData, post, processing, errors } = useForm({
        shop_id: (shops.find((s) => s.ready) ?? shops[0])?.id ?? null,
        filter: 'all',
        search: '',
    });
    const shop = shops.find((s) => s.id === data.shop_id) ?? null;

    return (
        <>
            <FioriMessageStrip severity="information">{t('mxLazadaListDescription')}</FioriMessageStrip>
            {shops.length === 0 && <FioriMessageStrip severity="warning">{t('mxNoLazadaShops')}</FioriMessageStrip>}
            {shop && !shop.ready && <FioriMessageStrip severity="warning">{t('mxLazadaNotReady')}</FioriMessageStrip>}
            <FioriSmartForm>
                <FioriFormGroup title="Lazada">
                    <FioriField label={t('mxShop')} htmlFor="mxll-shop" required message={errors.shop_id}>
                        <Select
                            id="mxll-shop"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('shop_id', Number(e.detail.selectedOption.dataset.id))}
                        >
                            {shops.map((s) => (
                                <Option key={s.id} data-id={s.id} selected={s.id === data.shop_id}>
                                    {s.name}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                </FioriFormGroup>
                <FioriFormGroup title={t('mxFilters')}>
                    <FioriField label={t('mxStatus')} htmlFor="mxll-filter" message={errors.filter}>
                        <Select
                            id="mxll-filter"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('filter', e.detail.selectedOption.dataset.value ?? 'all')}
                        >
                            {LAZADA_FILTERS.map((value) => (
                                <Option key={value} data-value={value} selected={data.filter === value}>
                                    {t(`mxLazadaFilter_${value}`)}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxSearch')} htmlFor="mxll-search" hint={t('mxLazadaSearchHint')} message={errors.search}>
                        <Input id="mxll-search" style={{ width: '100%' }} value={data.search} onInput={(e) => setData('search', e.target.value)} />
                    </FioriField>
                </FioriFormGroup>
            </FioriSmartForm>
            <StartButton
                disabled={processing || !shop || !shop.ready}
                onClick={() => post('/catalog/marketplace/export/lazada/products', { preserveScroll: true })}
            />
        </>
    );
}

/**
 * Lazada, to upload back: Seller Center's own bulk-edit files (Products → Bulk Manage → export),
 * uploaded here and filled with PIM's data — Lazada's files carry a checksum PIM can't make, so
 * they aren't built from scratch.
 */
function LazadaFillForm({ shops }: { shops: LazadaShopOption[] }) {
    const { t } = useTranslation('catalog');
    const { data, setData, post, processing, errors, reset } = useForm({
        shop_id: (shops.find((s) => s.ready) ?? shops[0])?.id ?? null,
        groups: [...LAZADA_DEFAULT_GROUPS] as string[],
        files: [] as File[],
    });
    const shop = shops.find((s) => s.id === data.shop_id) ?? null;
    const fileErrors = Object.entries(errors)
        .filter(([key]) => key === 'files' || key.startsWith('files.'))
        .map(([, message]) => message);

    const pickFiles = (list: FileList) => {
        const files = Array.from(list);
        // "pricestock101204176088export…xlsx" — the seller id picks the shop
        const sellerId = files.map((f) => /^[a-z]+(\d+)export\d+/i.exec(f.name)?.[1]).find(Boolean);
        const match = sellerId ? shops.find((s) => s.seller_id === sellerId) : undefined;
        setData((prev) => ({ ...prev, files, shop_id: match?.id ?? prev.shop_id }));
    };
    const toggleGroup = (group: string, checked: boolean) =>
        setData('groups', checked ? [...data.groups, group] : data.groups.filter((g) => g !== group));
    const sellerMismatch =
        shop?.seller_id != null &&
        data.files.some((f) => {
            const id = /^[a-z]+(\d+)export\d+/i.exec(f.name)?.[1];
            return id !== undefined && id !== shop.seller_id;
        });

    return (
        <>
            <FioriMessageStrip severity="information">{t('mxLazadaDescription')}</FioriMessageStrip>
            {shops.length === 0 && <FioriMessageStrip severity="warning">{t('mxNoLazadaShops')}</FioriMessageStrip>}
            {shop && !shop.ready && <FioriMessageStrip severity="warning">{t('mxLazadaNotReady')}</FioriMessageStrip>}
            {sellerMismatch && <FioriMessageStrip severity="error">{t('mxLazadaSellerMismatch')}</FioriMessageStrip>}
            <FioriSmartForm>
                <FioriFormGroup title="Lazada">
                    <FioriField label={t('mxLazadaFiles')} required hint={t('mxLazadaFilesHint')} message={fileErrors[0]}>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                            <FioriFileUploader placeholder={t('mxLazadaFilesPlaceholder')} accept=".xlsx,.zip" multiple onSelect={pickFiles} />
                            {data.files.map((f) => (
                                <span key={f.name} style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)' }}>
                                    {f.name}
                                </span>
                            ))}
                        </div>
                    </FioriField>
                    <FioriField label={t('mxShop')} htmlFor="mxl-shop" required hint={t('mxLazadaShopHint')} message={errors.shop_id}>
                        <Select
                            id="mxl-shop"
                            style={{ width: '100%' }}
                            onChange={(e) => setData('shop_id', Number(e.detail.selectedOption.dataset.id))}
                        >
                            {shops.map((s) => (
                                <Option key={s.id} data-id={s.id} selected={s.id === data.shop_id}>
                                    {s.name}
                                </Option>
                            ))}
                        </Select>
                    </FioriField>
                    <FioriField label={t('mxLazadaGroups')} required hint={t('mxLazadaGroupsHint')} message={errors.groups}>
                        <div style={{ display: 'flex', flexDirection: 'column' }}>
                            {LAZADA_GROUPS.map((group) => (
                                <CheckBox
                                    key={group}
                                    text={t(`mxLazadaGroup_${group}`)}
                                    checked={data.groups.includes(group)}
                                    onChange={(e) => toggleGroup(group, e.target.checked)}
                                />
                            ))}
                        </div>
                    </FioriField>
                </FioriFormGroup>
            </FioriSmartForm>
            <StartButton
                disabled={processing || !shop || !shop.ready || data.files.length === 0 || data.groups.length === 0 || sellerMismatch}
                onClick={() =>
                    post('/catalog/marketplace/export/lazada', { preserveScroll: true, forceFormData: true, onSuccess: () => reset('files') })
                }
            />
        </>
    );
}
