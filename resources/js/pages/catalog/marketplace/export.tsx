import { FioriField, FioriFormGroup, FioriMessageStrip, FioriSmartForm } from '@/components/fiori-form';
import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { ListReportPage } from '@/components/list-report/list-report-page';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/excel-attachment.js';
import { Button, CheckBox, ComboBox, ComboBoxItem, Input, Option, Select, Tag } from '@ui5/webcomponents-react';
import { useEffect } from 'react';
import { useTranslation } from 'react-i18next';

import { formatDateTime } from './listing-sync-ui';

interface ShopOption {
    id: number;
    name: string;
    site: string | null;
    /** the site's synced WooCommerce categories, by term id */
    categories: { id: number; name: string }[];
}

interface ExportRow {
    id: number;
    status: 'pending' | 'processing' | 'completed' | 'failed' | 'cancelled';
    rows: number;
    file: string | null;
    created_at: string | null;
    completed_at: string | null;
}

interface Props {
    shops: ShopOption[];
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

/**
 * "Export สินค้า" — a shop's live WooCommerce products as the CSV WordPress's own Products → Export
 * writes (MarketplaceExportController). The file is built in the background; the list below (and
 * the bell) links to it when ready.
 */
export default function MarketplaceExport({ shops, exports }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const pageTitle = tNav('marketplaceExport');
    const breadcrumbs: BreadcrumbItem[] = [{ title: pageTitle, href: PAGE_URL }];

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

    // refresh the list while an export is still being built
    const running = exports.some((row) => row.status === 'pending' || row.status === 'processing');
    useEffect(() => {
        if (!running) return;
        const timer = window.setInterval(() => router.reload({ only: ['exports'] }), 4000);
        return () => window.clearInterval(timer);
    }, [running]);

    const submit = () => post('/catalog/marketplace/export/woocommerce', { preserveScroll: true });

    const statusLabel: Record<ExportRow['status'], string> = {
        pending: t('mxStatusPending'),
        processing: t('mxStatusProcessing'),
        completed: t('mxStatusCompleted'),
        failed: t('mxStatusFailed'),
        cancelled: t('mxStatusCancelled'),
    };

    const columns: FioriResponsiveColumn<ExportRow>[] = [
        { key: 'created_at', header: t('mxColCreated'), minWidth: 150, render: (row) => formatDateTime(row.created_at) },
        {
            key: 'status',
            header: t('mxColStatus'),
            minWidth: 120,
            render: (row) => <Tag design={STATUS_DESIGN[row.status] ?? 'Information'}>{statusLabel[row.status] ?? row.status}</Tag>,
        },
        { key: 'rows', header: t('mxColRows'), align: 'right', minWidth: 90, render: (row) => row.rows.toLocaleString() },
        { key: 'file', header: t('mxColFile'), priority: 'medium', minWidth: 220, render: (row) => row.file ?? '—' },
        {
            key: 'actions',
            header: '',
            minWidth: 120,
            render: (row) =>
                row.status === 'completed' && row.file ? (
                    <Button design="Transparent" icon="download" onClick={() => (window.location.href = `${PAGE_URL}/${row.id}/download`)}>
                        {t('mxDownload')}
                    </Button>
                ) : null,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description={t('mxDescription')}
                actions={
                    <Button design="Emphasized" icon="excel-attachment" disabled={processing || !shop} onClick={submit}>
                        {t('mxStart')}
                    </Button>
                }
            >
                <div style={{ display: 'flex', flexDirection: 'column', gap: '1.5rem' }}>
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
                                <Select
                                    id="mx-type"
                                    style={{ width: '100%' }}
                                    onChange={(e) => setData('type', e.detail.selectedOption.dataset.value ?? '')}
                                >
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
                                <ComboBox
                                    key={data.shop_id ?? 0}
                                    id="mx-category"
                                    style={{ width: '100%' }}
                                    placeholder={t('mxAll')}
                                    onChange={(e) => {
                                        const text = e.target.value;
                                        setData('category', shop?.categories.find((c) => c.name === text)?.id ?? null);
                                    }}
                                >
                                    {(shop?.categories ?? []).map((c) => (
                                        <ComboBoxItem key={c.id} text={c.name} />
                                    ))}
                                </ComboBox>
                            </FioriField>
                            <FioriField label={t('mxSearch')} htmlFor="mx-search" hint={t('mxSearchHint')} message={errors.search}>
                                <Input
                                    id="mx-search"
                                    style={{ width: '100%' }}
                                    value={data.search}
                                    onInput={(e) => setData('search', e.target.value)}
                                />
                            </FioriField>
                        </FioriFormGroup>
                    </FioriSmartForm>

                    <FioriFormGroup title={t('mxRecent')} description={t('mxRecentHint')}>
                        <FioriResponsiveTable columns={columns} rows={exports} getRowKey={(row) => row.id} emptyMessage={t('mxNoExports')} />
                    </FioriFormGroup>
                </div>
            </ListReportPage>
        </AppLayout>
    );
}
