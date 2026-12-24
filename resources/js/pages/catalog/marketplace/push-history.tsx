import { FioriMessageStrip } from '@/components/fiori-form';
import { type SmartTableColumnFilter } from '@/components/list-report/column-header-filter';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import { Button, FilterGroupItem, Option, OptionGroup, Select, Tag } from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { formatDateTime, PlatformBadge, type Platform } from './listing-sync-ui';
import { Body, Caption, TONE_TEXT } from './marketplace-ui';
import pm from './product-matching.module.css';

type PushAction = 'push' | 'deactivate' | 'delete';
type PushStatus = 'queued' | 'processing' | 'completed' | 'failed';
type PushTrigger = 'manual' | 'auto';

interface PushRow {
    id: number;
    product_id: number;
    open_product_id: number;
    sku: string | null;
    name: string | null;
    shop_id: number;
    shop_name: string | null;
    platform: Platform | null;
    platform_label: string | null;
    action: PushAction;
    status: PushStatus;
    message: string | null;
    /** null = auto-sync */
    user: string | null;
    created_at: string | null;
    updated_at: string | null;
}

interface Filters extends ServerTableFilters {
    search: string;
    platform: Platform | '';
    shop_id: number | null;
    action: PushAction | '';
    status: PushStatus | '';
    trigger: PushTrigger | '';
    per_page: number;
}

interface Props {
    jobs: { data: PushRow[]; current_page: number; last_page: number; per_page: number; total: number };
    shops: { id: number; name: string; platform: Platform; platform_label: string }[];
    platforms: { value: Platform; label: string }[];
    filters: Filters;
}

const PAGE_URL = '/catalog/marketplace/push-history';
const PRODUCT_MAPPING_URL = '/catalog/marketplace/product-mapping';
const PER_PAGE = [25, 50, 100];

const ACTION_LABEL: Record<PushAction, string> = { push: 'แชร์ / อัปเดต', deactivate: 'ปิดการขาย', delete: 'ลบออกจากร้าน' };
const ACTION_DESIGN: Record<PushAction, 'Information' | 'Critical' | 'Negative'> = {
    push: 'Information',
    deactivate: 'Critical',
    delete: 'Negative',
};
const STATUS_LABEL: Record<PushStatus, string> = { queued: 'รอคิว', processing: 'กำลังส่ง', completed: 'สำเร็จ', failed: 'ล้มเหลว' };
const STATUS_DESIGN: Record<PushStatus, 'Information' | 'Positive' | 'Negative'> = {
    queued: 'Information',
    processing: 'Information',
    completed: 'Positive',
    failed: 'Negative',
};
const TRIGGER_LABEL: Record<PushTrigger, string> = { manual: 'ผู้ใช้กดส่ง', auto: 'ระบบอัตโนมัติ' };

/** the platform's own Product Mapping object page, opened on this product (same link as the Product Mapping list) */
const objectPageUrl = (row: PushRow) =>
    `/catalog/marketplace/${row.platform}/products?search=${encodeURIComponent(row.sku ?? '')}&open=${row.open_product_id}`;

const isPending = (row: PushRow) => row.status === 'queued' || row.status === 'processing';

/** polling stops for rows older than this — a row left 'queued' by a stopped queue worker would otherwise keep it going forever */
const POLL_WINDOW_MS = 30 * 60 * 1000;
const isRecentlyPending = (row: PushRow) => isPending(row) && !!row.created_at && Date.now() - new Date(row.created_at).getTime() < POLL_WINDOW_MS;

/**
 * "ประวัติการแชร์สินค้า": every push / deactivate / delete of a PIM product to a marketplace shop,
 * newest first — by search (SKU / name) / platform / shop / action / status / trigger. While a row
 * is still queued or being sent, the table refreshes itself every few seconds.
 * See MarketplacePushHistoryController.
 */
export default function PushHistory({ jobs, shops, platforms, filters }: Props) {
    const { t: tNav } = useTranslation('nav');
    // the same name as its menu item
    const pageTitle = tNav('pushHistory');

    // busy only for the user's own visits (filter / page) — the background polling below must not
    // flash the table's busy state every few seconds
    const [loading, setLoading] = useState(false);
    // search, the column header filters and sort; the FilterBar filters and page size ride along
    const table = useServerTable(
        PAGE_URL,
        filters,
        {
            platform: filters.platform || undefined,
            shop_id: filters.shop_id ?? undefined,
            action: filters.action || undefined,
            status: filters.status || undefined,
            trigger: filters.trigger || undefined,
            per_page: filters.per_page,
        },
        { onBusy: setLoading },
    );

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: pageTitle, href: PAGE_URL },
    ];

    type BarFilters = Pick<Filters, 'platform' | 'shop_id' | 'action' | 'status' | 'trigger' | 'per_page'>;
    const visit = (overrides: Partial<BarFilters> & { page?: number }) => {
        if (overrides.page && Object.keys(overrides).length === 1) {
            table.goToPage(overrides.page);
            return;
        }
        const next = { ...filters, ...overrides };
        table.reload({
            platform: next.platform || undefined,
            shop_id: next.shop_id ?? undefined,
            action: next.action || undefined,
            status: next.status || undefined,
            trigger: next.trigger || undefined,
            per_page: next.per_page,
        });
    };

    const sortHeader = (
        field: string,
        label: string,
        filter: SmartTableColumnFilter['type'] = 'text',
        options?: SmartTableColumnFilter['options'],
    ) => ({
        key: field,
        header: label,
        sort: table.sortFor(field),
        filter: table.filterFor(field, filter, options),
    });
    const labelOptions = (labels: Record<string, string>) => Object.entries(labels).map(([value, label]) => ({ value, label }));

    // a row queued / being sent in the last 30 minutes → reload just the rows every 5s until none is
    const hasPending = jobs.data.some(isRecentlyPending);
    useEffect(() => {
        if (!hasPending) return;
        const timer = window.setInterval(() => router.reload({ only: ['jobs'] }), 5000);
        return () => window.clearInterval(timer);
    }, [hasPending]);

    const columns: SmartTableColumn<PushRow>[] = [
        {
            ...sortHeader('time', 'เวลา', 'date'),
            priority: 'always',
            minWidth: 150,
            render: (row) => (
                <div className={pm.cellStack}>
                    <Body>{formatDateTime(row.created_at)}</Body>
                    {!isPending(row) && row.updated_at && row.updated_at !== row.created_at && (
                        <Caption>เสร็จ {formatDateTime(row.updated_at)}</Caption>
                    )}
                </div>
            ),
        },
        {
            ...sortHeader('product', 'สินค้า'),
            filter: { ...table.filterFor('product', 'text'), presence: false },
            priority: 'always',
            minWidth: 240,
            render: (row) => (
                <div className={pm.cellStack}>
                    <Body style={{ fontWeight: 600 }}>{row.name ?? row.sku ?? `สินค้า #${row.product_id}`}</Body>
                    {row.sku && <Caption mono>{row.sku}</Caption>}
                </div>
            ),
        },
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            filter: { ...table.filterFor('platform', 'option', platforms), presence: false },
            priority: 'medium',
            minWidth: 110,
            render: (row) => <PlatformBadge platform={row.platform} label={row.platform_label} />,
        },
        {
            ...sortHeader(
                'shop',
                'ร้าน',
                'option',
                shops.map((shop) => ({ value: String(shop.id), label: shop.name })),
            ),
            priority: 'high',
            minWidth: 150,
            render: (row) => <Body>{row.shop_name ?? `ร้าน #${row.shop_id}`}</Body>,
        },
        {
            ...sortHeader('action', 'การกระทำ', 'option', labelOptions(ACTION_LABEL)),
            priority: 'high',
            minWidth: 120,
            render: (row) => (
                <Tag design={ACTION_DESIGN[row.action] ?? 'Information'} hideStateIcon>
                    {ACTION_LABEL[row.action] ?? row.action}
                </Tag>
            ),
        },
        {
            ...sortHeader('status', 'สถานะ', 'option', labelOptions(STATUS_LABEL)),
            priority: 'high',
            minWidth: 110,
            render: (row) => <Tag design={STATUS_DESIGN[row.status] ?? 'Information'}>{STATUS_LABEL[row.status] ?? row.status}</Tag>,
        },
        {
            ...sortHeader('user', 'ส่งโดย'),
            priority: 'medium',
            minWidth: 130,
            render: (row) => (row.user ? <Body>{row.user}</Body> : <Caption>{TRIGGER_LABEL.auto}</Caption>),
        },
        {
            ...sortHeader('message', 'ผล'),
            priority: 'low',
            minWidth: 280,
            render: (row) =>
                row.message ? <span style={row.status === 'failed' ? { color: TONE_TEXT.error } : undefined}>{row.message}</span> : <span>—</span>,
        },
    ];

    const activeCount =
        (filters.platform ? 1 : 0) + (filters.shop_id ? 1 : 0) + (filters.action ? 1 : 0) + (filters.status ? 1 : 0) + (filters.trigger ? 1 : 0);
    const shopsOfPlatform = filters.platform ? shops.filter((s) => s.platform === filters.platform) : shops;
    const standard = { platform: '', shop_id: null, action: '', status: '', trigger: '' };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description="ทุกครั้งที่ส่งสินค้าจาก PIM ขึ้นร้านบนมาร์เก็ตเพลส (แชร์ / อัปเดต / ปิดการขาย / ลบ) ทั้งที่ผู้ใช้กดส่งเองและที่ระบบส่งอัตโนมัติ — คลิกแถวเพื่อเปิดหน้า Map สินค้าของแพลตฟอร์มนั้น"
                actions={
                    <Button design="Transparent" icon="chain-link" onClick={() => router.visit(PRODUCT_MAPPING_URL)}>
                        {tNav('productCategoryMapping')}
                    </Button>
                }
                filterBar={
                    <SearchFilterBar
                        id="marketplace-push-history"
                        search={table.search}
                        onSearchChange={table.setSearch}
                        searchPlaceholder="ค้นหา SKU หรือชื่อสินค้า..."
                        activeCount={activeCount}
                        onClear={() => visit({ platform: '', shop_id: null, action: '', status: '', trigger: '', page: 1 })}
                        variantValue={{
                            platform: filters.platform,
                            shop_id: filters.shop_id,
                            action: filters.action,
                            status: filters.status,
                            trigger: filters.trigger,
                        }}
                        variantStandard={standard}
                        onApplyVariant={(v) =>
                            visit({
                                platform: typeof v.platform === 'string' ? (v.platform as Platform | '') : '',
                                shop_id: typeof v.shop_id === 'number' ? v.shop_id : null,
                                action: typeof v.action === 'string' ? (v.action as Filters['action']) : '',
                                status: typeof v.status === 'string' ? (v.status as Filters['status']) : '',
                                trigger: typeof v.trigger === 'string' ? (v.trigger as Filters['trigger']) : '',
                                page: 1,
                            })
                        }
                        filters={
                            <>
                                <FilterGroupItem filterKey="platform" label="แพลตฟอร์ม" active={filters.platform !== ''}>
                                    <Select
                                        value={filters.platform}
                                        accessibleName="แพลตฟอร์ม"
                                        onChange={(e) => {
                                            const platform = (e.detail.selectedOption.value ?? '') as Platform | '';
                                            const keepShop = shops.some((s) => s.id === filters.shop_id && (!platform || s.platform === platform));
                                            visit({ platform, shop_id: keepShop ? filters.shop_id : null, page: 1 });
                                        }}
                                    >
                                        <Option value="">ทุกแพลตฟอร์ม</Option>
                                        {platforms.map((p) => (
                                            <Option key={p.value} value={p.value}>
                                                {p.label}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="shop_id" label="ร้าน" active={filters.shop_id !== null}>
                                    <Select
                                        value={filters.shop_id ? String(filters.shop_id) : ''}
                                        accessibleName="ร้าน"
                                        onChange={(e) => visit({ shop_id: Number(e.detail.selectedOption.value) || null, page: 1 })}
                                    >
                                        <Option value="">ทุกร้าน</Option>
                                        {platforms
                                            .filter((p) => !filters.platform || p.value === filters.platform)
                                            .map((p) => (
                                                <OptionGroup key={p.value} headerText={p.label}>
                                                    {shopsOfPlatform
                                                        .filter((s) => s.platform === p.value)
                                                        .map((s) => (
                                                            <Option key={s.id} value={String(s.id)}>
                                                                {s.name}
                                                            </Option>
                                                        ))}
                                                </OptionGroup>
                                            ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="action" label="การกระทำ" active={filters.action !== ''}>
                                    <Select
                                        value={filters.action}
                                        accessibleName="การกระทำ"
                                        onChange={(e) => visit({ action: (e.detail.selectedOption.value ?? '') as Filters['action'], page: 1 })}
                                    >
                                        <Option value="">ทุกการกระทำ</Option>
                                        {(Object.keys(ACTION_LABEL) as PushAction[]).map((action) => (
                                            <Option key={action} value={action}>
                                                {ACTION_LABEL[action]}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="status" label="สถานะ" active={filters.status !== ''}>
                                    <Select
                                        value={filters.status}
                                        accessibleName="สถานะ"
                                        onChange={(e) => visit({ status: (e.detail.selectedOption.value ?? '') as Filters['status'], page: 1 })}
                                    >
                                        <Option value="">ทุกสถานะ</Option>
                                        {(Object.keys(STATUS_LABEL) as PushStatus[]).map((status) => (
                                            <Option key={status} value={status}>
                                                {STATUS_LABEL[status]}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="trigger" label="ส่งโดย" active={filters.trigger !== ''}>
                                    <Select
                                        value={filters.trigger}
                                        accessibleName="ส่งโดย"
                                        onChange={(e) => visit({ trigger: (e.detail.selectedOption.value ?? '') as Filters['trigger'], page: 1 })}
                                    >
                                        <Option value="">ทั้งหมด</Option>
                                        {(Object.keys(TRIGGER_LABEL) as PushTrigger[]).map((trigger) => (
                                            <Option key={trigger} value={trigger}>
                                                {TRIGGER_LABEL[trigger]}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                            </>
                        }
                    />
                }
            >
                {shops.length === 0 ? (
                    <FioriMessageStrip severity="information">ไม่มีร้านที่คุณมีสิทธิ์เข้าถึง</FioriMessageStrip>
                ) : (
                    <SmartTable<PushRow>
                        tableId="marketplace-push-history"
                        title="การแชร์สินค้า"
                        count={jobs.total}
                        columns={columns}
                        rows={jobs.data}
                        getRowKey={(row) => row.id}
                        rowHeight={56}
                        loading={loading}
                        animateRows
                        onRowClick={(row) => row.platform && router.visit(objectPageUrl(row))}
                        rowHighlight={(row) => (row.status === 'failed' ? 'Negative' : isPending(row) ? 'Information' : 'None')}
                        emptyMessage="ยังไม่มีประวัติการแชร์สินค้าที่ตรงตามเงื่อนไข"
                        toolbarEnd={
                            <ListPager
                                currentPage={jobs.current_page}
                                lastPage={jobs.last_page}
                                onPageChange={(page) => visit({ page })}
                                perPage={filters.per_page}
                                perPageOptions={PER_PAGE}
                                onPerPageChange={(value) => visit({ per_page: PER_PAGE.includes(value) ? value : 25, page: 1 })}
                            />
                        }
                    />
                )}
            </ListReportPage>
        </AppLayout>
    );
}
