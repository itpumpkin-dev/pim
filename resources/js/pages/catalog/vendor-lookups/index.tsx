import { FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { SmartTable } from '@/components/list-report/smart-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Tag } from '@ui5/webcomponents-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage, MasterListToolbar, MasterPagination, RowActions, SecondaryText, StrongText, masterStyles } from '../master-crud';

export interface VendorLookup {
    /** catalog.vendorLookups.{kind}.* texts */
    kind: 'paymentTypes' | 'businessTypes';
    url: string;
    /** permission resource, e.g. vendor_payment_types */
    resource: string;
}

interface LookupItem {
    id: number;
    code: string;
    name: string;
    description: string | null;
    sort_order: number;
    is_active: boolean;
    vendors_count: number;
}

interface Props {
    lookup: VendorLookup;
    items: { data: LookupItem[]; current_page: number; last_page: number; total: number };
    filters: { search?: string; sort?: string; dir?: string };
}

/**
 * "งานตั้งค่าข้อมูลด้านเวนเดอร์" list — รายการประเภทการชำระเงิน / ประเภทธุรกิจของเวนเดอร์
 * (VendorLookupController): the code lists the vendor form's selects take their options from.
 */
export default function VendorLookupIndex({ lookup, items, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');
    const k = (key: string) => t(`vendorLookups.${lookup.kind}.${key}`);
    const c = (key: string, options?: Record<string, unknown>) => t(`vendorLookups.${key}`, options);

    const permissions = usePage<SharedData>().props.auth.permissions || [];
    const canEdit = permissions.includes(`${lookup.resource}.edit_${lookup.resource}`);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('vendors'), href: '/catalog/vendors' },
        { title: k('title'), href: lookup.url },
    ];

    const [search, setSearch] = useState(filters.search ?? '');
    const [sortField, setSortField] = useState(filters.sort ?? 'sort_order');
    const [sortDir, setSortDir] = useState<'asc' | 'desc'>(filters.dir === 'desc' ? 'desc' : 'asc');
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const firstRender = useRef(true);

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timeout = setTimeout(() => {
            router.get(lookup.url, { search, sort: sortField, dir: sortDir }, { preserveState: true, replace: true });
        }, 300);
        return () => clearTimeout(timeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const goToPage = (page: number) => router.get(lookup.url, { search, page, sort: sortField, dir: sortDir }, { preserveState: true });

    const handleSort = (field: string) => {
        const nextDir: 'asc' | 'desc' = sortField === field && sortDir === 'asc' ? 'desc' : 'asc';
        setSortField(field);
        setSortDir(nextDir);
        router.get(lookup.url, { search, sort: field, dir: nextDir }, { preserveState: true });
    };

    const sortHeader = (field: string, label: string) => ({
        header: label,
        popinText: label,
        sort: { active: sortField === field, direction: sortDir, onSort: () => handleSort(field) },
    });

    const columns: FioriResponsiveColumn<LookupItem>[] = [
        { key: 'code', ...sortHeader('code', c('code')), priority: 'always', render: (row) => <StrongText>{row.code}</StrongText> },
        { key: 'name', ...sortHeader('name', c('name')), priority: 'always', render: (row) => <SecondaryText value={row.name} /> },
        {
            key: 'description',
            header: c('description'),
            priority: 'low',
            render: (row) =>
                row.description ? <SecondaryText value={row.description} maxWidth={320} /> : <span className={masterStyles.dash}>—</span>,
        },
        {
            key: 'vendors_count',
            ...sortHeader('vendors_count', c('vendorsCount')),
            priority: 'medium',
            align: 'right',
            render: (row) => (row.vendors_count ? <span>{row.vendors_count}</span> : <span className={masterStyles.dash}>0</span>),
        },
        {
            key: 'sort_order',
            ...sortHeader('sort_order', c('sortOrder')),
            priority: 'low',
            align: 'right',
            render: (row) => <span>{row.sort_order}</span>,
        },
        {
            key: 'is_active',
            ...sortHeader('is_active', c('status')),
            priority: 'medium',
            render: (row) => (
                <Tag design={row.is_active ? 'Positive' : 'Neutral'} hideStateIcon>
                    {row.is_active ? c('active') : c('inactive')}
                </Tag>
            ),
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: LookupItem) => (
                          <RowActions onEdit={() => router.visit(`${lookup.url}/${row.id}/edit`)} onDelete={() => setDeleteId(row.id)} />
                      ),
                  },
              ]
            : []),
    ];

    const target = items.data.find((row) => row.id === deleteId);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={k('title')} />
            <MasterListPage
                title={k('title')}
                intro={k('intro')}
                addLabel={k('create')}
                onAdd={canEdit ? () => router.visit(`${lookup.url}/create`) : undefined}
                filterBar={<MasterListToolbar search={search} onSearchChange={setSearch} searchPlaceholder={k('search')} />}
            >
                <SmartTable
                    tableId={`vendor-lookups-${lookup.kind}`}
                    title={k('title')}
                    count={items.total}
                    columns={columns}
                    rows={items.data}
                    getRowKey={(row) => row.id}
                    onRowClick={canEdit ? (row) => router.visit(`${lookup.url}/${row.id}/edit`) : undefined}
                    emptyMessage={search ? c('noMatch') : k('empty')}
                    toolbarEnd={
                        <MasterPagination
                            currentPage={items.current_page ?? 1}
                            lastPage={items.last_page ?? 1}
                            label={tGrid('pageOf', { lastPage: items.last_page ?? 1 })}
                            onPageChange={goToPage}
                        />
                    }
                />
            </MasterListPage>

            <FioriMessageBox
                open={deleteId !== null}
                onCancel={() => setDeleteId(null)}
                onConfirm={() => {
                    if (deleteId === null) return;
                    setDeleting(true);
                    router.delete(`${lookup.url}/${deleteId}`, {
                        preserveScroll: true,
                        onSuccess: () => setDeleteId(null),
                        onFinish: () => setDeleting(false),
                    });
                }}
                title={tGrid('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={tGrid('delete')}
                cancelLabel={tGrid('cancel')}
                confirmLoading={deleting}
                confirmDisabled={(target?.vendors_count ?? 0) > 0}
            >
                {c('deleteConfirm', { code: target?.code ?? '' })}
                {target && target.vendors_count > 0 && (
                    <FioriMessageStrip severity="warning" style={{ marginTop: '0.75rem' }}>
                        {c('inUseWarning', { count: target.vendors_count })}
                    </FioriMessageStrip>
                )}
            </FioriMessageBox>
        </AppLayout>
    );
}
