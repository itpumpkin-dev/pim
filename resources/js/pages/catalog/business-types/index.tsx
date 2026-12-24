import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage, MasterListToolbar, MasterPagination, RowActions, SecondaryText, StrongText } from '../master-crud';

interface BusinessTypeItem {
    id: number;
    code: string;
    name: string;
    description: string | null;
    is_active: boolean;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    businessTypes: PaginatedData<BusinessTypeItem>;
    filters: ServerTableFilters;
}

export default function BusinessTypeIndex({ businessTypes, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('business_types.edit_business_types');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('businessTypes'), href: '/catalog/business-types' },
    ];

    const table = useServerTable('/catalog/business-types', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const currentPage = businessTypes.current_page ?? 1;
    const lastPage = businessTypes.last_page ?? 1;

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

    const columns: SmartTableColumn<BusinessTypeItem>[] = [
        {
            key: 'code',
            ...sortHeader('code', t('businessTypeCode')),
            popinText: t('businessTypeCode'),
            priority: 'high',
            render: (row) => <SecondaryText value={row.code} />,
        },
        {
            key: 'name',
            ...sortHeader('name', t('businessTypeName')),
            popinText: t('businessTypeName'),
            priority: 'always',
            render: (row) => <StrongText>{row.name}</StrongText>,
        },
        {
            key: 'description',
            ...sortHeader('description', t('description')),
            priority: 'medium',
            render: (row) => <SecondaryText value={row.description} maxWidth={420} />,
        },
        {
            key: 'is_active',
            ...sortHeader('is_active', t('status'), 'boolean'),
            popinText: t('status'),
            priority: 'high',
            render: (row) => <FioriStatus label={row.is_active ? t('active') : t('nonActive')} tone={row.is_active ? 'success' : 'neutral'} />,
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: BusinessTypeItem) => (
                          <RowActions onEdit={() => router.visit(`/catalog/business-types/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('businessTypes')} />
            <MasterListPage
                exportType="business_types"
                title={tNav('businessTypes')}
                addLabel={t('createBusinessType')}
                onAdd={canEdit ? () => router.visit('/catalog/business-types/create') : undefined}
                filterBar={<MasterListToolbar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchBusinessTypes')} />}
            >
                <SmartTable
                    tableId="business-types"
                    title={tNav('businessTypes')}
                    count={businessTypes.total}
                    columns={columns}
                    rows={businessTypes.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noBusinessTypesFound')}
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
                        router.delete(`/catalog/business-types/${deleteId}`, {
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
                {t('confirmDeleteBusinessType')}
            </FioriMessageBox>
        </AppLayout>
    );
}
