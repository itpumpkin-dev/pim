import { FioriMessageStrip } from '@/components/fiori-form';
import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable } from '@/components/list-report/smart-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import { Button, FilterGroupItem, Option, OptionGroup, Select } from '@ui5/webcomponents-react';

import {
    formatDateTime,
    formatDuration,
    LISTING_SYNC_URL,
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

interface Filters {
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

const HISTORY_URL = `${LISTING_SYNC_URL}/history`;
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
        { title: 'ประวัติการซิงค์สินค้ามาร์เก็ตเพลส', href: HISTORY_URL },
    ];

    const visit = (overrides: Partial<Filters> & { page?: number }) => {
        const next = { ...filters, ...overrides };
        router.get(
            HISTORY_URL,
            {
                platform: next.platform || undefined,
                shop_id: next.shop_id ?? undefined,
                status: next.status || undefined,
                trigger: next.trigger || undefined,
                per_page: next.per_page,
                page: overrides.page,
            },
            { preserveState: true, preserveScroll: true },
        );
    };

    const columns: FioriResponsiveColumn<RunRow>[] = [
        {
            key: 'started',
            header: 'เริ่ม',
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
            key: 'platform',
            header: 'แพลตฟอร์ม',
            priority: 'medium',
            minWidth: 110,
            render: (run) => <PlatformBadge platform={run.platform} label={run.platform_label} />,
        },
        {
            key: 'shop',
            header: 'ร้าน',
            priority: 'high',
            minWidth: 160,
            render: (run) => <Body style={{ fontWeight: 600 }}>{run.shop_name ?? `ร้าน #${run.shop_id}`}</Body>,
        },
        { key: 'trigger', header: 'ที่มา', priority: 'medium', minWidth: 130, render: (run) => <Body>{TRIGGER_LABEL[run.trigger]}</Body> },
        { key: 'status', header: 'สถานะ', priority: 'high', minWidth: 110, render: (run) => <RunStatusTag run={run} /> },
        { key: 'duration', header: 'ใช้เวลา', priority: 'low', minWidth: 110, render: (run) => <Body>{formatDuration(run.duration_ms)}</Body> },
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
                actions={
                    <Button design="Transparent" icon="synchronize" onClick={() => router.visit(LISTING_SYNC_URL)}>
                        ซิงค์สินค้า
                    </Button>
                }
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
