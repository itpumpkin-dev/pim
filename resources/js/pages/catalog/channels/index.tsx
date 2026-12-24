import { SalesChannelSectionTabs } from '@/components/catalog/sales-channel-section-tabs';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FilterValue, type GridColumn } from '@/components/grid-filter-drawer';
import { GridFilterBar } from '@/components/list-report/grid-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { Label, Text } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage, MasterPagination, RowActions, StrongText } from '../master-crud';

interface ChannelItem {
    id: number;
    code: string;
    name: string | null;
    root_category_id: number | null;
    rootCategory?: { id: number; name: string } | null;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    channels: PaginatedData<ChannelItem>;
    filters: ServerTableFilters & { filters?: Record<string, FilterValue> };
    filterColumns: Record<string, GridColumn>;
}

export default function ChannelIndex({ channels, filters, filterColumns }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' },
        { title: tNav('channels'), href: '/catalog/channels' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('channels.create_channels');
    const canEdit = permissions.includes('channels.edit_channels');
    const canDelete = permissions.includes('channels.delete_channels');

    const [deleteChannelId, setDeleteChannelId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [activeFilters, setActiveFilters] = useState<Record<string, FilterValue>>(filters.filters ?? {});
    const table = useServerTable('/catalog/channels', filters, { filters: activeFilters });

    const applyFilters = (next: Record<string, FilterValue>) => {
        setActiveFilters(next);
        table.reload({ filters: next });
    };

    // the header menu: sort and filter, on the server over every row (TableQuery)
    const sortHeader = (field: string, label: string) => ({ header: label, sort: table.sortFor(field), filter: table.filterFor(field, 'text') });

    // ลำดับการซ่อน/แสดงคอลัมน์เมื่อจอเล็กลง (ตามสไตล์ SAP Fiori responsive table):
    // ชื่อช่องทาง (name) กับปุ่ม action ของแถวจะยังโชว์อยู่แม้จอมือถือแคบๆ
    // รองลงมาคือ code แล้วก็ root category ที่ลิงก์ไว้
    // ส่วน id จะถูกซ่อนก่อนเพื่อนเพราะมีประโยชน์น้อยสุดตอนดูเร็วๆ
    const columns: SmartTableColumn<ChannelItem>[] = [
        {
            key: 'id',
            ...sortHeader('id', 'ID'),
            priority: 'low',
            render: (row) => <Text>{row.id}</Text>,
        },
        {
            key: 'code',
            ...sortHeader('code', t('code')),
            priority: 'high',
            render: (row) => <Text>{row.code}</Text>,
        },
        {
            key: 'name',
            ...sortHeader('name', t('name')),
            priority: 'always',
            render: (row) => <StrongText>{row.name || '-'}</StrongText>,
        },
        {
            key: 'rootCategory',
            ...sortHeader('rootCategory', t('rootCategoryOptional')),
            priority: 'medium',
            render: (row) =>
                row.rootCategory ? (
                    <Text>{row.rootCategory.name}</Text>
                ) : (
                    <Label showColon={false} style={{ fontStyle: 'italic' }}>
                        {t('noRootCategory')}
                    </Label>
                ),
        },
        ...(canEdit || canDelete
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: ChannelItem) => (
                          <RowActions
                              onEdit={canEdit ? () => router.visit(`/catalog/channels/${row.id}/edit`) : undefined}
                              onDelete={canDelete ? () => setDeleteChannelId(row.id) : undefined}
                          />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('channels')} />
            <MasterListPage
                before={<SalesChannelSectionTabs active="channels" />}
                title={tNav('channels')}
                addLabel={t('createChannel')}
                onAdd={canCreate ? () => router.visit('/catalog/channels/create') : undefined}
                filterBar={
                    <GridFilterBar
                        columns={filterColumns}
                        value={activeFilters}
                        onApply={applyFilters}
                        search={table.search}
                        onSearchChange={table.setSearch}
                        searchPlaceholder={t('searchChannels')}
                        t={t}
                    />
                }
            >
                <SmartTable
                    tableId="channels"
                    title={tNav('channels')}
                    count={channels.total}
                    columns={columns}
                    rows={channels.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={t('noChannelsFound')}
                    toolbarEnd={
                        channels.last_page > 1 && (
                            <MasterPagination
                                currentPage={channels.current_page}
                                lastPage={channels.last_page}
                                label={tGrid('pageOf', { lastPage: channels.last_page })}
                                onPageChange={table.goToPage}
                            />
                        )
                    }
                />
            </MasterListPage>

            <FioriMessageBox
                open={deleteChannelId !== null}
                onCancel={() => setDeleteChannelId(null)}
                onConfirm={() => {
                    if (deleteChannelId !== null) {
                        setDeleting(true);
                        router.delete(`/catalog/channels/${deleteChannelId}`, {
                            onSuccess: () => setDeleteChannelId(null),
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
                {t('confirmDeleteChannel')}
            </FioriMessageBox>
        </AppLayout>
    );
}
