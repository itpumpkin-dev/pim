import { FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage, MasterListToolbar, MasterPagination, RowActions, SecondaryText, StrongText, masterStyles } from '../master-crud';

interface CurrencyItem {
    id: number;
    code: string;
    name: string;
    exchange_rate: string;
    channels_count: number;
    vendors_count: number;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    currencies: PaginatedData<CurrencyItem>;
    filters: ServerTableFilters;
}

export default function CurrencyIndex({ currencies, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEdit = permissions.includes('currencies.edit_currencies');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('currencies'), href: '/catalog/currencies' },
    ];

    const table = useServerTable('/catalog/currencies', filters);
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);

    const currentPage = currencies.current_page ?? 1;
    const lastPage = currencies.last_page ?? 1;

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

    const columns: SmartTableColumn<CurrencyItem>[] = [
        {
            key: 'code',
            ...sortHeader('code', t('currencyCode')),
            popinText: t('currencyCode'),
            priority: 'always',
            render: (row) => <StrongText>{row.code}</StrongText>,
        },
        {
            key: 'name',
            ...sortHeader('name', t('currencyName')),
            popinText: t('currencyName'),
            priority: 'always',
            render: (row) => <SecondaryText value={row.name} />,
        },
        {
            key: 'exchange_rate',
            ...sortHeader('exchange_rate', t('currencyExchangeRate')),
            popinText: t('currencyExchangeRate'),
            priority: 'medium',
            align: 'right',
            render: (row) => <SecondaryText value={row.exchange_rate} />,
        },
        {
            key: 'channels_count',
            ...sortHeader('channels_count', tNav('channels'), null),
            priority: 'medium',
            align: 'right',
            render: (row) => (row.channels_count ? <span>{row.channels_count}</span> : <span className={masterStyles.dash}>0</span>),
        },
        {
            key: 'vendors_count',
            ...sortHeader('vendors_count', tNav('vendors'), null),
            priority: 'medium',
            align: 'right',
            render: (row) => (row.vendors_count ? <span>{row.vendors_count}</span> : <span className={masterStyles.dash}>0</span>),
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: CurrencyItem) => (
                          <RowActions onEdit={() => router.visit(`/catalog/currencies/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('currencies')} />
            <MasterListPage
                exportType="currencies"
                title={tNav('currencies')}
                addLabel={t('createCurrency')}
                onAdd={canEdit ? () => router.visit('/catalog/currencies/create') : undefined}
                filterBar={<MasterListToolbar search={table.search} onSearchChange={table.setSearch} searchPlaceholder={t('searchCurrencies')} />}
            >
                <SmartTable
                    tableId="currencies"
                    title={tNav('currencies')}
                    count={currencies.total}
                    columns={columns}
                    rows={currencies.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noCurrenciesFound')}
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
                        router.delete(`/catalog/currencies/${deleteId}`, {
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
                {t('confirmDeleteCurrency')}
                {(() => {
                    const target = currencies.data.find((c) => c.id === deleteId);
                    const inUse = (target?.channels_count ?? 0) + (target?.vendors_count ?? 0);
                    if (!inUse) return null;
                    return (
                        <FioriMessageStrip severity="warning" style={{ marginTop: '0.75rem' }}>
                            {t('currencyInUseWarning', { channels: target?.channels_count ?? 0, vendors: target?.vendors_count ?? 0 })}
                        </FioriMessageStrip>
                    );
                })()}
            </FioriMessageBox>
        </AppLayout>
    );
}
