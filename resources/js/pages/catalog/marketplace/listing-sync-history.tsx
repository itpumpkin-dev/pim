import { FioriMessageStrip } from '@/components/fiori-form';
import { type SmartTableColumnFilter } from '@/components/list-report/column-header-filter';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { type ServerTableFilters, useServerTable } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import { FilterGroupItem, Option, OptionGroup, Select } from '@ui5/webcomponents-react';

import {
    formatDateTime,
    formatDuration,
    LISTING_SYNC_HISTORY_URL,
    LISTING_SYNC_URL,
    ListingSyncTabs,
    type Platform,
    PlatformBadge,
    RUN_STATUS_LABEL,
    RunResult,
    RunStatusTag,
    type SyncRun,
    TRIGGER_LABEL,
} from './listing-sync-ui';
import { Body, Caption } from './marketplace-ui';
import pm from './product-matching.module.css';

interface RunRow extends SyncRun {
    shop_id: number;
    shop_name: string | null;
    platform: Platform | null;
    platform_label: string | null;
}

interface Filters extends ServerTableFilters {
    platform: Platform | '';
    shop_id: number | null;
    status: SyncRun['status'] | '';
    trigger: SyncRun['trigger'] | '';
    per_page: number;
}

interface Props {
    runs: { data: RunRow[]; current_page: number; last_page: number; per_page: number; total: number };
    shops: { id: number; name: string; platform: Platform; platform_label: string }[];
    platforms: { value: Platform; label: string }[];
    filters: Filters;
}

const HISTORY_URL = LISTING_SYNC_HISTORY_URL;
const PER_PAGE = [25, 50, 100];

/**
 * "ประวัติการซิงค์สินค้ามาร์เก็ตเพลส": the latest listing sync runs of every shop (newest first),
 * by platform / shop / status / trigger. See MarketplaceListingSyncController::history().
 */
export default function ListingSyncHistory({ runs, shops, platforms, filters }: Props) {
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: 'ซิงค์สินค้ามาร์เก็ตเพลส', href: LISTING_SYNC_URL },
        { title: 'ประวัติการซิงค์', href: HISTORY_URL },
    ];

    // the FilterBar filters and page size ride along with the column header filters and sort
    const barFilters = {
        platform: filters.platform || undefined,
        shop_id: filters.shop_id ?? undefined,
        status: filters.status || undefined,
        trigger: filters.trigger || undefined,
        per_page: filters.per_page,
    };
    const table = useServerTable(HISTORY_URL, filters, barFilters);

    type BarFilters = Pick<Filters, 'platform' | 'shop_id' | 'status' | 'trigger' | 'per_page'>;
    const visit = (overrides: Partial<BarFilters> & { page?: number }) => {
        if (overrides.page && Object.keys(overrides).length === 1) {
            table.goToPage(overrides.page);
            return;
        }
        const next = { ...filters, ...overrides };
        table.reload({
            platform: next.platform || undefined,
            shop_id: next.shop_id ?? undefined,
            status: next.status || undefined,
            trigger: next.trigger || undefined,
            per_page: next.per_page,
        });
    };

    const sortHeader = (
        field: string,
        label: string,
        filter: SmartTableColumnFilter['type'] | null = 'text',
        options?: SmartTableColumnFilter['options'],
    ) => ({
        key: field,
        header: label,
        sort: table.sortFor(field),
        filter: filter ? table.filterFor(field, filter, options) : undefined,
    });

    const columns: SmartTableColumn<RunRow>[] = [
        {
            ...sortHeader('started', 'เริ่ม', 'date'),
            priority: 'always',
            minWidth: 150,
            render: (run) => (
                <div className={pm.cellStack}>
                    <Body>{formatDateTime(run.started_at)}</Body>
                    {run.finished_at && <Caption>เสร็จ {formatDateTime(run.finished_at)}</Caption>}
                </div>
            ),
        },
        {
            ...sortHeader('platform', 'แพลตฟอร์ม'),
            sort: undefined,
            filter: { ...table.filterFor('platform', 'option', platforms), presence: false },
            priority: 'medium',
            minWidth: 110,
            render: (run) => <PlatformBadge platform={run.platform} label={run.platform_label} />,
        },
        {
            ...sortHeader(
                'shop',
                'ร้าน',
                'option',
                shops.map((shop) => ({ value: String(shop.id), label: shop.name })),
            ),
            priority: 'high',
            minWidth: 160,
            render: (run) => <Body style={{ fontWeight: 600 }}>{run.shop_name ?? `ร้าน #${run.shop_id}`}</Body>,
        },
        {
            ...sortHeader(
                'trigger',
                'ที่มา',
                'option',
                Object.entries(TRIGGER_LABEL).map(([value, label]) => ({ value, label })),
            ),
            priority: 'medium',
            minWidth: 130,
            render: (run) => <Body>{TRIGGER_LABEL[run.trigger]}</Body>,
        },
        {
            ...sortHeader(
                'status',
                'สถานะ',
                'option',
                Object.entries(RUN_STATUS_LABEL).map(([value, label]) => ({ value, label })),
            ),
            priority: 'high',
            minWidth: 110,
            render: (run) => <RunStatusTag run={run} />,
        },
        {
            ...sortHeader('duration', 'ใช้เวลา', null),
            priority: 'low',
            minWidth: 110,
            render: (run) => <Body>{formatDuration(run.duration_ms)}</Body>,
        },
        { key: 'result', header: 'ผล', priority: 'medium', minWidth: 280, render: (run) => <RunResult run={run} /> },
    ];

    const activeCount = (filters.platform ? 1 : 0) + (filters.shop_id ? 1 : 0) + (filters.status ? 1 : 0) + (filters.trigger ? 1 : 0);
    const shopsOfPlatform = filters.platform ? shops.filter((s) => s.platform === filters.platform) : shops;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="ประวัติการซิงค์สินค้ามาร์เก็ตเพลส" />
            <ListReportPage
                title="ประวัติการซิงค์สินค้ามาร์เก็ตเพลส"
                description="การซิงค์รายการสินค้า (listing) ล่าสุดของทุกร้าน — ทั้งที่กดซิงค์เองและที่ระบบซิงค์อัตโนมัติทุกคืน"
                before={<ListingSyncTabs active="history" />}
                filterBar={
                    <SearchFilterBar
                        id="listing-sync-history"
                        activeCount={activeCount}
                        onClear={() => visit({ platform: '', shop_id: null, status: '', trigger: '', page: 1 })}
                        variantValue={{ platform: filters.platform, shop_id: filters.shop_id, status: filters.status, trigger: filters.trigger }}
                        variantStandard={{ platform: '', shop_id: null, status: '', trigger: '' }}
                        onApplyVariant={(v) =>
                            visit({
                                platform: typeof v.platform === 'string' ? (v.platform as Platform | '') : '',
                                shop_id: typeof v.shop_id === 'number' ? v.shop_id : null,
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
                                <FilterGroupItem filterKey="status" label="สถานะ" active={filters.status !== ''}>
                                    <Select
                                        value={filters.status}
                                        accessibleName="สถานะ"
                                        onChange={(e) => visit({ status: (e.detail.selectedOption.value ?? '') as Filters['status'], page: 1 })}
                                    >
                                        <Option value="">ทุกสถานะ</Option>
                                        {(Object.keys(RUN_STATUS_LABEL) as SyncRun['status'][]).map((status) => (
                                            <Option key={status} value={status}>
                                                {RUN_STATUS_LABEL[status]}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="trigger" label="ที่มา" active={filters.trigger !== ''}>
                                    <Select
                                        value={filters.trigger}
                                        accessibleName="ที่มา"
                                        onChange={(e) => visit({ trigger: (e.detail.selectedOption.value ?? '') as Filters['trigger'], page: 1 })}
                                    >
                                        <Option value="">ทุกที่มา</Option>
                                        {(Object.keys(TRIGGER_LABEL) as SyncRun['trigger'][]).map((trigger) => (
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
                    <SmartTable<RunRow>
                        tableId="marketplace-listing-sync-history"
                        title="การซิงค์"
                        count={runs.total}
                        columns={columns}
                        rows={runs.data}
                        getRowKey={(run) => run.id}
                        rowHeight={56}
                        rowHighlight={(run) => (run.status === 'failed' ? 'Negative' : run.status === 'running' ? 'Information' : 'None')}
                        emptyMessage="ยังไม่มีประวัติการซิงค์ที่ตรงตามเงื่อนไข"
                        toolbarEnd={
                            <ListPager
                                currentPage={runs.current_page}
                                lastPage={runs.last_page}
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
