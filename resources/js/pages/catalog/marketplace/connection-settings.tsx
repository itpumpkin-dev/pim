import { ShopTokenSourceCell, type ShopTokenSource } from '@/components/catalog/shop-token-source';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SmartFilterBar } from '@/components/list-report/smart-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import { FilterGroupItem, ObjectStatus, Option, Select } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

import styles from './marketplace.module.css';

type MarketplacePlatform = 'shopee' | 'lazada' | 'tiktok' | 'woocommerce';

const PLATFORM_LABEL: Record<string, string> = {
    shopee: 'Shopee',
    lazada: 'Lazada',
    tiktok: 'TikTok',
    woocommerce: 'WooCommerce',
};
// สีเดียวกับคอลัมน์ Platform ใน product-master.tsx
const PLATFORM_STATE: Record<string, 'Critical' | 'Information' | 'Positive' | 'Indication05'> = {
    shopee: 'Critical',
    lazada: 'Information',
    tiktok: 'Indication05',
    woocommerce: 'Positive',
};

interface ShopItem {
    id: number;
    code: string;
    name: string;
    lazada_seller_account_id: number | null;
    shopee_seller_account_id: string | null;
    tiktok_seller_account_id: number | null;
    token_source?: ShopTokenSource;
    is_active: boolean;
    platform: MarketplacePlatform;
}

interface Props {
    /** เฉพาะ platform ที่ผู้ใช้มีสิทธิ์ marketplace_{platform}.list_marketplace_{platform} */
    platforms: { value: MarketplacePlatform; label: string }[];
    /** ตัวกรองปัจจุบัน — null = ทุก platform */
    platform: MarketplacePlatform | null;
    shops: ShopItem[];
}

/**
 * "ตั้งค่าการเชื่อมต่อ" (มาสเตอร์ > มาร์เก็ตเพลส > ตั้งค่าการเชื่อมต่อ — การ์ดจาก marketplace-hub.tsx
 * พามาที่นี่) หน้าเดียวรวมทุกแพลตฟอร์ม กรอง platform ด้วย SegmentedButton (?platform=) — ตาราง
 * ร้านค้า (SalesPlatformShop) โชว์อย่างเดียวก่อน ยังไม่มีเพิ่ม/แก้ไข/ลบในหน้านี้ (ใช้หน้า
 * Catalog > ช่องทางขาย > Platforms (/catalog/sales-platforms) ที่มี CRUD ครบไปพลางก่อน) — ดู
 * SalesPlatformController::connectionSettings()
 */
export default function MarketplaceConnectionSettings({ platforms, platform, shops }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('master'), href: '#' },
        { title: tNav('marketplace'), href: '/catalog/marketplace' },
        { title: tNav('marketplaceConnect'), href: '#' },
    ];

    // คอลัมน์เดียวกับตาราง ShopItem ใน salesPlatforms/index.tsx (ชื่อ/โค้ด,
    // บัญชีที่เชื่อมโยง, สถานะเปิดใช้งาน) — ไม่มีคอลัมน์ action เพราะหน้านี้ยัง
    // เป็นแค่ list ดูอย่างเดียว
    // the column header sort and filters, over the shops of the platform filter
    const table = useClientTable(shops, {
        shop: { type: 'text', value: (shop) => [shop.name, shop.code] },
        platform: { type: 'option', options: platforms },
        // which account the shop's token comes from: PIM / n8n / none
        linkedAccount: { type: 'option', value: (shop) => shop.token_source?.source ?? null },
        active: { type: 'boolean', value: (shop) => shop.is_active },
    });
    const header = (key: string, options?: { value: string; label: string }[]) => ({
        sort: table.sortFor(key),
        filter: table.filterFor(key, options),
    });

    const shopColumns: SmartTableColumn<ShopItem>[] = [
        {
            key: 'shop',
            header: t('shopsLabel'),
            ...header('shop'),
            priority: 'always',
            render: (shop) => (
                <div>
                    <div style={{ fontWeight: 600, fontSize: 'var(--sapFontSize)', color: 'var(--sapTextColor)' }}>{shop.name}</div>
                    <span className={styles.caption}>{shop.code}</span>
                </div>
            ),
        },
        {
            key: 'platform',
            header: 'Platform',
            ...header('platform'),
            priority: 'high',
            render: (shop) => (
                <ObjectStatus state={PLATFORM_STATE[shop.platform] ?? 'None'} inverted>
                    {PLATFORM_LABEL[shop.platform] ?? shop.platform}
                </ObjectStatus>
            ),
        },
        {
            key: 'linkedAccount',
            header: t('linkedPlatformAccount'),
            ...header('linkedAccount', [
                { value: 'pim', label: 'PIM' },
                { value: 'n8n', label: 'n8n' },
            ]),
            priority: 'high',
            render: (shop) => <ShopTokenSourceCell platformLabel={PLATFORM_LABEL[shop.platform] ?? shop.platform} value={shop.token_source} />,
        },
        {
            key: 'active',
            header: t('shopActive'),
            ...header('active'),
            priority: 'medium',
            render: (shop) => (shop.is_active ? <FioriStatus label={t('shopActive')} tone="success" /> : <FioriStatus label="-" tone="neutral" />),
        },
    ];

    const choosePlatform = (value: string) =>
        router.get('/catalog/marketplace/connect', value ? { platform: value } : {}, { preserveScroll: true, preserveState: true });

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('marketplaceConnect')} />
            <ListReportPage
                title={tNav('marketplaceConnect')}
                description="ร้านค้าและบัญชีผู้ขายที่เชื่อมต่อของแต่ละ platform"
                filterBar={
                    <SmartFilterBar<{ platform: string }>
                        id="marketplace-connect"
                        value={{ platform: platform ?? '' }}
                        standardValue={{ platform: '' }}
                        onApplyVariant={(v) => choosePlatform(v.platform)}
                        activeCount={platform ? 1 : 0}
                    >
                        <FilterGroupItem filterKey="platform" label="Platform" active={Boolean(platform)}>
                            <Select
                                accessibleName="Platform"
                                value={platform ?? ''}
                                onChange={(e) => choosePlatform(e.detail.selectedOption.value ?? '')}
                            >
                                <Option value="">ทุก platform</Option>
                                {platforms.map((p) => (
                                    <Option key={p.value} value={p.value}>
                                        {p.label}
                                    </Option>
                                ))}
                            </Select>
                        </FilterGroupItem>
                    </SmartFilterBar>
                }
            >
                <SmartTable
                    tableId="marketplace-connect-shops"
                    title="ร้านค้า"
                    columns={shopColumns}
                    rows={table.rows}
                    getRowKey={(shop) => shop.id}
                    emptyMessage={t('noShopsYet')}
                />
            </ListReportPage>
        </AppLayout>
    );
}
