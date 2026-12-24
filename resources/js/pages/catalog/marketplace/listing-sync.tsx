import { FioriMessageStrip } from '@/components/fiori-form';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/history.js';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import { Button, FilterGroupItem, Option, Select, Tag } from '@ui5/webcomponents-react';
import { useEffect, useMemo, useState } from 'react';

import {
    formatDateTime,
    formatDuration,
    formatNumber,
    LISTING_BINDINGS_URL,
    LISTING_SYNC_HISTORY_URL,
    LISTING_SYNC_URL,
    ListingSyncTabs,
    type Platform,
    PlatformBadge,
    RunResult,
    RunStatusTag,
    type SyncRun,
    TRIGGER_LABEL,
} from './listing-sync-ui';
import { Body, Caption, TONE_TEXT } from './marketplace-ui';
import pm from './product-matching.module.css';

interface ShopRow {
    id: number;
    name: string;
    platform: Platform;
    platform_label: string;
    listing_count: number;
    matched_count: number;
    ignored_count: number;
    active_count: number;
    last_synced_at: string | null;
    last_run: SyncRun | null;
    /** a sync of this shop is running now (button pressed, or the nightly run) */
    running: boolean;
}

interface Props {
    shops: ShopRow[];
    platforms: { value: Platform; label: string }[];
}

/** while a shop is syncing, reload the shops this often to show it finish */
const POLL_MS = 10_000;
/** after pressing sync, keep watching this long — the queued job only shows as running once a worker picks it up */
const WATCH_AFTER_SYNC_MS = 3 * 60_000;

/**
 * "ซิงค์สินค้ามาร์เก็ตเพลส": every shop's listings sync — counts, last run, and a sync button per
 * shop / for the ticked shops / for all. Syncing only reads the marketplace (then re-runs the
 * auto-match in PIM). See MarketplaceListingSyncController.
 */
export default function ListingSync({ shops, platforms }: Props) {
    const permissions = usePage<SharedData>().props.auth.permissions || [];
    const canSync = permissions.includes('products.edit_products');

    const [search, setSearch] = useState('');
    const [platform, setPlatform] = useState<Platform | ''>('');
    const [selected, setSelected] = useState<string[]>([]);
    const [busy, setBusy] = useState<'all' | 'selected' | number | null>(null);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: 'ซิงค์สินค้ามาร์เก็ตเพลส', href: LISTING_SYNC_URL },
    ];

    const visibleShops = useMemo(() => {
        const q = search.trim().toLowerCase();
        return shops.filter((s) => (!platform || s.platform === platform) && (!q || s.name.toLowerCase().includes(q)));
    }, [shops, platform, search]);

    const anyRunning = shops.some((s) => s.running);
    const [watching, setWatching] = useState(false);
    useEffect(() => {
        if (!watching) return;
        const timer = window.setTimeout(() => setWatching(false), WATCH_AFTER_SYNC_MS);
        return () => window.clearTimeout(timer);
    }, [watching]);
    useEffect(() => {
        if (!anyRunning && !watching) return;
        const timer = window.setInterval(() => router.reload({ only: ['shops'] }), POLL_MS);
        return () => window.clearInterval(timer);
    }, [anyRunning, watching]);

    const sync = (target: 'all' | 'selected' | number) => {
        const data = target === 'all' ? {} : target === 'selected' ? { shop_ids: selected.map(Number) } : { shop_id: target };
        setBusy(target);
        router.post(LISTING_SYNC_URL, data, {
            preserveScroll: true,
            onSuccess: () => {
                if (target === 'selected') setSelected([]);
                setWatching(true);
            },
            onFinish: () => setBusy(null),
        });
    };

    // the column header sort and filters, over the shops the FilterBar keeps
    const table = useClientTable(visibleShops, {
        platform: { type: 'option', options: platforms },
        shop: { type: 'text', value: (row) => row.name },
        listings: { type: 'text', value: (row) => row.listing_count || null },
        matched: { type: 'text', value: (row) => (row.listing_count ? row.matched_count / row.listing_count : null) },
        last_run: { type: 'date', value: (row) => row.last_run?.finished_at ?? row.last_run?.started_at ?? row.last_synced_at },
        duration: { type: 'text', value: (row) => (row.running ? null : row.last_run?.duration_ms) },
    });
    const header = (key: string, filter = true) => ({ sort: table.sortFor(key), filter: filter ? table.filterFor(key) : undefined });

    const columns: SmartTableColumn<ShopRow>[] = [
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            ...header('platform'),
            priority: 'medium',
            minWidth: 110,
            render: (row) => <PlatformBadge platform={row.platform} label={row.platform_label} />,
        },
        {
            key: 'shop',
            header: 'ร้าน',
            ...header('shop'),
            priority: 'always',
            minWidth: 180,
            render: (row) => <Body style={{ fontWeight: 600 }}>{row.name}</Body>,
        },
        {
            key: 'listings',
            header: 'Listing',
            ...header('listings', false),
            priority: 'high',
            align: 'right',
            minWidth: 110,
            render: (row) =>
                row.listing_count ? (
                    <div className={pm.cellStack} style={{ alignItems: 'flex-end' }}>
                        <Body>{formatNumber(row.listing_count)}</Body>
                        <Caption>เปิดขาย {formatNumber(row.active_count)}</Caption>
                    </div>
                ) : (
                    <Caption>ยังไม่ซิงค์</Caption>
                ),
        },
        {
            key: 'matched',
            header: 'ผูกแล้ว',
            ...header('matched', false),
            priority: 'medium',
            align: 'right',
            minWidth: 100,
            render: (row) => {
                if (!row.listing_count) return <Caption>—</Caption>;
                const pct = Math.round((row.matched_count / row.listing_count) * 1000) / 10;
                return <Body style={{ color: pct >= 90 ? TONE_TEXT.success : TONE_TEXT.warning, fontWeight: 600 }}>{pct}%</Body>;
            },
        },
        {
            key: 'last_run',
            header: 'ซิงค์ล่าสุด',
            ...header('last_run'),
            priority: 'high',
            minWidth: 190,
            render: (row) =>
                row.running ? (
                    <div className={pm.cellStack}>
                        <Tag design="Information">กำลังซิงค์</Tag>
                        {row.last_run?.status === 'running' && <Caption>เริ่ม {formatDateTime(row.last_run.started_at)}</Caption>}
                    </div>
                ) : row.last_run ? (
                    <div className={pm.cellStack}>
                        <RunStatusTag run={row.last_run} />
                        <Caption>
                            {formatDateTime(row.last_run.finished_at ?? row.last_run.started_at)} · {TRIGGER_LABEL[row.last_run.trigger]}
                        </Caption>
                    </div>
                ) : (
                    <Caption>{row.last_synced_at ? formatDateTime(row.last_synced_at) : 'ยังไม่เคยซิงค์'}</Caption>
                ),
        },
        {
            key: 'duration',
            header: 'ใช้เวลา',
            ...header('duration', false),
            priority: 'low',
            minWidth: 100,
            render: (row) => <Body>{row.last_run && !row.running ? formatDuration(row.last_run.duration_ms) : '—'}</Body>,
        },
        {
            key: 'result',
            header: 'ผลครั้งล่าสุด',
            priority: 'low',
            minWidth: 240,
            render: (row) => (row.last_run && row.last_run.status !== 'running' ? <RunResult run={row.last_run} /> : <Caption>—</Caption>),
        },
        {
            key: 'actions',
            header: '',
            popinText: 'จัดการ',
            priority: 'always',
            align: 'right',
            minWidth: 200,
            render: (row) => (
                <div className={pm.actions} style={{ flexWrap: 'nowrap' }}>
                    <Button
                        design="Transparent"
                        icon="chain-link"
                        tooltip="ดู listing ของร้านนี้ในหน้ารายการผูกข้อมูลสินค้า"
                        accessibleName={`รายการผูกข้อมูลสินค้า ${row.name}`}
                        onClick={() => router.visit(`${LISTING_BINDINGS_URL}?${new URLSearchParams({ 'f[shop]': String(row.id) })}`)}
                    />
                    <Button
                        design="Transparent"
                        icon="history"
                        tooltip="ประวัติการซิงค์ของร้านนี้"
                        accessibleName={`ประวัติการซิงค์ ${row.name}`}
                        onClick={() => router.visit(`${LISTING_SYNC_HISTORY_URL}?shop_id=${row.id}`)}
                    />
                    {canSync && (
                        <Button
                            design="Default"
                            icon="synchronize"
                            disabled={row.running || busy !== null}
                            loading={busy === row.id}
                            loadingDelay={0}
                            onClick={() => sync(row.id)}
                        >
                            {row.running ? 'กำลังซิงค์' : 'ซิงค์'}
                        </Button>
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="ซิงค์สินค้ามาร์เก็ตเพลส" />
            <ListReportPage
                before={<ListingSyncTabs active="shops" />}
                title="ซิงค์สินค้ามาร์เก็ตเพลส"
                description="ดึงรายการสินค้า (listing) ล่าสุดของแต่ละร้านมาเก็บใน PIM แล้วจับคู่กับสินค้าอัตโนมัติด้วย SKU — อ่านข้อมูลจากร้านอย่างเดียว ไม่แก้ไขอะไรบนร้าน ระบบซิงค์ให้อัตโนมัติทุกคืนด้วย"
                actions={
                    <>
                        <Button design="Transparent" icon="chain-link" onClick={() => router.visit(LISTING_BINDINGS_URL)}>
                            รายการผูกข้อมูลสินค้า
                        </Button>
                        {canSync && shops.length > 0 && (
                            <Button
                                design="Emphasized"
                                icon="synchronize"
                                disabled={busy !== null || shops.every((s) => s.running)}
                                loading={busy === 'all'}
                                loadingDelay={0}
                                onClick={() => sync('all')}
                            >
                                ซิงค์ทุกร้าน
                            </Button>
                        )}
                    </>
                }
                filterBar={
                    shops.length > 0 && (
                        <SearchFilterBar
                            id="listing-sync"
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder="ค้นหาชื่อร้าน..."
                            activeCount={platform ? 1 : 0}
                            onClear={() => {
                                setPlatform('');
                                setSearch('');
                            }}
                            variantValue={{ platform }}
                            variantStandard={{ platform: '' }}
                            onApplyVariant={(v) => setPlatform(typeof v.platform === 'string' ? (v.platform as Platform | '') : '')}
                            filters={
                                <FilterGroupItem filterKey="platform" label="แพลตฟอร์ม" active={platform !== ''}>
                                    <Select
                                        value={platform}
                                        accessibleName="แพลตฟอร์ม"
                                        onChange={(e) => setPlatform((e.detail.selectedOption.value ?? '') as Platform | '')}
                                    >
                                        <Option value="">ทุกแพลตฟอร์ม</Option>
                                        {platforms.map((p) => (
                                            <Option key={p.value} value={p.value}>
                                                {p.label}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                            }
                        />
                    )
                }
            >
                {shops.length === 0 ? (
                    <FioriMessageStrip severity="information">ไม่มีร้านที่คุณมีสิทธิ์เข้าถึง</FioriMessageStrip>
                ) : (
                    <>
                        {anyRunning && (
                            <FioriMessageStrip severity="information">
                                กำลังซิงค์ {shops.filter((s) => s.running).length} ร้าน — หน้านี้อัปเดตสถานะให้เองทุก {POLL_MS / 1000} วินาที
                            </FioriMessageStrip>
                        )}
                        <SmartTable<ShopRow>
                            tableId="marketplace-listing-sync"
                            title="ร้าน"
                            count={table.rows.length}
                            columns={columns}
                            rows={table.rows}
                            getRowKey={(row) => row.id}
                            rowHeight={64}
                            rowHighlight={(row) => (row.running ? 'Information' : row.last_run?.status === 'failed' ? 'Negative' : 'None')}
                            emptyMessage="ไม่พบร้านที่ตรงตามเงื่อนไข"
                            selectedKeys={canSync ? selected : undefined}
                            onSelectionChange={canSync ? setSelected : undefined}
                            actions={
                                canSync && (
                                    <Button
                                        design="Default"
                                        icon="synchronize"
                                        disabled={selected.length === 0 || busy !== null}
                                        loading={busy === 'selected'}
                                        loadingDelay={0}
                                        onClick={() => sync('selected')}
                                    >
                                        ซิงค์ร้านที่เลือก{selected.length > 0 ? ` (${selected.length})` : ''}
                                    </Button>
                                )
                            }
                        />
                    </>
                )}
            </ListReportPage>
        </AppLayout>
    );
}
