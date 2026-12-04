import { ShopTokenSourceCell, type ShopTokenSource } from '@/components/catalog/shop-token-source';
import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/refresh.js';
import {
    Button,
    Card,
    CardHeader,
    FlexBox,
    Label,
    MessageStrip,
    ObjectStatus,
    SegmentedButton,
    SegmentedButtonItem,
    Text,
    Title,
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

    const tokenColumns: FioriResponsiveColumn<TokenRow>[] = [
        {
            key: 'shop',
            header: 'Token',
            priority: 'always',
            render: (r) => (
                <FlexBox direction="Column">
                    <Link href={`/catalog/marketplace-connections/${r.platform}`} style={{ fontWeight: 'bold', color: 'var(--sapLinkColor)' }}>
                        {r.shop_name ?? '—'}
                    </Link>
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
        { key: 'refreshed', header: 'รีเฟรชล่าสุด', priority: 'high', render: (r) => <DateCell iso={r.last_refreshed_at} /> },
        { key: 'access', header: 'Access token หมด', priority: 'medium', render: (r) => <DateCell iso={r.access_token_expires_at} warnPast /> },
        { key: 'refresh', header: 'Refresh token หมด', priority: 'medium', render: (r) => <DateCell iso={r.refresh_token_expires_at} warnPast /> },
        { key: 'auth', header: 'สิทธิ์ร้านหมด', priority: 'low', render: (r) => <DateCell iso={r.authorization_expires_at} warnPast /> },
        {
            key: 'linked',
            header: 'ผูกกับร้านใน PIM',
            priority: 'low',
            render: (r) => <Text>{r.linked_shops.length ? r.linked_shops.join(', ') : '—'}</Text>,
        },
    ];

    const shopColumns: FioriResponsiveColumn<ShopRow>[] = [
        {
            key: 'shop',
            header: 'ร้านค้า',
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
            priority: 'always',
            render: (s) => <ShopTokenSourceCell platformLabel={PLATFORM_LABEL[s.platform]} value={s.token_source} />,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="สุขภาพ Token" />
            <div className={styles.page} style={{ padding: '2rem', display: 'flex', flexDirection: 'column', gap: '1.5rem' }}>
                <FlexBox justifyContent="SpaceBetween" alignItems="Center" wrap="Wrap" style={{ gap: '1rem' }}>
                    <div>
                        <Title level="H4" size="H4" wrappingType="Normal" className={styles.pageTitle}>
                            สุขภาพ Token
                        </Title>
                        <Text className={styles.subtitle}>
                            token ของ PIM (Shopee · Lazada · TikTok) และร้านที่ยังใช้ n8n — ตรวจล่าสุด{' '}
                            {new Date(checkedAt).toLocaleString('th-TH', { dateStyle: 'short', timeStyle: 'short' })}
                        </Text>
                    </div>
                    <FlexBox alignItems="Center" style={{ gap: '0.5rem' }}>
                        <SegmentedButton
                            onSelectionChange={(e) =>
                                setOnlyProblems((e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value === 'problems')
                            }
                        >
                            <SegmentedButtonItem data-value="all" selected={!onlyProblems}>
                                ทั้งหมด
                            </SegmentedButtonItem>
                            <SegmentedButtonItem data-value="problems" selected={onlyProblems}>
                                เฉพาะที่ต้องดู
                            </SegmentedButtonItem>
                        </SegmentedButton>
                        <Button icon="refresh" design="Transparent" onClick={() => router.reload()}>
                            ตรวจอีกครั้ง
                        </Button>
                    </FlexBox>
                </FlexBox>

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

                <Card header={<CardHeader titleText="Token ของ PIM" subtitleText="รีเฟรชอัตโนมัติทุก 30 นาที (marketplace:refresh-tokens)" />}>
                    {tokenRows.length === 0 ? (
                        <div style={{ padding: '1rem' }}>
                            <Text className={styles.muted}>
                                {onlyProblems ? 'ไม่มี token ที่ต้องดู' : 'ยังไม่มี token — เชื่อมต่อร้านในหน้า Access Token'}
                            </Text>
                        </div>
                    ) : (
                        <FioriResponsiveTable variant="plain" columns={tokenColumns} rows={tokenRows} getRowKey={(r) => r.id} />
                    )}
                </Card>

                <Card
                    header={<CardHeader titleText="ร้านค้า" subtitleText="ร้าน Shopee · Lazada · TikTok ใน PIM ตอนนี้เรียก API ด้วย token ของใคร" />}
                >
                    {shopRows.length === 0 ? (
                        <div style={{ padding: '1rem' }}>
                            <Text className={styles.muted}>{onlyProblems ? 'ทุกร้านใช้ token ของ PIM แล้ว' : 'ยังไม่มีร้านค้า'}</Text>
                        </div>
                    ) : (
                        <FioriResponsiveTable variant="plain" columns={shopColumns} rows={shopRows} getRowKey={(s) => s.id} growingPageSize={50} />
                    )}
                </Card>
            </div>
        </AppLayout>
    );
}
