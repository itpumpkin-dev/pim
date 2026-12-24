import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { LiveSearchInput } from '@/components/list-report/live-search-input';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import { Button, Icon, ObjectStatus } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { BASE_URL, CategoryBindingDialog, type BindingPlatform, type GroupRow, type PlatformOption } from './category-binding-dialog';
import { Body, Caption } from './marketplace-ui';
import pm from './product-matching.module.css';

interface Props {
    groups: { data: GroupRow[]; current_page: number; last_page: number; total: number };
    platforms: PlatformOption[];
    filters: ServerTableFilters & { per_page: number };
}

const MAPPED_OPTIONS = [
    { value: 'mapped', label: 'แมพแล้ว' },
    { value: 'unmapped', label: 'ยังไม่แมพ' },
];

/**
 * ผูกหมวดหมู่สินค้า: every PIM product group (กลุ่มสินค้า) with its category on each marketplace —
 * จัดการ opens CategoryBindingDialog (MarketplaceCategoryBindingController).
 */
export default function CategoryBinding({ groups, platforms, filters }: Props) {
    const { t: tNav } = useTranslation('nav');
    const pageTitle = tNav('marketplaceCategoryBinding');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: pageTitle, href: BASE_URL },
    ];

    const [loading, setLoading] = useState(false);
    const [managing, setManaging] = useState<GroupRow | null>(null);
    const [saved, setSaved] = useState(false);
    const perPage = filters.per_page;
    const table = useServerTable(BASE_URL, filters, { per_page: perPage }, { onBusy: setLoading });

    const header = (key: string, type: 'text' | 'option' | 'date', options?: { value: string; label: string }[]) => ({
        sort: table.sortFor(key),
        filter: { ...table.filterFor(key, type, options), ...(type === 'option' ? { presence: false } : {}) },
    });

    const platformColumn = (p: PlatformOption): SmartTableColumn<GroupRow> => ({
        key: p.value,
        header: p.label,
        ...header(p.value, 'option', MAPPED_OPTIONS),
        priority: 'high',
        minWidth: 150,
        render: (row) => {
            const bound = row.bindings[p.value as BindingPlatform];
            return bound ? (
                <div className={pm.cellStack}>
                    <ObjectStatus state="Positive" icon={<Icon name="sys-enter-2" />}>
                        แมพแล้ว
                    </ObjectStatus>
                    {bound.name && <Caption>{bound.name}</Caption>}
                </div>
            ) : (
                <ObjectStatus state="Critical">ยังไม่แมพ</ObjectStatus>
            );
        },
    });

    const columns: SmartTableColumn<GroupRow>[] = [
        {
            key: 'name',
            header: 'กลุ่มสินค้า PIM',
            ...header('name', 'text'),
            priority: 'always',
            minWidth: 260,
            render: (row) => (
                <div className={pm.cellStack}>
                    <Body style={{ fontWeight: 600 }}>{row.name}</Body>
                    <Caption>
                        {row.code}
                        {row.category || row.subcategory ? ` · ${[row.category, row.subcategory].filter(Boolean).join(' > ')}` : ''}
                    </Caption>
                </div>
            ),
        },
        ...platforms.map(platformColumn),
        {
            key: 'manage',
            header: 'จัดการ',
            priority: 'always',
            minWidth: 110,
            render: (row) => (
                <Button
                    design="Transparent"
                    icon="action-settings"
                    onClick={(e) => {
                        e.stopPropagation();
                        setManaging(row);
                    }}
                >
                    จัดการ
                </Button>
            ),
        },
        {
            key: 'updated_at',
            header: 'แก้ไขล่าสุดเมื่อ',
            ...header('updated_at', 'date'),
            priority: 'medium',
            minWidth: 150,
            render: (row) => <Body>{row.updated_at ? formatDateTime(row.updated_at) : '—'}</Body>,
        },
        {
            key: 'updated_by',
            header: 'แก้ไขล่าสุดโดย',
            ...header('updated_by', 'text'),
            priority: 'medium',
            minWidth: 150,
            render: (row) => <Body>{row.updated_by ?? '—'}</Body>,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description="กลุ่มสินค้าของ PIM กับหมวดหมู่ที่ใช้บนแต่ละมาร์เกตเพลส — กด จัดการ เพื่อเลือกแพลตฟอร์มแล้วแมพหมวดหมู่ของแพลตฟอร์มนั้น"
            >
                <SmartTable<GroupRow>
                    tableId="marketplace-category-binding"
                    title="กลุ่มสินค้า PIM"
                    count={groups.total}
                    columns={columns}
                    rows={groups.data}
                    getRowKey={(row) => row.id}
                    rowHeight={56}
                    loading={loading}
                    emptyMessage="ไม่พบกลุ่มสินค้า"
                    actions={<LiveSearchInput value={table.search} onChange={table.setSearch} placeholder="ค้นหากลุ่มสินค้า / รหัส" />}
                    toolbarEnd={
                        <ListPager
                            currentPage={groups.current_page}
                            lastPage={groups.last_page}
                            onPageChange={table.goToPage}
                            perPage={perPage}
                            perPageOptions={[25, 50, 100]}
                            onPerPageChange={(next) => table.reload({ per_page: next })}
                        />
                    }
                />
            </ListReportPage>
            <CategoryBindingDialog
                group={managing}
                platforms={platforms}
                onSaved={(group) => {
                    setManaging(group);
                    setSaved(true);
                }}
                onClose={() => {
                    setManaging(null);
                    // the row's status and แก้ไขล่าสุด changed
                    if (saved) {
                        setSaved(false);
                        router.reload({ only: ['groups'] });
                    }
                }}
            />
        </AppLayout>
    );
}
