import { FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useGridQuery } from '@/components/list-report/use-grid-query';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import { BusyIndicator, Button, FlexBox } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

interface ApiSourceRow {
    id: number;
    name: string;
    endpoint: string;
    auth_type: string;
    is_active: boolean;
    [key: string]: unknown;
}
interface GridData {
    data: ApiSourceRow[];
    total: number;
    current_page?: number;
    last_page?: number;
    per_page?: number;
}
interface Props {
    gridData: GridData;
    filters: { search?: string; sort?: string; dir?: string };
}

export default function AttributeApiSourceIndex({ gridData, filters }: Props) {
    const { t } = useTranslation('grid');
    const { t: tCatalog } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('attributes'), href: '/catalog/attributes' },
        { title: tNav('attributeApiSources'), href: '/catalog/attributes/api-sources' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('attribute_api_sources.create_attribute_api_sources');
    const canEdit = permissions.includes('attribute_api_sources.edit_attribute_api_sources');
    const canDelete = permissions.includes('attribute_api_sources.delete_attribute_api_sources');

    const { search, setSearch, goToPage, setPerPage, sortFor, filterFor } = useGridQuery({
        url: '/catalog/attributes/api-sources',
        filters,
        perPage: gridData.per_page,
    });
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [testingId, setTestingId] = useState<number | null>(null);
    const [testMessage, setTestMessage] = useState<{ id: number; ok: boolean; text: string } | null>(null);

    const runTest = (row: ApiSourceRow) => {
        setTestingId(row.id);
        setTestMessage(null);
        fetch(`/catalog/attributes/api-sources/${row.id}/test`, { headers: { Accept: 'application/json' } })
            .then(async (res) => {
                const json = await res.json();
                if (!res.ok) {
                    setTestMessage({ id: row.id, ok: false, text: tCatalog('testConnectionFailed', { error: json.error ?? '' }) });
                    return;
                }
                const rows = json.rows ?? [];
                setTestMessage({
                    id: row.id,
                    ok: rows.length > 0,
                    text: rows.length > 0 ? tCatalog('testConnectionSuccess', { count: rows.length }) : tCatalog('testConnectionEmpty'),
                });
            })
            .catch(() => setTestMessage({ id: row.id, ok: false, text: 'Network error' }))
            .finally(() => setTestingId(null));
    };

    const columns: SmartTableColumn<ApiSourceRow>[] = [
        {
            key: 'name',
            header: t('fields.name'),
            sort: sortFor('name'),
            filter: filterFor('name', 'text'),
            priority: 'always',
            render: (row) => <span style={{ fontWeight: 600 }}>{row.name}</span>,
        },
        {
            key: 'endpoint',
            header: t('fields.endpoint'),
            sort: sortFor('endpoint'),
            filter: filterFor('endpoint', 'text'),
            priority: 'high',
            render: (row) => <span style={{ wordBreak: 'break-all', fontSize: 'var(--sapFontSize)' }}>{row.endpoint}</span>,
        },
        {
            key: 'auth_type',
            header: t('fields.authType'),
            sort: sortFor('auth_type'),
            filter: filterFor('auth_type', 'text'),
            priority: 'medium',
            render: (row) => row.auth_type,
        },
        {
            key: 'status',
            header: t('fields.status'),
            sort: sortFor('is_active'),
            filter: filterFor('is_active', 'boolean'),
            priority: 'medium',
            render: (row) => <FioriStatus label={row.is_active ? t('enabled') : t('disabled')} tone={row.is_active ? 'success' : 'neutral'} />,
        },
        {
            key: 'actions',
            header: t('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <FlexBox justifyContent="End" alignItems="Center" style={{ gap: '0.25rem' }}>
                    {testingId === row.id ? (
                        <BusyIndicator active size="S" style={{ padding: '0 0.5rem' }} />
                    ) : (
                        <Button
                            design="Transparent"
                            icon="synchronize"
                            tooltip={t('rowActions.test')}
                            accessibleName={t('rowActions.test')}
                            onClick={() => runTest(row)}
                        />
                    )}
                    {canEdit && (
                        <Button
                            design="Transparent"
                            icon="edit"
                            tooltip={t('rowActions.edit')}
                            accessibleName={t('rowActions.edit')}
                            onClick={() => router.visit(`/catalog/attributes/api-sources/${row.id}/edit`)}
                        />
                    )}
                    {canDelete && (
                        <Button
                            design="Transparent"
                            icon="delete"
                            tooltip={t('rowActions.delete')}
                            accessibleName={t('rowActions.delete')}
                            onClick={() => setDeleteId(row.id)}
                        />
                    )}
                </FlexBox>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tCatalog('attributeApiSourcesTitle')} />
            <ListReportPage
                title={tCatalog('attributeApiSourcesTitle')}
                actions={
                    canCreate && (
                        <Button design="Emphasized" icon="add" onClick={() => router.visit('/catalog/attributes/api-sources/create')}>
                            {tCatalog('createAttributeApiSource')}
                        </Button>
                    )
                }
                filterBar={<SearchFilterBar search={search} onSearchChange={setSearch} searchPlaceholder={tCatalog('searchAttributeApiSources')} />}
                before={testMessage && <FioriMessageStrip severity={testMessage.ok ? 'success' : 'error'}>{testMessage.text}</FioriMessageStrip>}
            >
                <SmartTable
                    tableId="attribute-api-sources"
                    title={tCatalog('attributeApiSourcesTitle')}
                    count={gridData.total}
                    columns={columns}
                    rows={gridData.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={tCatalog('noAttributeApiSourcesFound')}
                    toolbarEnd={
                        <ListPager
                            currentPage={gridData.current_page ?? 1}
                            lastPage={gridData.last_page ?? 1}
                            onPageChange={goToPage}
                            perPage={gridData.per_page}
                            perPageOptions={[10, 25, 50]}
                            onPerPageChange={setPerPage}
                        />
                    }
                />
            </ListReportPage>

            <FioriMessageBox
                open={deleteId !== null}
                onCancel={() => setDeleteId(null)}
                onConfirm={() => {
                    if (deleteId !== null) {
                        setDeleting(true);
                        router.delete(`/catalog/attributes/api-sources/${deleteId}`, {
                            onSuccess: () => setDeleteId(null),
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
                {tCatalog('confirmDeleteAttributeApiSourceMessage')}
            </FioriMessageBox>
        </AppLayout>
    );
}
