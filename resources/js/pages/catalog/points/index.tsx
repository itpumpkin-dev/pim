import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage, MasterListToolbar, MasterPagination, RowActions, SecondaryText, StrongText } from '../master-crud';

import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import { FioriStatus } from '@/lib/fiori-style';
import { formatDateRange } from '@/lib/format';

interface PointItem {
    id: number;
    point_type: string;
    point_ratio: string | number;
    start_date: string | null;
    end_date: string | null;
    is_active: boolean;
    remark: string | null;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    points: PaginatedData<PointItem>;
    filters: ServerTableFilters;
}

const fmt = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export default function PointIndex({ points, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('points.edit_points');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('points'), href: '/catalog/points' },
    ];

    const table = useServerTable('/catalog/points', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const currentPage = points.current_page ?? 1;
    const lastPage = points.last_page ?? 1;

    // the header menu: sort and filter, on the server over every row (TableQuery)
    const sortHeader = (
        field: string,
        label: string,
        filter: SmartTableColumnFilter['type'] | null = 'text',
        options?: SmartTableColumnFilter['options'],
    ) => ({
        header: label,
        sort: table.sortFor(field),
        filter: filter ? table.filterFor(field, filter, options) : undefined,
    });

    const columns: SmartTableColumn<PointItem>[] = [
        {
            key: 'point_type',
            ...sortHeader('point_type', t('pointType')),
            popinText: t('pointType'),
            priority: 'always',
            render: (row) => <StrongText>{row.point_type}</StrongText>,
        },
        {
            key: 'point_ratio',
            ...sortHeader('point_ratio', t('pointRatio')),
            popinText: t('pointRatio'),
            priority: 'always',
            align: 'right',
            render: (row) => <span style={{ fontVariantNumeric: 'tabular-nums' }}>{fmt(row.point_ratio)}</span>,
        },
        {
            key: 'period',
            ...sortHeader('period', t('pointPeriod'), 'date'),
            priority: 'medium',
            render: (row) => {
                const period = formatDateRange(row.start_date, row.end_date);
                return period ? period : <SecondaryText value={null} />;
            },
        },
        {
            key: 'is_active',
            ...sortHeader('is_active', t('status'), 'boolean'),
            priority: 'high',
            render: (row) => <FioriStatus label={row.is_active ? t('active') : t('nonActive')} tone={row.is_active ? 'success' : 'neutral'} />,
        },
        {
            key: 'remark',
            ...sortHeader('remark', t('remark')),
            priority: 'medium',
            render: (row) => <SecondaryText value={row.remark} maxWidth={320} />,
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: PointItem) => (
                          <RowActions onEdit={() => router.visit(`/catalog/points/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('points')} />
            <MasterListPage
                exportType="points"
                title={tNav('points')}
                addLabel={t('createPoint')}
                onAdd={canEdit ? () => router.visit('/catalog/points/create') : undefined}
                filterBar={<MasterListToolbar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchPoints')} />}
            >
                <SmartTable
                    tableId="points"
                    title={tNav('points')}
                    count={points.total}
                    columns={columns}
                    rows={points.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noPointsFound')}
                    toolbarEnd={
                        <MasterPagination
                            currentPage={currentPage}
                            lastPage={lastPage}
                            label={tGrid('pageOf', { lastPage })}
                            onPageChange={table.goToPage}
                        />
                    }
                />
            </MasterListPage>

            <FioriMessageBox
                open={deleteId !== null}
                onCancel={() => setDeleteId(null)}
                onConfirm={() => {
                    if (deleteId !== null) {
                        setDeleting(true);
                        router.delete(`/catalog/points/${deleteId}`, {
                            preserveScroll: true,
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
                {t('confirmDeletePoint')}
            </FioriMessageBox>
        </AppLayout>
    );
}
