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
import '@ui5/webcomponents-icons/dist/lateness.js';
import '@ui5/webcomponents-icons/dist/play.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import { Button, Icon, Tag } from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';
import styles from '../import-export.module.css';

interface ImportConfigItem {
    id: number;
    code: string;
    type: string;
    action: string;
    source_file_path: string | null;
    source_file_name: string | null;
    /** latest unfinished import run of this config (queued or running), if any */
    active_job: { id: number; status: 'pending' | 'processing'; rows: number } | null;
}

const POLL_MS = 4000;

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    configs: PaginatedData<ImportConfigItem>;
    types?: string[];
    filters: ServerTableFilters;
}

export default function ImportIndex({ configs, types = [], filters }: Props) {
    const { t } = useTranslation('import_export');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('importExport'), href: '#' },
        { title: t('importsTitle'), href: '/import-export/imports' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('import_configs.create_import_configs');
    const canEdit = permissions.includes('import_configs.edit_import_configs');
    const canDelete = permissions.includes('import_configs.delete_import_configs');
    const canRun = permissions.includes('import_configs.edit_import_configs');
    const canViewJobs = permissions.includes('job_trackers.list_job_trackers');

    const table = useServerTable('/import-export/imports', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [runningId, setRunningId] = useState<number | null>(null);

    // while any row is queued/running, refresh the list until they finish
    const hasActive = configs.data.some((c) => c.active_job !== null);
    useEffect(() => {
        if (!hasActive) return;
        const timer = setInterval(() => router.reload({ only: ['configs'] }), POLL_MS);
        return () => clearInterval(timer);
    }, [hasActive]);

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
    // is the identifying column and stays visible at every width; the
    // uploaded-file indicator (needed to know if "Import Now" is even
    // available) follows next; type/action are secondary metadata that
    // reflow into the pop-in area first, and the numeric ID is the least
    // useful on a phone. Row actions stay pinned like the identifying column.
    const columns: FioriResponsiveColumn<ImportConfigItem>[] = [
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
            ...sortHeader('action', t('action'), 'option', [
                { value: 'create_update', label: t('actionCreateUpdate') },
                { value: 'delete', label: t('actionDelete') },
            ]),
            priority: 'medium',
            render: (row) => (row.action === 'delete' ? t('actionDelete') : t('actionCreateUpdate')),
        },
        {
            ...sortHeader('uploadedFile', t('uploadedFile')),
            priority: 'high',
            render: (row) =>
                row.source_file_path ? (
                    <Tag design="Neutral" hideStateIcon>
                        {row.source_file_name ?? row.source_file_path.split('/').pop()}
                    </Tag>
                ) : (
                    <span style={{ fontStyle: 'italic', color: 'var(--sapContent_DisabledTextColor, var(--sapContent_LabelColor))' }}>
                        {t('noFileUploaded')}
                    </span>
                ),
        },
        {
            key: 'jobStatus',
            header: t('statusLabel'),
            priority: 'high',
            render: (row) => {
                const job = row.active_job;
                if (!job) return null;
                const running = job.status === 'processing';
                const label = running
                    ? job.rows > 0
                        ? `${t('statusProcessing')} · ${job.rows.toLocaleString()}`
                        : t('statusProcessing')
                    : t('statusQueued');
                return (
                    <Tag
                        design={running ? 'Information' : 'Critical'}
                        icon={<Icon name={running ? 'synchronize' : 'lateness'} />}
                        interactive={canViewJobs}
                        title={canViewJobs ? t('viewJob') : undefined}
                        onClick={canViewJobs ? () => router.visit(`/import-export/jobs/${job.id}`) : undefined}
                    >
                        {label}
                    </Tag>
                );
            },
        },
        {
            key: 'actions',
            header: tGrid('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <div style={{ display: 'flex', gap: '0.25rem', justifyContent: 'flex-end' }}>
                    {canRun && row.source_file_path && (
                        <Button
                            design="Transparent"
                            icon="play"
                            tooltip={t('importNow')}
                            accessibleName={t('importNow')}
                            disabled={runningId === row.id || row.active_job !== null}
                            loading={runningId === row.id}
                            loadingDelay={0}
                            onClick={() => {
                                setRunningId(row.id);
                                router.post(
                                    `/import-export/imports/${row.id}/run`,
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
                            onClick={() => router.visit(`/import-export/imports/${row.id}/edit`)}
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
            <Head title={t('importsTitle')} />
            <ListReportPage
                title={t('importsTitle')}
                actions={
                    canCreate && (
                        <Button design="Emphasized" icon="add" onClick={() => router.visit('/import-export/imports/create')}>
                            {t('createImport')}
                        </Button>
                    )
                }
                filterBar={<SearchFilterBar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchImports')} />}
            >
                <SmartTable
                    tableId="import-export-imports"
                    title={t('importsTitle')}
                    count={configs.total}
                    columns={columns}
                    rows={configs.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noImportsFound')}
                    toolbarEnd={<ListPager currentPage={configs.current_page} lastPage={configs.last_page} onPageChange={table.goToPage} />}
                />
            </ListReportPage>

            <FioriMessageBox
                open={deleteId !== null}
                onCancel={() => setDeleteId(null)}
                onConfirm={() => {
                    if (deleteId !== null) {
                        setDeleting(true);
                        router.delete(`/import-export/imports/${deleteId}`, {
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
                {t('confirmDeleteImport')}
            </FioriMessageBox>
        </AppLayout>
    );
}
