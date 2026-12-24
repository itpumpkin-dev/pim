import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import { FioriStatus } from '@/lib/fiori-style';
import { formatDateRange } from '@/lib/format';

import { MasterListPage, MasterListToolbar, MasterPagination, RowActions, SecondaryText, StrongText } from '../master-crud';

interface CommissionGroupItem {
    id: number;
    code: string;
    p_group_name: string | null;
    divisor_start: string | number;
    divisor_secondary: string | number;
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
    commissionGroups: PaginatedData<CommissionGroupItem>;
    filters: ServerTableFilters;
}

const fmt = (v: string | number) => Number(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export default function CommissionGroupIndex({ commissionGroups, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('commission_groups.edit_commission_groups');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('commissionGroups'), href: '/catalog/commission-groups' },
    ];

    const table = useServerTable('/catalog/commission-groups', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const currentPage = commissionGroups.current_page ?? 1;
    const lastPage = commissionGroups.last_page ?? 1;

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

    const columns: SmartTableColumn<CommissionGroupItem>[] = [
        {
            key: 'code',
            ...sortHeader('code', t('commissionGroupCode')),
            popinText: t('commissionGroupCode'),
            priority: 'always',
            render: (row) => <StrongText>{row.code}</StrongText>,
        },
        {
            key: 'p_group_name',
            ...sortHeader('p_group_name', t('commissionGroupName')),
            popinText: t('commissionGroupName'),
            priority: 'high',
            render: (row) => <SecondaryText value={row.p_group_name} />,
        },
        {
            key: 'divisor_start',
            ...sortHeader('divisor_start', t('divisorStart')),
            popinText: t('divisorStart'),
            priority: 'high',
            align: 'right',
            render: (row) => <span style={{ fontVariantNumeric: 'tabular-nums' }}>{fmt(row.divisor_start)}</span>,
        },
        {
            key: 'divisor_secondary',
            ...sortHeader('divisor_secondary', t('divisorSecondary')),
            popinText: t('divisorSecondary'),
            priority: 'high',
            align: 'right',
            render: (row) => <span style={{ fontVariantNumeric: 'tabular-nums' }}>{fmt(row.divisor_secondary)}</span>,
        },
        {
            key: 'period',
            ...sortHeader('period', t('pointPeriod'), 'date'),
            priority: 'medium',
            render: (row) => {
                const period = formatDateRange(row.start_date, row.end_date);
                return period ? <span>{period}</span> : <SecondaryText value={null} />;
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
                      render: (row: CommissionGroupItem) => (
                          <RowActions onEdit={() => router.visit(`/catalog/commission-groups/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('commissionGroups')} />
            <MasterListPage
                exportType="commission_groups"
                title={tNav('commissionGroups')}
                addLabel={t('createCommissionGroup')}
                onAdd={canEdit ? () => router.visit('/catalog/commission-groups/create') : undefined}
                filterBar={
                    <MasterListToolbar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchCommissionGroups')} />
                }
            >
                <SmartTable
                    tableId="commission-groups"
                    title={tNav('commissionGroups')}
                    count={commissionGroups.total}
                    columns={columns}
                    rows={commissionGroups.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noCommissionGroupsFound')}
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
                        router.delete(`/catalog/commission-groups/${deleteId}`, {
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
                {t('confirmDeleteCommissionGroup')}
            </FioriMessageBox>
        </AppLayout>
    );
}
