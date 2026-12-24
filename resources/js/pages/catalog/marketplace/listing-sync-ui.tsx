import { router } from '@inertiajs/react';
import { ObjectStatus, Tab, TabContainer, Tag } from '@ui5/webcomponents-react';

import { TONE_TEXT } from './marketplace-ui';

/** Shared by the marketplace listing pages: Product Matching / Product Mapping, the listing sync page and its history. */

export type Platform = 'lazada' | 'shopee' | 'tiktok' | 'woocommerce';

export interface SyncRun {
    id: number;
    trigger: 'schedule' | 'manual' | 'command';
    status: 'running' | 'success' | 'failed';
    started_at: string;
    finished_at: string | null;
    duration_ms: number | null;
    stats: Record<string, number | string> | null;
    error: string | null;
}

/** the platform badge colours — the same as Marketplace Product Master's */
const PLATFORM_STATE: Record<Platform, 'Critical' | 'Information' | 'Positive' | 'Indication05'> = {
    shopee: 'Critical',
    lazada: 'Information',
    tiktok: 'Indication05',
    woocommerce: 'Positive',
};

export function PlatformBadge({ platform, label }: { platform: Platform | null; label: string | null }) {
    return (
        <ObjectStatus state={platform ? PLATFORM_STATE[platform] : 'None'} inverted>
            {label ?? platform ?? '—'}
        </ObjectStatus>
    );
}

export const LISTING_SYNC_URL = '/catalog/marketplace/listing-sync';
export const LISTING_SYNC_HISTORY_URL = `${LISTING_SYNC_URL}/history`;
export const PRODUCT_MATCHING_URL = '/catalog/marketplace/product-matching';
/** รายการผูกข้อมูลสินค้า (ค้นหารายการสินค้ามาร์เกตเพลส) — where a listing's binding to PIM is done */
export const LISTING_BINDINGS_URL = '/catalog/marketplace/listing-search';

export const TRIGGER_LABEL: Record<SyncRun['trigger'], string> = { schedule: 'อัตโนมัติ (กลางคืน)', manual: 'กดซิงค์', command: 'คำสั่ง' };
export const RUN_STATUS_LABEL: Record<SyncRun['status'], string> = { running: 'กำลังซิงค์', success: 'สำเร็จ', failed: 'ล้มเหลว' };

export const formatDuration = (ms: number | null) => {
    if (ms === null) return '—';
    const s = Math.round(ms / 1000);
    return s >= 60 ? `${Math.floor(s / 60)} นาที ${s % 60} วินาที` : `${s} วินาที`;
};

export const formatDateTime = (value: string | null) =>
    value ? new Date(value).toLocaleString('th-TH', { dateStyle: 'medium', timeStyle: 'short' }) : '—';

export const formatNumber = (value: number) => value.toLocaleString('th-TH');

export function RunStatusTag({ run }: { run: SyncRun }) {
    const design = run.status === 'success' ? 'Positive' : run.status === 'failed' ? 'Negative' : 'Information';
    return (
        <Tag design={design} title={run.error ?? undefined}>
            {RUN_STATUS_LABEL[run.status]}
        </Tag>
    );
}

/** what a run did: its error, or its fetched / matched / unmatched counts */
export function RunResult({ run }: { run: SyncRun }) {
    if (run.error) return <span style={{ color: TONE_TEXT.error }}>{run.error}</span>;
    if (!run.stats) return <span>—</span>;
    return (
        <span>
            {`ดึงมา ${run.stats.fetched ?? 0} · ผูกแล้ว ${run.stats.matched ?? 0} · ยังไม่มีคู่ ${run.stats.unmatched ?? 0}` +
                (run.stats.score_suggested !== undefined ? ` · แนะนำจากชื่อ ${run.stats.score_suggested}` : '')}
        </span>
    );
}

export type ListingSyncSection = 'shops' | 'history';

const LISTING_SYNC_SECTIONS: { key: ListingSyncSection; label: string; url: string }[] = [
    { key: 'shops', label: 'สถานะร้าน', url: LISTING_SYNC_URL },
    { key: 'history', label: 'ประวัติการซิงค์', url: LISTING_SYNC_HISTORY_URL },
];

/**
 * The tab strip of the "ซิงค์สินค้า" menu: the shops' sync state and the sync history are two pages
 * (each its own Inertia visit) under one menu item — switching tabs navigates, like
 * SalesChannelSectionTabs. Goes in ListReportPage's `before` slot.
 */
export function ListingSyncTabs({ active }: { active: ListingSyncSection }) {
    return (
        <TabContainer
            collapsed
            style={{ marginBottom: '1rem' }}
            onTabSelect={(e) => {
                const section = LISTING_SYNC_SECTIONS[e.detail.tabIndex];
                if (section && section.key !== active) router.visit(section.url);
            }}
        >
            {LISTING_SYNC_SECTIONS.map((section) => (
                <Tab key={section.key} text={section.label} selected={section.key === active} />
            ))}
        </TabContainer>
    );
}
