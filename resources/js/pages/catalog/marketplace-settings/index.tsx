import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/key.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/stethoscope.js';
import '@ui5/webcomponents-icons/dist/workflow-tasks.js';
import { Icon, ObjectStatus, Text, Title } from '@ui5/webcomponents-react';
import { type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import styles from '../marketplace/marketplace.module.css';

interface TokenSummary {
    connected: number;
    problems: number;
    linked: number;
    last_refreshed_at: string | null;
}

interface Props {
    channels: { channels: number; shops: number } | null;
    tokens: Record<'shopee' | 'lazada' | 'tiktok', TokenSummary> | null;
    woocommerce: { source: string | null } | null;
}

const TOKEN_PLATFORMS = [
    { key: 'shopee', label: 'Shopee' },
    { key: 'lazada', label: 'Lazada' },
    { key: 'tiktok', label: 'TikTok' },
] as const;

/** one row of the settings list — where it goes, what it is, and its current state */
interface SettingsRow {
    key: string;
    url: string;
    icon: string;
    name: string;
    subtitle: string;
    description: string;
    status: ReactNode;
    note?: string;
}

function tokenStatus(s: TokenSummary) {
    if (s.connected === 0) return <ObjectStatus state="None">ยังไม่ได้เชื่อมต่อ</ObjectStatus>;
    if (s.problems > 0) return <ObjectStatus state="Negative" showDefaultIcon>{`${s.problems} token ใช้งานไม่ได้ — ต้องเชื่อมต่อใหม่`}</ObjectStatus>;

    return (
        <ObjectStatus state="Positive" showDefaultIcon>
            ใช้งานได้ทั้งหมด
        </ObjectStatus>
    );
}

/**
 * ระบบ > ตั้งค่ามาร์เก็ตเพลส — เมนูเดียวที่รวม ช่องทางขาย และหน้า Access Token ของ
 * Shopee / Lazada / TikTok กับ WooCommerce Connection ไว้เป็นรายการ (แบบรายการ sample ของ
 * SAP: ชื่อ | รายละเอียด | สถานะ | ›) คลิกแถวเพื่อเปิดหน้านั้น — แสดงตามสิทธิ์ (controller ส่ง
 * null มาให้ส่วนที่ไม่มีสิทธิ์)
 */
export default function MarketplaceSettings({ channels, tokens, woocommerce }: Props) {
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [{ title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' }];

    const rows: SettingsRow[] = [];
    if (channels) {
        rows.push({
            key: 'channels',
            url: '/catalog/channels',
            icon: 'chain-link',
            name: tNav('channels'),
            subtitle: 'Channels · Sales Platforms',
            description: 'ช่องทางขายและร้านค้าของแต่ละ platform — ซิงก์ร้าน และเลือก token ที่ร้านใช้',
            status: <ObjectStatus state="Information">{`${channels.channels} ช่องทาง · ${channels.shops} ร้านค้า`}</ObjectStatus>,
        });
    }
    if (tokens) {
        TOKEN_PLATFORMS.forEach((p) => {
            const s = tokens[p.key];
            rows.push({
                key: p.key,
                url: `/catalog/marketplace-connections/${p.key}`,
                icon: 'key',
                name: `${p.label} Access Token`,
                subtitle: `เชื่อมต่อแล้ว ${s.connected} ร้าน · ผูกกับร้านใน PIM ${s.linked}`,
                description: `ตั้งค่า App และเชื่อมต่อบัญชีผู้ขาย ${p.label} ด้วย token ของ PIM เอง`,
                status: tokenStatus(s),
                note: s.last_refreshed_at ? `รีเฟรชล่าสุด ${new Date(s.last_refreshed_at).toLocaleString('th-TH')}` : undefined,
            });
        });
        rows.push({
            key: 'token-health',
            url: '/catalog/marketplace-settings/token-health',
            icon: 'stethoscope',
            name: 'สุขภาพ Token',
            subtitle: 'Shopee · Lazada · TikTok',
            description: 'token ไหนมีปัญหา/ใกล้หมดอายุ และร้านไหนยังเรียก API ผ่าน n8n — ใช้เช็คก่อนเลิกใช้ n8n',
            status: TOKEN_PLATFORMS.some((p) => tokens[p.key].problems > 0) ? (
                <ObjectStatus state="Negative" showDefaultIcon>
                    มี token ที่ใช้งานไม่ได้
                </ObjectStatus>
            ) : (
                <ObjectStatus state="Positive" showDefaultIcon>
                    ไม่มี token ที่ใช้งานไม่ได้
                </ObjectStatus>
            ),
        });
    }
    if (woocommerce) {
        rows.push({
            key: 'woocommerce',
            url: '/catalog/marketplace-connections/woocommerce',
            icon: 'workflow-tasks',
            name: 'WooCommerce Connection',
            subtitle: 'REST API key ของเว็บไซต์',
            description: 'ตั้งค่า URL และ Consumer Key / Secret ของร้าน WooCommerce',
            status: woocommerce.source ? (
                <ObjectStatus state="Positive" showDefaultIcon>
                    {woocommerce.source === 'env' ? 'ตั้งค่าแล้ว (จากไฟล์ .env)' : 'ตั้งค่าแล้ว'}
                </ObjectStatus>
            ) : (
                <ObjectStatus state="None">ยังไม่ได้ตั้งค่า</ObjectStatus>
            ),
        });
    }

    // sap.m list of samples: Name | Description, a navigation arrow at the end (here plus the current state)
    const columns: FioriResponsiveColumn<SettingsRow>[] = [
        {
            key: 'name',
            header: 'ชื่อ',
            priority: 'always',
            minWidth: 260,
            render: (row) => (
                <div className={styles.settingsName}>
                    <Icon name={row.icon} className={styles.settingsIcon} />
                    <div>
                        <Text className={styles.settingsTitle}>{row.name}</Text>
                        <Text className={styles.muted}>{row.subtitle}</Text>
                    </div>
                </div>
            ),
        },
        { key: 'description', header: 'รายละเอียด', priority: 'medium', minWidth: 320, render: (row) => <Text>{row.description}</Text> },
        {
            key: 'status',
            header: 'สถานะ',
            priority: 'high',
            minWidth: 220,
            render: (row) => (
                <div className={styles.settingsStatus}>
                    {row.status}
                    {row.note && <Text className={styles.muted}>{row.note}</Text>}
                </div>
            ),
        },
        {
            key: 'nav',
            header: '',
            priority: 'always',
            align: 'right',
            width: 48,
            hideInPopin: true,
            render: () => <Icon name="slim-arrow-right" className={styles.settingsArrow} accessibleName="เปิด" />,
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('marketplaceSettings')} />
            <div className={styles.page} style={{ padding: '2rem' }}>
                <div style={{ marginBottom: '1.5rem' }}>
                    <Title level="H4" size="H4" wrappingType="Normal" className={styles.pageTitle}>
                        {tNav('marketplaceSettings')}
                    </Title>
                    <Text className={styles.subtitle}>ช่องทางขาย ร้านค้า และการเชื่อมต่อบัญชีผู้ขายของแต่ละ platform</Text>
                </div>

                <FioriResponsiveTable<SettingsRow>
                    columns={columns}
                    rows={rows}
                    getRowKey={(row) => row.key}
                    onRowClick={(row) => router.visit(row.url)}
                    emptyMessage="ไม่มีรายการที่คุณมีสิทธิ์เข้าถึง"
                />
            </div>
        </AppLayout>
    );
}
