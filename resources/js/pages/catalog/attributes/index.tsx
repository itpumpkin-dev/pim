import { downloadFile } from '@/components/file-export-dialog';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FilterValue, type GridColumn as FilterableGridColumn } from '@/components/grid-filter-drawer';
import { GridFilterBar } from '@/components/list-report/grid-filter-bar';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { gridHeaderFilterType, useGridQuery } from '@/components/list-report/use-grid-query';
import { useLocale } from '@/hooks/use-locale';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { encodeQueryParams } from '@/lib/query-string';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/filter.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-left.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/sys-first-page.js';
import '@ui5/webcomponents-icons/dist/sys-last-page.js';
import { Button, FlexBox, Tab, TabContainer } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterBindingsTab } from './master-bindings-tab';

type GridColumn = FilterableGridColumn;
interface GridAction {
    icon: string;
    label: string;
}
interface GridConfig {
    columns: Record<string, GridColumn>;
    actions?: Record<string, GridAction>;
}
interface GridData {
    data: Array<Record<string, unknown> & { id: number }>;
    total: number;
    current_page: number;
    last_page: number;
    per_page: number;
}
interface Props {
    gridConfig: GridConfig;
    gridData: GridData;
    filters: { search?: string; sort?: string; dir?: string; filters?: Record<string, FilterValue>; f?: Record<string, string> | unknown[] };
}

function cellValue(value: unknown, type: string, t: (key: string) => string) {
    if (type === 'boolean') return <FioriStatus label={value ? t('yes') : t('no')} tone={value ? 'success' : 'neutral'} />;
    if (type === 'datetime' && typeof value === 'string') return new Date(value).toLocaleDateString();
    return String(value ?? '-');
}

export default function AttributeIndex({ gridConfig, gridData, filters }: Props) {
    const { t } = useTranslation('grid');
    const { t: tCatalog } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { locale } = useLocale();
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('attributes'), href: '/catalog/attributes' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('attributes.create_attributes');
    const canEdit = permissions.includes('attributes.edit_attributes');
    const canDelete = permissions.includes('attributes.delete_attributes');
    // แท็บ "แอตทริบิวต์ทั้งหมด" / "ผูกกับมาสเตอร์" (MasterBindingsTab)
    const [tab, setTab] = useState<'list' | 'masters'>('list');

    const [deleteAttributeId, setDeleteAttributeId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [activeFilters, setActiveFilters] = useState<Record<string, FilterValue>>(filters.filters ?? {});
    // ตัวนี้ควบคุม Busy State ของตาราง (FioriBusyOverlay) ระหว่างที่มี request
    // ค้นหา/เรียงลำดับ/กรอง/เปลี่ยนหน้า กำลังทำงานอยู่ — เพราะ request พวกนี้เป็น visit
    // แบบ `preserveState` ซึ่ง RouteLoadingSkeleton (loading placeholder เต็มหน้าจอของแอป)
    // จะไม่แสดงให้เห็นโดยตั้งใจ ถ้าไม่มีตัวนี้ ตาราง
    // จะไม่มีอะไรบอกผู้ใช้เลยเวลา request ช้า
    const [isFetching, setIsFetching] = useState(false);
    const perPage = gridData.per_page ?? 10;
    const { search, setSearch, goToPage, setPerPage, visit, sortFor, filterFor, params } = useGridQuery({
        url: '/catalog/attributes',
        filters,
        perPage,
        extra: { filters: activeFilters as Record<string, unknown> },
        sortable: (key) => Boolean(gridConfig.columns[key]?.sortable),
        onBusy: setIsFetching,
    });

    const handleExport = (format: 'csv' | 'xlsx') => {
        // ส่ง locale ไปตรงๆ แบบนี้ดีกว่าปล่อยให้ server เดาเอาจาก session/cookie —
        // ถ้าผู้ใช้คนไหนที่โปรไฟล์ไม่มี UI locale บันทึกไว้ และคุกกี้ `locale` ก็ไม่ได้
        // แนบมากับ request นี้พอดี (เจอเคสแบบนี้จริงๆ) มันจะเงียบๆ ตกไปใช้
        // locale เริ่มต้นของแอปแทน ซึ่งไม่ตรงกับที่ผู้ใช้เห็นอยู่บนจอ
        const query = encodeQueryParams({ format, search, filters: activeFilters, locale, ...params });
        downloadFile(`/catalog/attributes/export?${query.join('&')}`);
    };

    const visibleActions = Object.entries(gridConfig.actions ?? {}).filter(([actionKey]) => {
        if (actionKey === 'update') return canEdit;
        if (actionKey === 'delete') return canDelete;
        return true;
    });

    // ลำดับความสำคัญของคอลัมน์เวลาจอแคบ (ตาราง responsive แบบ SAP Fiori): คอลัมน์ของ
    // ตารางนี้มาจาก gridConfig ที่ฝั่ง server กำหนดมา ไม่ใช่ลิสต์ตายตัว ดังนั้นลำดับ
    // ความสำคัญเลยอิงตามลำดับคอลัมน์ — คอลัมน์แรกใช้ระบุแถวเลยตรึงไว้เสมอ สองคอลัมน์
    // ถัดมาจะโชว์ตามพื้นที่ที่เหลือ ส่วนที่เหลือจะถูกซ่อนเข้า pop-in ก่อนเป็นอันดับแรก
    // คอลัมน์ actions ก็ตรึงไว้เหมือนคอลัมน์ที่ใช้ระบุแถว เพราะตามแพทเทิร์นของ Fiori
    // ต้องกดถึงได้เสมอเช่นกัน
    type AttributeRow = GridData['data'][number];
    const columns: SmartTableColumn<AttributeRow>[] = Object.entries(gridConfig.columns).map(([key, column], index) => ({
        key,
        header: t(column.label),
        sort: sortFor(key),
        filter: filterFor(key, gridHeaderFilterType(column)),
        priority: index === 0 ? 'always' : index === 1 ? 'high' : index === 2 ? 'medium' : 'low',
        render: (row) => cellValue(row[key], column.type, t),
    }));

    if (visibleActions.length > 0) {
        columns.push({
            key: 'actions',
            header: t('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <FlexBox justifyContent="End" style={{ gap: '0.25rem' }}>
                    {visibleActions.map(([actionKey, action]) => {
                        const icon = action.icon === 'delete' ? 'delete' : 'edit';

                        const handleClick = () => {
                            if (actionKey === 'update') {
                                router.visit(`/catalog/attributes/${row.id}/edit`);
                            } else if (actionKey === 'delete') {
                                setDeleteAttributeId(row.id);
                            }
                        };

                        return (
                            <Button
                                key={actionKey}
                                design="Transparent"
                                icon={icon}
                                tooltip={t(action.label)}
                                accessibleName={t(action.label)}
                                onClick={handleClick}
                            />
                        );
                    })}
                </FlexBox>
            ),
        });
    }

    const currentPage = gridData.current_page ?? 1;
    const lastPage = gridData.last_page ?? 1;

    const handlePerPageChange = setPerPage;

    const applyFilters = (next: Record<string, FilterValue>) => {
        setActiveFilters(next);
        visit({ filters: next as Record<string, unknown>, page: undefined });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tCatalog('attributesTitle')} />
            <ListReportPage
                title={tCatalog('attributesTitle')}
                actions={
                    <>
                        {canCreate && (
                            <Button design="Emphasized" icon="add" onClick={() => router.visit('/catalog/attributes/create')}>
                                {tCatalog('createAttribute')}
                            </Button>
                        )}
                    </>
                }
                filterBar={
                    tab === 'list' && (
                        <GridFilterBar
                            columns={gridConfig.columns as Record<string, FilterableGridColumn>}
                            value={activeFilters}
                            onApply={applyFilters}
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={tCatalog('searchAttributes')}
                            t={t}
                        />
                    )
                }
                before={
                    <TabContainer collapsed onTabSelect={(event) => setTab(event.detail.tabIndex === 1 ? 'masters' : 'list')}>
                        <Tab text={tCatalog('masterBindings.listTab')} selected={tab === 'list'} />
                        <Tab text={tCatalog('masterBindings.tab')} selected={tab === 'masters'} />
                    </TabContainer>
                }
            >
                {tab === 'masters' && <MasterBindingsTab canEdit={canEdit} />}
                {tab === 'list' && (
                    <SmartTable
                        tableId="attributes"
                        export={{ formats: ['xlsx', 'csv'], onExport: (format) => handleExport(format) }}
                        title={tCatalog('attributesTitle')}
                        count={gridData.total}
                        columns={columns}
                        rows={gridData.data}
                        getRowKey={(row) => row.id}
                        loading={isFetching}
                        emptyMessage={tCatalog('noAttributesFound')}
                        toolbarEnd={
                            <ListPager
                                currentPage={currentPage}
                                lastPage={lastPage}
                                onPageChange={goToPage}
                                perPage={perPage}
                                perPageOptions={[10, 25, 50]}
                                onPerPageChange={handlePerPageChange}
                            />
                        }
                    />
                )}
            </ListReportPage>
            <FioriMessageBox
                open={deleteAttributeId !== null}
                onCancel={() => setDeleteAttributeId(null)}
                onConfirm={() => {
                    if (deleteAttributeId !== null) {
                        setDeleting(true);
                        router.delete(`/catalog/attributes/${deleteAttributeId}`, {
                            onSuccess: () => setDeleteAttributeId(null),
                            onFinish: () => setDeleting(false),
                        });
                    }
                }}
                title={t('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={t('delete')}
                cancelLabel={t('cancel')}
                confirmLoading={deleting}
            >
                {tCatalog('confirmDeleteAttributeMessage')}
            </FioriMessageBox>
        </AppLayout>
    );
}
