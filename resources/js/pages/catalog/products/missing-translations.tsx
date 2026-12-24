import { EmptyIllustration } from '@/components/empty-illustration';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { percentToneFiori } from '@/lib/fiori-tokens';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/translate.js';
import { Button, ProgressIndicator, Tag, Title } from '@ui5/webcomponents-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface LocaleOption {
    id: number;
    code: string;
    display_name: string | null;
}

interface MissingAttribute {
    id: number;
    code: string;
    name: string | null;
}

interface MissingLocaleEntry {
    locale_id: number;
    attribute_ids: number[];
}

interface MissingRow {
    id: number;
    sku: string;
    family: string | null;
    enabled: boolean;
    missing_locales: MissingLocaleEntry[];
}

interface Props {
    /** the current page only — searched and paged on the server */
    rows: MissingRow[];
    /** products missing a translation, before the search */
    missingCount: number;
    /** …and after it */
    filteredCount: number;
    filters: ServerTableFilters & { search: string; page: number; per_page: number };
    totalProducts: number;
    locales: LocaleOption[];
    attributes: MissingAttribute[];
}

const ROWS_PER_PAGE_OPTIONS = [25, 50, 100, 250];

/** percentToneFiori → UI5 value state (Tag design / ProgressIndicator valueState). */
const TONE_STATE = { success: 'Positive', warning: 'Critical', error: 'Negative' } as const;

export default function MissingTranslations({ rows, missingCount, filteredCount, filters, totalProducts, locales, attributes }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('product_translations.edit_product_translations');
    const [selectedIds, setSelectedIds] = useState<Set<number>>(new Set());
    const [translatingId, setTranslatingId] = useState<number | null>(null);
    const [bulkTranslating, setBulkTranslating] = useState(false);

    // the report is computed, filtered and paged on the server: ask it for another page / search /
    // page size / column header filter or sort
    const table = useServerTable(
        '/catalog/product-translations',
        filters,
        { per_page: filters.per_page },
        { only: ['rows', 'missingCount', 'filteredCount', 'filters', 'totalProducts', 'attributes'] },
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('management'), href: '/catalog/management' },
        { title: tNav('missingTranslations'), href: '#' },
    ];

    // แต่ละแถวส่งมาแค่ id (ลด payload) — resolve เป็น locale/attribute เต็มๆ ตรงนี้
    const localesById = useMemo(() => new Map(locales.map((locale) => [locale.id, locale])), [locales]);
    const attributesById = useMemo(() => new Map(attributes.map((attribute) => [attribute.id, attribute])), [attributes]);

    const lastPage = Math.max(1, Math.ceil(filteredCount / filters.per_page));
    const currentPage = filters.page;
    const pagedRows = rows;

    const translatedCount = totalProducts - missingCount;
    const percent = totalProducts > 0 ? Math.round((translatedCount / totalProducts) * 100) : 100;
    const progressState = TONE_STATE[percentToneFiori(percent, { high: 100, mid: 50 })];

    const translateOne = (id: number) => {
        setTranslatingId(id);
        router.post(`/catalog/products/${id}/queue-missing-translations`, {}, { preserveScroll: true, onFinish: () => setTranslatingId(null) });
    };

    const translateSelected = () => {
        setBulkTranslating(true);
        router.post(
            '/catalog/product-translations/queue-bulk',
            { product_ids: Array.from(selectedIds) },
            {
                preserveScroll: true,
                onSuccess: () => setSelectedIds(new Set()),
                onFinish: () => setBulkTranslating(false),
            },
        );
    };

    // ลำดับการซ่อน/แสดงคอลัมน์เมื่อจอเล็กลง (ตามสไตล์ SAP Fiori responsive table):
    // checkbox เลือกแถวกับ sku เป็นตัวระบุ/action ของแถวเลยปักหมุดไว้ตลอด
    // ส่วน chip ของ locale ที่ขาดคำแปลคือใจความหลักของหน้านี้เลยตามมาติดๆ
    // family/status เป็นข้อมูลรองประกอบ ส่วน action ของแถวก็ปักหมุดไว้เหมือนกัน
    const columns: SmartTableColumn<MissingRow>[] = [
        {
            key: 'sku',
            header: t('missingTranslationsColSku'),
            sort: table.sortFor('sku'),
            filter: table.filterFor('sku', 'text'),
            priority: 'always',
            render: (row) => <strong>{row.sku}</strong>,
        },
        {
            key: 'family',
            header: t('missingTranslationsColFamily'),
            sort: table.sortFor('family'),
            filter: table.filterFor('family', 'text'),
            priority: 'medium',
            render: (row) => row.family ?? '-',
        },
        {
            key: 'status',
            header: t('publishing'),
            sort: table.sortFor('status'),
            filter: table.filterFor('status', 'boolean'),
            priority: 'medium',
            render: (row) => (
                <Tag design={row.enabled ? 'Positive' : 'Neutral'} hideStateIcon>
                    {row.enabled ? t('published') : t('unpublished')}
                </Tag>
            ),
        },
        {
            key: 'missing_locales',
            header: t('missingTranslationsColMissingLocales'),
            filter: {
                ...table.filterFor(
                    'missing_locales',
                    'option',
                    locales.map((locale) => ({ value: String(locale.id), label: locale.display_name || locale.code })),
                ),
                presence: false,
            },
            priority: 'high',
            render: (row) => (
                <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.25rem' }}>
                    {row.missing_locales.map(({ locale_id, attribute_ids }) => {
                        const locale = localesById.get(locale_id);
                        const attributeLabels = attribute_ids.map((id) => {
                            const attribute = attributesById.get(id);
                            return attribute ? attribute.name || attribute.code : String(id);
                        });

                        return (
                            <span key={locale_id} title={attributeLabels.join(', ')}>
                                <Tag design="Neutral" hideStateIcon>
                                    {`${locale ? locale.display_name || locale.code : locale_id} (${attribute_ids.length})`}
                                </Tag>
                            </span>
                        );
                    })}
                </div>
            ),
        },
        {
            key: 'actions',
            header: t('missingTranslationsColActions'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.25rem' }}>
                    {canEdit && (
                        <Button
                            design="Transparent"
                            icon="translate"
                            tooltip={t('missingTranslationsTranslateAction')}
                            accessibleName={t('missingTranslationsTranslateAction')}
                            loading={translatingId === row.id}
                            disabled={translatingId === row.id}
                            onClick={() => translateOne(row.id)}
                        />
                    )}
                    <Button
                        design="Transparent"
                        icon="edit"
                        tooltip={t('missingTranslationsEditAction')}
                        accessibleName={t('missingTranslationsEditAction')}
                        onClick={() => router.visit(`/catalog/products/${row.id}/edit`)}
                    />
                </div>
            ),
        },
    ];

    const visibleIds = new Set(rows.map((row) => row.id));

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('missingTranslationsTitle')} />
            <ListReportPage
                title={t('missingTranslationsTitle')}
                description={t('missingTranslationsSubtitle')}
                actions={
                    canEdit ? (
                        <Button
                            design="Emphasized"
                            icon="translate"
                            loading={bulkTranslating}
                            disabled={selectedIds.size === 0 || bulkTranslating}
                            onClick={translateSelected}
                        >
                            {bulkTranslating
                                ? t('missingTranslationsTranslating')
                                : t('missingTranslationsTranslateSelected', { count: selectedIds.size })}
                        </Button>
                    ) : undefined
                }
                filterBar={
                    <SearchFilterBar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('missingTranslationsSearch')} />
                }
            >
                {missingCount === 0 ? (
                    <EmptyIllustration name="SuccessScreen" title={t('missingTranslationsAllTranslated')} />
                ) : (
                    <SmartTable
                        tableId="missing-translations"
                        title={t('missingTranslationsTitle')}
                        count={filteredCount}
                        header={
                            <div style={{ padding: '0.75rem 1rem 0' }}>
                                <div style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', flexWrap: 'wrap' }}>
                                    <Title level="H5" wrappingType="Normal">
                                        {t('missingTranslationsSummary', { missing: missingCount, total: totalProducts })}
                                    </Title>
                                    <Tag design={progressState} hideStateIcon>
                                        {`${translatedCount} / ${totalProducts} · ${percent}%`}
                                    </Tag>
                                </div>
                                <ProgressIndicator
                                    value={percent}
                                    valueState={progressState}
                                    displayValue={`${Math.round(percent)}%`}
                                    style={{ marginTop: '0.5rem', maxWidth: 320 }}
                                />
                            </div>
                        }
                        columns={columns}
                        rows={pagedRows}
                        getRowKey={(row) => row.id}
                        emptyMessage={t('missingTranslationsNoMatches')}
                        selectedKeys={canEdit ? Array.from(selectedIds).filter((id) => visibleIds.has(id)) : undefined}
                        onSelectionChange={
                            canEdit
                                ? (keys) => {
                                      // keys = ticks among the rows on this page + those kept from other pages
                                      const onPage = new Set(pagedRows.map((row) => row.id));
                                      setSelectedIds((prev) => {
                                          const next = new Set([...prev].filter((id) => !onPage.has(id)));
                                          keys.forEach((k) => next.add(Number(k)));
                                          return next;
                                      });
                                  }
                                : undefined
                        }
                        toolbarEnd={
                            <ListPager
                                currentPage={currentPage}
                                lastPage={lastPage}
                                onPageChange={table.goToPage}
                                perPage={filters.per_page}
                                perPageOptions={ROWS_PER_PAGE_OPTIONS}
                                onPerPageChange={(next) => table.reload({ per_page: next })}
                            />
                        }
                    />
                )}
            </ListReportPage>
        </AppLayout>
    );
}
