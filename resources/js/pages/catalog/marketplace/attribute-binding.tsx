import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { LiveSearchInput } from '@/components/list-report/live-search-input';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import { Button, Icon, ObjectStatus } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { BASE_URL, PlatformAttributeDialog, type PlatformAttributeRow, type PlatformOption } from './attribute-binding-dialog';
import { Body, Caption } from './marketplace-ui';
import pm from './product-matching.module.css';

interface Props {
    rows: { data: PlatformAttributeRow[]; current_page: number; last_page: number; total: number };
    platforms: PlatformOption[];
    /** the platform attributes' types, for the ประเภท filter */
    types: string[];
    filters: ServerTableFilters & { per_page: number };
}

const MAPPED_OPTIONS = [
    { value: 'mapped', label: 'แมพแล้ว' },
    { value: 'unmapped', label: 'ยังไม่แมพ' },
];

/**
 * ผูกแอตทริบิวต์สินค้า: the marketplaces' attributes — of each platform category bound to a PIM
 * product group (fetched when ผูกหมวดหมู่สินค้า saves it), WooCommerce's for every category — with
 * the PIM attribute that feeds each; จัดการ opens PlatformAttributeDialog
 * (MarketplaceAttributeBindingController).
 */
export default function AttributeBinding({ rows, platforms, types, filters }: Props) {
    const { t: tNav } = useTranslation('nav');
    const pageTitle = tNav('marketplaceAttributeBinding');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: pageTitle, href: BASE_URL },
    ];

    const [loading, setLoading] = useState(false);
    const [managing, setManaging] = useState<PlatformAttributeRow | null>(null);
    const [saved, setSaved] = useState(false);
    const perPage = filters.per_page;
    const table = useServerTable(BASE_URL, filters, { per_page: perPage }, { onBusy: setLoading });
    const platformLabel = (value: string) => platforms.find((p) => p.value === value)?.label ?? value;

    const header = (key: string, type: 'text' | 'option', options?: { value: string; label: string }[]) => ({
        sort: table.sortFor(key),
        filter: { ...table.filterFor(key, type, options), ...(type === 'option' ? { presence: false } : {}) },
    });

    const columns: SmartTableColumn<PlatformAttributeRow>[] = [
        {
            key: 'attribute',
            header: 'แอตทริบิวต์มาร์เกตเพลส',
            ...header('attribute', 'text'),
            priority: 'always',
            minWidth: 260,
            render: (row) => (
                <div className={pm.cellStack}>
                    <div style={{ display: 'flex', alignItems: 'center', gap: '0.375rem' }}>
                        <Body style={{ fontWeight: 600 }}>{row.attribute_name}</Body>
                        {row.mandatory && <ObjectStatus state="Critical">บังคับ</ObjectStatus>}
                    </div>
                    <Caption mono>{row.attribute_key}</Caption>
                </div>
            ),
        },
        {
            key: 'type',
            header: 'ประเภท',
            ...header(
                'type',
                'option',
                types.map((type) => ({ value: type, label: type })),
            ),
            priority: 'medium',
            minWidth: 150,
            render: (row) => <Body>{row.type ?? '—'}</Body>,
        },
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            ...header(
                'platform',
                'option',
                platforms.map((p) => ({ value: p.value, label: p.label })),
            ),
            priority: 'high',
            minWidth: 120,
            render: (row) => <Body>{platformLabel(row.platform)}</Body>,
        },
        {
            key: 'category',
            header: 'หมวดหมู่มาร์เกตเพลส',
            ...header('category', 'text'),
            priority: 'high',
            minWidth: 220,
            render: (row) =>
                row.category ? (
                    <div className={pm.cellStack}>
                        <Body>{row.category.name}</Body>
                        {row.category.parent && <Caption>{row.category.parent}</Caption>}
                    </div>
                ) : (
                    <Caption>ทุกหมวดหมู่</Caption>
                ),
        },
        {
            key: 'pim',
            header: 'แอตทริบิวต์ PIM',
            ...header('pim', 'option', MAPPED_OPTIONS),
            priority: 'always',
            minWidth: 220,
            render: (row) =>
                row.pim.length > 0 ? (
                    <div className={pm.cellStack}>
                        <ObjectStatus state="Positive" icon={<Icon name="sys-enter-2" />}>
                            แมพแล้ว
                        </ObjectStatus>
                        <Caption>{row.pim.map((p) => p.name).join(', ')}</Caption>
                    </div>
                ) : (
                    <ObjectStatus state="Critical">ยังไม่แมพ</ObjectStatus>
                ),
        },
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
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description="แอตทริบิวต์ของแต่ละมาร์เกตเพลส ตามหมวดหมู่ที่ผูกไว้ที่หน้า ผูกหมวดหมู่สินค้า — กด จัดการ เพื่อเลือกแอตทริบิวต์ PIM ที่ส่งค่าไป"
            >
                <SmartTable<PlatformAttributeRow>
                    tableId="marketplace-attribute-binding-platform"
                    title="แอตทริบิวต์มาร์เกตเพลส"
                    count={rows.total}
                    columns={columns}
                    rows={rows.data}
                    getRowKey={(row) => row.key}
                    rowHeight={56}
                    loading={loading}
                    emptyMessage="ไม่พบแอตทริบิวต์ — ผูกหมวดหมู่ที่หน้า ผูกหมวดหมู่สินค้า แล้วระบบจะดึงแอตทริบิวต์ของหมวดนั้นมาให้"
                    actions={
                        <LiveSearchInput
                            value={table.search}
                            onChange={table.setSearch}
                            placeholder="ค้นหาแอตทริบิวต์ / หมวดหมู่ / แอตทริบิวต์ PIM"
                        />
                    }
                    toolbarEnd={
                        <ListPager
                            currentPage={rows.current_page}
                            lastPage={rows.last_page}
                            onPageChange={table.goToPage}
                            perPage={perPage}
                            perPageOptions={[25, 50, 100]}
                            onPerPageChange={(next) => table.reload({ per_page: next })}
                        />
                    }
                />
            </ListReportPage>
            <PlatformAttributeDialog
                row={managing}
                platforms={platforms}
                onSaved={(row) => {
                    setManaging(row);
                    setSaved(true);
                }}
                onClose={() => {
                    setManaging(null);
                    // the row's status and แก้ไขล่าสุด changed
                    if (saved) {
                        setSaved(false);
                        router.reload({ only: ['rows'] });
                    }
                }}
            />
        </AppLayout>
    );
}
