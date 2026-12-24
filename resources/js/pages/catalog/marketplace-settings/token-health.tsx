import AppLink from '@/components/app-link';
import { ShopTokenSourceCell, type ShopTokenSource } from '@/components/catalog/shop-token-source';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SmartFilterBar } from '@/components/list-report/smart-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/refresh.js';
import {
    Button,
    Card,
    CardHeader,
    FilterGroupItem,
    FlexBox,
    Label,
    MessageStrip,
    ObjectStatus,
    Option,
    Select,
    Text,
} from '@ui5/webcomponents-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import styles from '../marketplace/marketplace.module.css';

type Platform = 'shopee' | 'lazada' | 'tiktok';
type Health = 'ok' | 'warning' | 'error';

interface TokenRow {
    id: number;
    platform: Platform;
    environment: string | null;
    shop_name: string | null;
    shop_id: string | null;
    region: string | null;
    status: string;
    access_token_expires_at: string | null;
    refresh_token_expires_at: string | null;
    authorization_expires_at: string | null;
    last_refreshed_at: string | null;
    last_error: string | null;
    linked_shops: string[];
    health: Health;
    issues: string[];
}

interface ShopRow {
    id: number;
    platform: Platform;
    name: string;
    code: string;
    is_active: boolean;
    token_source: ShopTokenSource;
}

interface Props {
    summary: { shops: number; pim: number; n8n: number; none: number; tokens: number; errors: number; warnings: number };
    tokens: TokenRow[];
    shops: ShopRow[];
    checkedAt: string;
}

const PLATFORM_LABEL: Record<Platform, string> = { shopee: 'Shopee', lazada: 'Lazada', tiktok: 'TikTok' };

const ISSUE_TEXT: Record<string, string> = {
    refresh_failed: 'รีเฟรชไม่สำเร็จ',
    expired: 'หมดอายุ — ต้องเชื่อมต่อร้านใหม่',
    access_expired: 'access token หมดอายุ (ยังไม่ได้รีเฟรช)',
    refresh_token_expired: 'refresh token หมดอายุ — ต้องเชื่อมต่อร้านใหม่',
    refresh_token_expiring: 'refresh token ใกล้หมดอายุ',
    authorization_expired: 'สิทธิ์ที่ร้านอนุญาตหมดอายุ — ต้องเชื่อมต่อร้านใหม่',
    authorization_expiring: 'สิทธิ์ที่ร้านอนุญาตใกล้หมดอายุ — เชื่อมต่อร้านใหม่ก่อนวันหมด',
    not_refreshed: 'ไม่ได้รีเฟรชนานผิดปกติ — เช็คว่า scheduler ทำงานอยู่',
    not_linked: 'ยังไม่ได้ผูกกับร้านใน PIM',
};

const HEALTH_ORDER: Record<Health, number> = { error: 0, warning: 1, ok: 2 };
const SOURCE_ORDER: Record<string, number> = { none: 0, n8n: 1, pim: 2 };

const rtf = new Intl.RelativeTimeFormat('th', { numeric: 'auto' });

/** "อีก 3 ชั่วโมง" / "2 วันที่แล้ว" */
function relative(iso: string): string {
    const minutes = Math.round((new Date(iso).getTime() - Date.now()) / 60000);
    const abs = Math.abs(minutes);
    if (abs < 60) return rtf.format(minutes, 'minute');
    if (abs < 48 * 60) return rtf.format(Math.round(minutes / 60), 'hour');

    return rtf.format(Math.round(minutes / 1440), 'day');
}

function DateCell({ iso, warnPast = false }: { iso: string | null; warnPast?: boolean }) {
    if (!iso) return <Text>—</Text>;
    const past = new Date(iso).getTime() < Date.now();

    return (
        <FlexBox direction="Column">
            <Text style={warnPast && past ? { color: 'var(--sapNegativeTextColor)' } : undefined}>{relative(iso)}</Text>
            <Label showColon={false}>{new Date(iso).toLocaleString('th-TH', { dateStyle: 'short', timeStyle: 'short' })}</Label>
        </FlexBox>
    );
}

function HealthStatus({ health }: { health: Health }) {
    if (health === 'error')
        return (
            <ObjectStatus state="Negative" showDefaultIcon>
                มีปัญหา
            </ObjectStatus>
        );
    if (health === 'warning')
        return (
            <ObjectStatus state="Critical" showDefaultIcon>
                ควรดู
            </ObjectStatus>
        );

    return (
        <ObjectStatus state="Positive" showDefaultIcon>
            ปกติ
        </ObjectStatus>
    );
}

function SummaryCard({
    title,
    value,
    sub,
    state,
}: {
    title: string;
    value: string;
    sub: string;
    state: 'Positive' | 'Negative' | 'Critical' | 'None';
}) {
    return (
        <Card className={styles.hubCard} header={<CardHeader titleText={title} />}>
            <div className={styles.hubCardContent} style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                <ObjectStatus state={state} large>
                    {value}
                </ObjectStatus>
                <Text className={styles.muted}>{sub}</Text>
            </div>
        </Card>
    );
}

/**
 * ตั้งค่ามาร์เก็ตเพลส > สุขภาพ Token — ใช้ตอนเปิดใช้คู่กับ n8n (ขั้นที่ 2): token ของ PIM
 * แต่ละตัวมีปัญหาอะไร/อะไรใกล้หมด และร้าน Shopee / Lazada / TikTok แต่ละร้านตอนนี้เรียก API
 * ด้วย token ของใคร — ร้านใช้ PIM ครบ + ไม่มี token พัง = พร้อมตัด n8n (ขั้นที่ 3)
 */
export default function TokenHealth({ summary, tokens, shops, checkedAt }: Props) {
    const { t: tNav } = useTranslation('nav');
    const [onlyProblems, setOnlyProblems] = useState(false);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' },
        { title: 'สุขภาพ Token', href: '/catalog/marketplace-settings/token-health' },
    ];

    const tokenRows = useMemo(
        () => [...tokens].filter((r) => !onlyProblems || r.health !== 'ok').sort((a, b) => HEALTH_ORDER[a.health] - HEALTH_ORDER[b.health]),
        [tokens, onlyProblems],
    );
    const shopRows = useMemo(
        () =>
            [...shops]
                .filter((s) => !onlyProblems || s.token_source.source !== 'pim')
                .sort((a, b) => SOURCE_ORDER[a.token_source.source ?? 'none'] - SOURCE_ORDER[b.token_source.source ?? 'none']),
        [shops, onlyProblems],
    );

    const ready = summary.shops > 0 && summary.pim === summary.shops && summary.errors === 0;

    // the column header sort and filters of each table
    const tokenTable = useClientTable(tokenRows, {
        shop: { type: 'text', value: (r) => [r.shop_name, r.shop_id, r.region] },
        health: {
            type: 'option',
            value: (r) => HEALTH_ORDER[r.health],
            options: [
                { value: String(HEALTH_ORDER.error), label: 'มีปัญหา' },
                { value: String(HEALTH_ORDER.warning), label: 'ควรดู' },
                { value: String(HEALTH_ORDER.ok), label: 'ปกติ' },
            ],
        },
        refreshed: { type: 'date', value: (r) => r.last_refreshed_at },
        access: { type: 'date', value: (r) => r.access_token_expires_at },
        refresh: { type: 'date', value: (r) => r.refresh_token_expires_at },
        auth: { type: 'date', value: (r) => r.authorization_expires_at },
        linked: { type: 'text', value: (r) => r.linked_shops },
    });
    const shopTable = useClientTable(shopRows, {
        shop: { type: 'text', value: (s) => [s.name, s.code] },
        source: {
            type: 'option',
            value: (s) => s.token_source.source ?? 'none',
            options: [
                { value: 'pim', label: 'PIM' },
                { value: 'n8n', label: 'n8n' },
                { value: 'none', label: 'ไม่มี' },
            ],
        },
    });
    const tokenHeader = (key: string) => ({ sort: tokenTable.sortFor(key), filter: tokenTable.filterFor(key) });
    const shopHeader = (key: string) => ({ sort: shopTable.sortFor(key), filter: shopTable.filterFor(key) });

    const tokenColumns: SmartTableColumn<TokenRow>[] = [
        {
            key: 'shop',
            header: 'Token',
            ...tokenHeader('shop'),
            priority: 'always',
            render: (r) => (
                <FlexBox direction="Column">
                    <AppLink href={`/catalog/marketplace-connections/${r.platform}`} style={{ fontWeight: 'bold' }}>
                        {r.shop_name ?? '—'}
                    </AppLink>
                    <Label showColon={false}>
                        {PLATFORM_LABEL[r.platform]}
                        {r.shop_id ? ` · ID ${r.shop_id}` : ''}
                        {r.region ? ` · ${r.region}` : ''}
                        {r.environment && r.environment !== 'live' ? ` · ${r.environment.toUpperCase()}` : ''}
                    </Label>
                </FlexBox>
            ),
        },
        {
            key: 'health',
            header: 'สุขภาพ',
            ...tokenHeader('health'),
            priority: 'always',
            render: (r) => (
                <FlexBox direction="Column" style={{ gap: '0.125rem' }}>
                    <HealthStatus health={r.health} />
                    {r.issues.map((i) => (
                        <Label key={i} showColon={false} wrappingType="Normal">
                            • {ISSUE_TEXT[i] ?? i}
                        </Label>
                    ))}
                    {r.last_error && (
                        <Label showColon={false} wrappingType="Normal" style={{ color: 'var(--sapNegativeTextColor)' }}>
                            {r.last_error}
                        </Label>
                    )}
                </FlexBox>
            ),
        },
        {
            key: 'refreshed',
            header: 'รีเฟรชล่าสุด',
            ...tokenHeader('refreshed'),
            priority: 'high',
            render: (r) => <DateCell iso={r.last_refreshed_at} />,
        },
        {
            key: 'access',
            header: 'Access token หมด',
            ...tokenHeader('access'),
            priority: 'medium',
            render: (r) => <DateCell iso={r.access_token_expires_at} warnPast />,
        },
        {
            key: 'refresh',
            header: 'Refresh token หมด',
            ...tokenHeader('refresh'),
            priority: 'medium',
            render: (r) => <DateCell iso={r.refresh_token_expires_at} warnPast />,
        },
        {
            key: 'auth',
            header: 'สิทธิ์ร้านหมด',
            ...tokenHeader('auth'),
            priority: 'low',
            render: (r) => <DateCell iso={r.authorization_expires_at} warnPast />,
        },
        {
            key: 'linked',
            header: 'ผูกกับร้านใน PIM',
            ...tokenHeader('linked'),
            priority: 'low',
            render: (r) => <Text>{r.linked_shops.length ? r.linked_shops.join(', ') : '—'}</Text>,
        },
    ];

    const shopColumns: SmartTableColumn<ShopRow>[] = [
        {
            key: 'shop',
            header: 'ร้านค้า',
            ...shopHeader('shop'),
            priority: 'always',
            render: (s) => (
                <FlexBox direction="Column">
                    <Text style={{ fontWeight: 'bold' }}>{s.name}</Text>
                    <Label showColon={false}>
                        {PLATFORM_LABEL[s.platform]} · {s.code}
                        {s.is_active ? '' : ' · ปิดใช้งาน'}
                    </Label>
                </FlexBox>
            ),
        },
        {
            key: 'source',
            header: 'เรียก API ด้วย',
            ...shopHeader('source'),
            priority: 'always',
            render: (s) => <ShopTokenSourceCell platformLabel={PLATFORM_LABEL[s.platform]} value={s.token_source} />,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="สุขภาพ Token" />
            <ListReportPage
                title="สุขภาพ Token"
                description={`token ของ PIM (Shopee · Lazada · TikTok) และร้านที่ยังใช้ n8n — ตรวจล่าสุด ${new Date(checkedAt).toLocaleString('th-TH', { dateStyle: 'short', timeStyle: 'short' })}`}
                actions={
                    <Button icon="refresh" design="Transparent" onClick={() => router.reload()}>
                        ตรวจอีกครั้ง
                    </Button>
                }
                filterBar={
                    <SmartFilterBar<{ onlyProblems: boolean }>
                        id="token-health"
                        value={{ onlyProblems }}
                        standardValue={{ onlyProblems: false }}
                        onApplyVariant={(v) => setOnlyProblems(Boolean(v.onlyProblems))}
                        activeCount={onlyProblems ? 1 : 0}
                    >
                        <FilterGroupItem filterKey="show" label="แสดง" active={onlyProblems}>
                            <Select
                                accessibleName="แสดง"
                                value={onlyProblems ? 'problems' : 'all'}
                                onChange={(e) => setOnlyProblems(e.detail.selectedOption.value === 'problems')}
                            >
                                <Option value="all">ทั้งหมด</Option>
                                <Option value="problems">เฉพาะที่ต้องดู</Option>
                            </Select>
                        </FilterGroupItem>
                    </SmartFilterBar>
                }
            >
                {ready ? (
                    <MessageStrip design="Positive" hideCloseButton>
                        ทุกร้านเรียก API ด้วย token ของ PIM แล้ว และไม่มี token ที่ใช้ไม่ได้ — ถ้าเป็นแบบนี้ต่อเนื่อง 1–2 สัปดาห์ ไปขั้นที่ 3 (ตัด
                        n8n) ได้
                    </MessageStrip>
                ) : (
                    <MessageStrip design="Information" hideCloseButton>
                        ยังไม่พร้อมตัด n8n:
                        {summary.n8n > 0 && ` ${summary.n8n} ร้านยังใช้ n8n`}
                        {summary.none > 0 && ` · ${summary.none} ร้านไม่มี token`}
                        {summary.errors > 0 && ` · ${summary.errors} token มีปัญหา`}
                        {summary.shops === 0 && ' ยังไม่มีร้านค้า'}
                    </MessageStrip>
                )}

                <div className={styles.tileGrid}>
                    <SummaryCard
                        title="ร้านที่ใช้ token ของ PIM"
                        value={`${summary.pim} / ${summary.shops}`}
                        sub={`ยังใช้ n8n ${summary.n8n} · ไม่มี token ${summary.none}`}
                        state={summary.shops > 0 && summary.pim === summary.shops ? 'Positive' : 'Critical'}
                    />
                    <SummaryCard
                        title="Token ที่มีปัญหา"
                        value={`${summary.errors}`}
                        sub={`จาก ${summary.tokens} token`}
                        state={summary.errors > 0 ? 'Negative' : 'Positive'}
                    />
                    <SummaryCard
                        title="Token ที่ควรดู"
                        value={`${summary.warnings}`}
                        sub="ใกล้หมดอายุ / ไม่ได้รีเฟรชนาน / ยังไม่ผูกร้าน"
                        state={summary.warnings > 0 ? 'Critical' : 'Positive'}
                    />
                </div>

                <SmartTable
                    tableId="token-health-tokens"
                    title="Token ของ PIM"
                    columns={tokenColumns}
                    rows={tokenTable.rows}
                    getRowKey={(r) => r.id}
                    rowHeight={72}
                    fill={false}
                    rowHighlight={(r) => (r.health === 'error' ? 'Negative' : r.health === 'warning' ? 'Critical' : 'None')}
                    emptyMessage={onlyProblems ? 'ไม่มี token ที่ต้องดู' : 'ยังไม่มี token — เชื่อมต่อร้านในหน้า Access Token'}
                    footer={<Label>รีเฟรชอัตโนมัติทุก 30 นาที (marketplace:refresh-tokens)</Label>}
                />

                <SmartTable
                    tableId="token-health-shops"
                    title="ร้านค้า"
                    columns={shopColumns}
                    rows={shopTable.rows}
                    getRowKey={(s) => s.id}
                    rowHeight={56}
                    fill={false}
                    rowHighlight={(s) => (s.token_source.source === 'pim' ? 'None' : s.token_source.source === 'n8n' ? 'Critical' : 'Negative')}
                    emptyMessage={onlyProblems ? 'ทุกร้านใช้ token ของ PIM แล้ว' : 'ยังไม่มีร้านค้า'}
                    footer={<Label>ร้าน Shopee · Lazada · TikTok ใน PIM ตอนนี้เรียก API ด้วย token ของใคร</Label>}
                />
            </ListReportPage>
        </AppLayout>
    );
}
