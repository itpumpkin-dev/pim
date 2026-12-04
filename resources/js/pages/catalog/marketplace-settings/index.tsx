import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/key.js';
import '@ui5/webcomponents-icons/dist/stethoscope.js';
import '@ui5/webcomponents-icons/dist/workflow-tasks.js';
import { Avatar, Card, CardHeader, ObjectStatus, Text, Title } from '@ui5/webcomponents-react';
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

function SettingsCard({ url, title, subtitle, icon, children }: { url: string; title: string; subtitle: string; icon: string; children: ReactNode }) {
    return (
        <Card
            className={styles.hubCard}
            header={
                <CardHeader
                    interactive
                    onClick={() => router.visit(url)}
                    titleText={title}
                    subtitleText={subtitle}
                    avatar={<Avatar icon={icon} shape="Square" size="S" colorScheme="Accent6" />}
                />
            }
        >
            <div className={styles.hubCardContent} style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
                {children}
            </div>
        </Card>
    );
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
 * Shopee / Lazada / TikTok กับ WooCommerce Connection ไว้เป็นการ์ด แต่ละใบมีสถานะย่อ
 * (การ์ดโชว์ตามสิทธิ์ — controller ส่ง null มาให้ส่วนที่ไม่มีสิทธิ์)
 */
export default function MarketplaceSettings({ channels, tokens, woocommerce }: Props) {
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [{ title: tNav('marketplaceSettings'), href: '/catalog/marketplace-settings' }];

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

                <div className={styles.tileGrid}>
                    {channels && (
                        <SettingsCard url="/catalog/channels" title={tNav('channels')} subtitle="Channels · Sales Platforms" icon="chain-link">
                            <Text className={styles.muted}>ช่องทางขายและร้านค้าของแต่ละ platform — ซิงก์ร้าน และเลือก token ที่ร้านใช้</Text>
                            <ObjectStatus state="Information">{`${channels.channels} ช่องทาง · ${channels.shops} ร้านค้า`}</ObjectStatus>
                        </SettingsCard>
                    )}

                    {tokens &&
                        TOKEN_PLATFORMS.map((p) => {
                            const s = tokens[p.key];

                            return (
                                <SettingsCard
                                    key={p.key}
                                    url={`/catalog/marketplace-connections/${p.key}`}
                                    title={`${p.label} Access Token`}
                                    subtitle={`เชื่อมต่อแล้ว ${s.connected} ร้าน · ผูกกับร้านใน PIM ${s.linked}`}
                                    icon="key"
                                >
                                    <Text className={styles.muted}>ตั้งค่า App และเชื่อมต่อบัญชีผู้ขาย {p.label} ด้วย token ของ PIM เอง</Text>
                                    {tokenStatus(s)}
                                    {s.last_refreshed_at && (
                                        <Text className={styles.muted}>รีเฟรชล่าสุด {new Date(s.last_refreshed_at).toLocaleString('th-TH')}</Text>
                                    )}
                                </SettingsCard>
                            );
                        })}

                    {tokens && (
                        <SettingsCard
                            url="/catalog/marketplace-settings/token-health"
                            title="สุขภาพ Token"
                            subtitle="Shopee · Lazada · TikTok"
                            icon="stethoscope"
                        >
                            <Text className={styles.muted}>
                                token ไหนมีปัญหา/ใกล้หมดอายุ และร้านไหนยังเรียก API ผ่าน n8n — ใช้เช็คก่อนเลิกใช้ n8n
                            </Text>
                            {TOKEN_PLATFORMS.some((p) => tokens[p.key].problems > 0) ? (
                                <ObjectStatus state="Negative" showDefaultIcon>
                                    มี token ที่ใช้งานไม่ได้
                                </ObjectStatus>
                            ) : (
                                <ObjectStatus state="Positive" showDefaultIcon>
                                    ไม่มี token ที่ใช้งานไม่ได้
                                </ObjectStatus>
                            )}
                        </SettingsCard>
                    )}

                    {woocommerce && (
                        <SettingsCard
                            url="/catalog/marketplace-connections/woocommerce"
                            title="WooCommerce Connection"
                            subtitle="REST API key ของเว็บไซต์"
                            icon="workflow-tasks"
                        >
                            <Text className={styles.muted}>ตั้งค่า URL และ Consumer Key / Secret ของร้าน WooCommerce</Text>
                            {woocommerce.source ? (
                                <ObjectStatus state="Positive" showDefaultIcon>
                                    {woocommerce.source === 'env' ? 'ตั้งค่าแล้ว (จากไฟล์ .env)' : 'ตั้งค่าแล้ว'}
                                </ObjectStatus>
                            ) : (
                                <ObjectStatus state="None">ยังไม่ได้ตั้งค่า</ObjectStatus>
                            )}
                        </SettingsCard>
                    )}
                </div>
            </div>
        </AppLayout>
    );
}
