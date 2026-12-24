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

interface ProductTypeItem {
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
    productTypes: PaginatedData<ProductTypeItem>;
    filters: ServerTableFilters;
}

export default function ProductTypeIndex({ productTypes, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('product_types.edit_product_types');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('productTypes'), href: '/catalog/product-types' },
    ];

    const table = useServerTable('/catalog/product-types', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const currentPage = productTypes.current_page ?? 1;
    const lastPage = productTypes.last_page ?? 1;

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

    const columns: SmartTableColumn<ProductTypeItem>[] = [
        {
            key: 'code',
            ...sortHeader('code', t('productTypeCode')),
            popinText: t('productTypeCode'),
            priority: 'high',
            render: (row) => <SecondaryText value={row.code} />,
        },
        {
            key: 'name',
            ...sortHeader('name', t('productTypeName')),
            popinText: t('productTypeName'),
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
                      render: (row: ProductTypeItem) => (
                          <RowActions onEdit={() => router.visit(`/catalog/product-types/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('productTypes')} />
            <MasterListPage
                exportType="product_types"
                title={tNav('productTypes')}
                addLabel={t('createProductType')}
                onAdd={canEdit ? () => router.visit('/catalog/product-types/create') : undefined}
                filterBar={<MasterListToolbar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchProductTypes')} />}
            >
                <SmartTable
                    tableId="product-types"
                    title={tNav('productTypes')}
                    count={productTypes.total}
                    columns={columns}
                    rows={productTypes.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noProductTypesFound')}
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
                        router.delete(`/catalog/product-types/${deleteId}`, {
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
                {t('confirmDeleteProductType')}
            </FioriMessageBox>
        </AppLayout>
    );
}
