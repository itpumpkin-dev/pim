import { FioriMessageBox } from '@/components/fiori-message-box';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { gridHeaderFilterType, useGridQuery } from '@/components/list-report/use-grid-query';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/copy.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/search.js';
import { Button, FlexBox, Text } from '@ui5/webcomponents-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

interface PaginationData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface GridConfig {
    per_page?: { default?: number; options?: number[] };
    columns: Record<
        string,
        {
            label: string;
            type: string;
            sortable?: boolean;
        }
    >;
    actions?: Record<
        string,
        {
            icon: string;
            label: string;
        }
    >;
}

interface JobPositionIndexProps {
    gridConfig: GridConfig;
    gridData: PaginationData<GridRow>;
    filters: {
        search?: string;
        sort?: string;
        dir?: string;
    };
}

type GridRow = { id: number; name: string; [key: string]: unknown };

const actionIcon = (icon: string) => (icon === 'copy' ? 'copy' : icon === 'delete' ? 'delete' : 'edit');

export default function JobPositionIndex({ gridConfig, gridData, filters }: JobPositionIndexProps) {
    const { t } = useTranslation('grid');
    const { t: tSystem } = useTranslation('system');
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('system'), href: '#' },
        { title: tNav('jobPositions'), href: '/system/jobPosition' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('job_positions.create_job_positions');
    const canEdit = permissions.includes('job_positions.edit_job_positions');
    const canDelete = permissions.includes('job_positions.delete_job_positions');

    const { search, setSearch, goToPage, setPerPage, sortFor, filterFor } = useGridQuery({
        url: '/system/jobPosition',
        filters,
        perPage: gridData.per_page,
        sortable: (key) => Boolean(gridConfig.columns[key]?.sortable),
    });
    const [deleteTarget, setDeleteTarget] = useState<{ id: number; name: string } | null>(null);
    const [deleting, setDeleting] = useState(false);

    const visibleActions = Object.entries(gridConfig.actions ?? {}).filter(([actionKey]) => {
        if (actionKey === 'update') return canEdit;
        if (actionKey === 'delete') return canDelete;
        return true;
    });

    // Column pop-in priority (SAP Fiori responsive table): this grid's
    // columns come from the server-driven gridConfig rather than a fixed
    // list, so priority falls out of column order — the first column
    // identifies the row and always stays, the next two follow as space
    // allows, and the rest reflow into the pop-in area first. Row actions
    // stay pinned like the identifying column since they're always reachable
    // in Fiori's pattern too.
    type JobPositionRow = GridRow;
    const columns: SmartTableColumn<JobPositionRow>[] = Object.entries(gridConfig.columns).map(([key, column], index) => ({
        key,
        sort: sortFor(key),
        filter: filterFor(key, gridHeaderFilterType(column)),
        header: t(column.label),
        priority: index === 0 ? 'always' : index === 1 ? 'high' : index === 2 ? 'medium' : 'low',
        render: (row: JobPositionRow) =>
            column.type === 'boolean' ? (
                <FioriStatus label={row[key] ? t('active') : t('inactive')} tone={row[key] ? 'success' : 'neutral'} />
            ) : (
                <Text style={{ fontWeight: key === 'name' ? 600 : 400 }}>{(row[key] as ReactNode) || '-'}</Text>
            ),
    }));

    if (visibleActions.length > 0) {
        columns.push({
            key: 'actions',
            header: t('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row: JobPositionRow) => (
                <FlexBox justifyContent="End" style={{ gap: '0.25rem' }}>
                    {visibleActions.map(([actionKey, action]) => {
                        const handleClick = () => {
                            if (actionKey === 'update') {
                                router.visit(`/system/jobPosition/${row.id}/edit`);
                            }
                            if (actionKey === 'delete') {
                                setDeleteTarget({ id: row.id, name: row.name });
                            }
                        };

                        return (
                            <Button
                                key={actionKey}
                                design="Transparent"
                                icon={actionIcon(action.icon)}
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

    const confirmDelete = () => {
        if (!deleteTarget) return;

        setDeleting(true);
        router.delete(`/system/jobPosition/${deleteTarget.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(false);
                setDeleteTarget(null);
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tSystem('jobPositionsCount', { count: gridData.total })} />
            <ListReportPage
                title={tNav('jobPositions')}
                actions={
                    canCreate && (
                        <Button design="Emphasized" icon="add" onClick={() => router.visit('/system/jobPosition/create')}>
                            {tSystem('createJobPosition')}
                        </Button>
                    )
                }
                filterBar={<SearchFilterBar search={search} onSearchChange={setSearch} searchPlaceholder={tSystem('searchByName')} />}
            >
                <SmartTable
                    tableId="system-jobPosition"
                    title={tNav('jobPositions')}
                    count={gridData.total}
                    columns={columns}
                    rows={gridData.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noDataFound')}
                    toolbarEnd={
                        <ListPager
                            currentPage={gridData.current_page}
                            lastPage={gridData.last_page}
                            onPageChange={goToPage}
                            perPage={gridData.per_page}
                            perPageOptions={gridConfig.per_page?.options ?? [10, 25, 50]}
                            onPerPageChange={setPerPage}
                        />
                    }
                />
            </ListReportPage>

            <FioriMessageBox
                open={Boolean(deleteTarget)}
                onCancel={() => setDeleteTarget(null)}
                onConfirm={confirmDelete}
                title={tSystem('deleteJobPositionTitle')}
                severity="warning"
                destructive
                confirmLabel={t('delete')}
                cancelLabel={t('cancel')}
                confirmLoading={deleting}
            >
                {tSystem('confirmDeleteJobPositionMessage', { name: deleteTarget?.name })}
            </FioriMessageBox>
        </AppLayout>
    );
}
