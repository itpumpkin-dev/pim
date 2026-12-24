import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import { FioriStatus } from '@/lib/fiori-style';

import { MasterListPage, MasterListToolbar, MasterPagination, RowActions, SecondaryText, StrongText } from '../master-crud';

interface VendorItem {
    id: number;
    code: string;
    name: string;
    name_en: string | null;
    vendor_group: 'domestic' | 'foreign' | null;
    default_price_term: string | null;
    currency_code?: string | null;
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
    vendors: PaginatedData<VendorItem>;
    filters: ServerTableFilters;
}

export default function VendorIndex({ vendors, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('vendors.edit_vendors');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('vendors'), href: '/catalog/vendors' },
    ];

    const table = useServerTable('/catalog/vendors', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const currentPage = vendors.current_page ?? 1;
    const lastPage = vendors.last_page ?? 1;

    const vendorGroupLabel = (group: VendorItem['vendor_group']) =>
        group === 'domestic' ? t('vendorGroupDomestic') : group === 'foreign' ? t('vendorGroupForeign') : null;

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

    const columns: SmartTableColumn<VendorItem>[] = [
        {
            key: 'code',
            ...sortHeader('code', t('vendorCode')),
            popinText: t('vendorCode'),
            priority: 'high',
            render: (row) => <SecondaryText value={row.code} />,
        },
        {
            key: 'name',
            ...sortHeader('name', t('vendorName')),
            popinText: t('vendorName'),
            priority: 'always',
            render: (row) => (
                <div>
                    <StrongText>{row.name}</StrongText>
                    {row.name_en && row.name_en !== row.name && (
                        <span style={{ display: 'block', color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                            {row.name_en}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'vendor_group',
            ...sortHeader('vendor_group', t('vendorGroup'), 'option', [
                { value: 'domestic', label: t('vendorGroupDomestic') },
                { value: 'foreign', label: t('vendorGroupForeign') },
            ]),
            popinText: t('vendorGroup'),
            priority: 'medium',
            render: (row) => {
                const label = vendorGroupLabel(row.vendor_group);
                return label ? <span>{label}</span> : <SecondaryText value={null} />;
            },
        },
        {
            key: 'currency',
            ...sortHeader('currency', t('mainCurrency')),
            priority: 'medium',
            render: (row) => (row.currency_code ? <span>{row.currency_code}</span> : <SecondaryText value={null} />),
        },
        {
            key: 'default_price_term',
            ...sortHeader('default_price_term', t('defaultPriceTerm')),
            priority: 'low',
            render: (row) => (row.default_price_term ? <span>{row.default_price_term}</span> : <SecondaryText value={null} />),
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
                      render: (row: VendorItem) => (
                          <RowActions onEdit={() => router.visit(`/catalog/vendors/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('vendors')} />
            <MasterListPage
                exportType="vendors"
                title={tNav('vendors')}
                addLabel={t('createVendor')}
                onAdd={canEdit ? () => router.visit('/catalog/vendors/create') : undefined}
                filterBar={<MasterListToolbar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchVendors')} />}
            >
                <SmartTable
                    tableId="vendors"
                    title={tNav('vendors')}
                    count={vendors.total}
                    columns={columns}
                    rows={vendors.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noVendorsFound')}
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
                        router.delete(`/catalog/vendors/${deleteId}`, {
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
                {t('confirmDeleteVendor')}
            </FioriMessageBox>
        </AppLayout>
    );
}
