import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { type SmartTableColumnFilter } from '@/components/list-report/column-header-filter';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/play.js';
import '@ui5/webcomponents-icons/dist/search.js';
import { Button } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';
import styles from '../import-export.module.css';

interface ExportConfigItem {
    id: number;
    code: string;
    type: string;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    configs: PaginatedData<ExportConfigItem>;
    types?: string[];
    filters: ServerTableFilters;
}

export default function ExportIndex({ configs, types = [], filters }: Props) {
    const { t } = useTranslation('import_export');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('importExport'), href: '#' },
        { title: t('exportsTitle'), href: '/import-export/exports' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('export_configs.create_export_configs');
    const canEdit = permissions.includes('export_configs.edit_export_configs');
    const canDelete = permissions.includes('export_configs.delete_export_configs');
    const canRun = permissions.includes('export_configs.edit_export_configs');

    const table = useServerTable('/import-export/exports', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [runningId, setRunningId] = useState<number | null>(null);

    const typeLabel = (type: string) => {
        const key = 'type' + type.replace(/(^|_)([a-z])/g, (_m, _p, c) => c.toUpperCase());
        const translated = t(key);
        return translated === key ? type : translated;
    };

    const sortHeader = (
        field: string,
        label: string,
        filter: SmartTableColumnFilter['type'] = 'text',
        options?: SmartTableColumnFilter['options'],
    ) => ({
        key: field,
        header: label,
        sort: table.sortFor(field),
        filter: table.filterFor(field, filter, options),
    });
    const typeOptions = types.map((type) => ({ value: type, label: typeLabel(type) }));

    // Column pop-in priority (SAP Fiori responsive table): the config code
    // is the identifying column and stays visible at every width; the type
    // is secondary metadata that reflows into the pop-in area first, and the
    // numeric ID is the least useful on a phone. Row actions stay pinned
    // like the identifying column.
    const columns: FioriResponsiveColumn<ExportConfigItem>[] = [
        {
            ...sortHeader('id', 'ID'),
            priority: 'low',
            render: (row) => row.id,
        },
        {
            ...sortHeader('code', 'Code'),
            priority: 'always',
            render: (row) => <span className={styles.mono}>{row.code}</span>,
        },
        {
            ...sortHeader('type', t('typeLabel'), 'option', typeOptions),
            priority: 'medium',
            render: (row) => typeLabel(row.type),
        },
        {
            key: 'actions',
            header: tGrid('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <div style={{ display: 'flex', gap: '0.25rem', justifyContent: 'flex-end' }}>
                    {canRun && (
                        <Button
                            design="Transparent"
                            icon="play"
                            tooltip={t('exportNow')}
                            accessibleName={t('exportNow')}
                            disabled={runningId === row.id}
                            loading={runningId === row.id}
                            loadingDelay={0}
                            onClick={() => {
                                setRunningId(row.id);
                                router.post(
                                    `/import-export/exports/${row.id}/run`,
                                    {},
                                    {
                                        onFinish: () => setRunningId(null),
                                    },
                                );
                            }}
                        />
                    )}
                    {canEdit && (
                        <Button
                            design="Transparent"
                            icon="edit"
                            tooltip={tGrid('rowActions.edit')}
                            accessibleName={tGrid('rowActions.edit')}
                            onClick={() => router.visit(`/import-export/exports/${row.id}/edit`)}
                        />
                    )}
                    {canDelete && (
                        <Button
                            design="Transparent"
                            icon="delete"
                            tooltip={tGrid('rowActions.delete')}
                            accessibleName={tGrid('rowActions.delete')}
                            onClick={() => setDeleteId(row.id)}
                        />
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('exportsTitle')} />
            <ListReportPage
                title={t('exportsTitle')}
                actions={
                    canCreate && (
                        <Button design="Emphasized" icon="add" onClick={() => router.visit('/import-export/exports/create')}>
                            {t('createExport')}
                        </Button>
                    )
                }
                filterBar={<SearchFilterBar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchExports')} />}
            >
                <SmartTable
                    tableId="import-export-exports"
                    title={t('exportsTitle')}
                    count={configs.total}
                    columns={columns}
                    rows={configs.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noExportsFound')}
                    toolbarEnd={<ListPager currentPage={configs.current_page} lastPage={configs.last_page} onPageChange={table.goToPage} />}
                />
            </ListReportPage>

            <FioriMessageBox
                open={deleteId !== null}
                onCancel={() => setDeleteId(null)}
                onConfirm={() => {
                    if (deleteId !== null) {
                        setDeleting(true);
                        router.delete(`/import-export/exports/${deleteId}`, {
                            onSuccess: () => setDeleteId(null),
                            onFinish: () => setDeleting(false),
                        });
                    }
                }}
                title={tGrid('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={tGrid('delete')}
                cancelLabel={tGrid('cancel')}
                confirmLoading={deleting}
            >
                {t('confirmDeleteExport')}
            </FioriMessageBox>
        </AppLayout>
    );
}
