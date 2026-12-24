import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/connected.js';
import '@ui5/webcomponents-icons/dist/history.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import '@ui5/webcomponents-icons/dist/tree.js';
import { Icon, Text, Title } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

import styles from './marketplace.module.css';

const PLATFORMS = [
    { key: 'shopee', label: 'Shopee' },
    { key: 'lazada', label: 'Lazada' },
    { key: 'tiktok', label: 'TikTok' },
    { key: 'woocommerce', label: 'WooCommerce' },
] as const;

const ALL_PLATFORMS = PLATFORMS.map((p) => p.label).join(' · ');
const EVERY_SHOP = 'ทุกร้าน · ทุกแพลตฟอร์ม';

interface HubRow {
    url: string;
    icon: string;
    name: string;
    subtitle: string;
    description: string;
}

/**
 * มาสเตอร์ > มาร์เก็ตเพลส — หน้ารวมของกลุ่มเมนู มาร์เก็ตเพลส: รายการของทุกหน้าในกลุ่ม (แบบรายการ
 * sample ของ SAP: ชื่อ | รายละเอียด | ›) คลิกแถวเพื่อเปิดหน้านั้น — ชื่อตรงกับเมนู (nav.json)
 * "รายการการเชื่อมต่อ" โชว์เมื่อมีสิทธิ์ marketplace_{platform}.list_marketplace_{platform}
 * อย่างน้อยหนึ่ง platform เหมือนที่ controller เช็ค
 */
export default function MarketplaceHub() {
    const { t: tNav } = useTranslation('nav');
    const permissions = usePage<SharedData>().props.auth.permissions || [];
    const connectPlatforms = PLATFORMS.filter((p) => permissions.includes(`marketplace_${p.key}.list_marketplace_${p.key}`));
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
    ];

    const rows: HubRow[] = [
        {
            url: '/catalog/marketplace/product-master',
            icon: 'product',
            name: tNav('marketplaceProductMaster'),
            subtitle: ALL_PLATFORMS,
            description: 'ตารางสินค้าทั้งหมดที่ดึงมาจากทุกร้าน แยกตาม platform — ราคา สต็อก สถานะ แบรนด์ หมวดหมู่ และสินค้าใน PIM ที่จับคู่ไว้',
        },
        {
            url: '/catalog/marketplace/listing-search',
            icon: 'chain-link',
            name: tNav('marketplaceListingSearch'),
            subtitle: EVERY_SHOP,
            description:
                'รายการผูกข้อมูลสินค้า — listing ของทุกร้านกับสิ่งที่ผูกกับ PIM (รหัสสินค้า หมวดหมู่ แบรนด์) ค้นหาด้วยเลขสินค้า และฉบับร่างสินค้า',
        },
        {
            url: '/catalog/marketplace/category-binding',
            icon: 'tree',
            name: tNav('marketplaceCategoryBinding'),
            subtitle: 'Lazada · Shopee · TikTok · WooCommerce',
            description: 'กลุ่มสินค้าของ PIM กับหมวดหมู่ที่ใช้บนแต่ละมาร์เกตเพลส — แมพแล้ว / ยังไม่แมพ และแมพหมวดหมู่ของแต่ละแพลตฟอร์ม',
        },
        {
            url: '/catalog/marketplace/attribute-binding',
            icon: 'list',
            name: tNav('marketplaceAttributeBinding'),
            subtitle: 'Lazada · Shopee · TikTok · WooCommerce',
            description: 'แอตทริบิวต์ของแต่ละมาร์เกตเพลส ตามหมวดหมู่ที่ผูกไว้ กับแอตทริบิวต์ PIM ที่ส่งค่าไป — แมพแล้ว / ยังไม่แมพ',
        },
        {
            url: '/catalog/marketplace/listing-sync',
            icon: 'synchronize',
            name: tNav('listingSync'),
            subtitle: EVERY_SHOP,
            description: 'ดึง listing ล่าสุดของแต่ละร้านมาเก็บใน PIM แล้วจับคู่อัตโนมัติด้วย SKU — สถานะการซิงค์ของทุกร้าน',
        },
        {
            url: '/catalog/marketplace/listing-sync/history',
            icon: 'history',
            name: tNav('listingSyncHistory'),
            subtitle: EVERY_SHOP,
            description: 'การซิงค์ล่าสุดของทุกร้าน ทั้งที่กดเองและที่ระบบซิงค์อัตโนมัติทุกคืน พร้อมผลและข้อผิดพลาด',
        },
        ...(connectPlatforms.length > 0
            ? [
                  {
                      url: '/catalog/marketplace/connect',
                      icon: 'connected',
                      name: tNav('marketplaceConnect'),
                      subtitle: connectPlatforms.map((p) => p.label).join(' · '),
                      description: 'จัดการร้านค้าและการเชื่อมต่อบัญชีผู้ขายของแต่ละ platform',
                  },
              ]
            : []),
    ];

    const columns: FioriResponsiveColumn<HubRow>[] = [
        {
            key: 'name',
            header: 'ชื่อ',
            priority: 'always',
            minWidth: 280,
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
        { key: 'description', header: 'รายละเอียด', priority: 'medium', minWidth: 360, render: (row) => <Text>{row.description}</Text> },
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
            <Head title={tNav('marketplace')} />
            <div className={styles.page} style={{ padding: '2rem' }}>
                <div style={{ marginBottom: '1.5rem' }}>
                    <Title level="H4" size="H4" wrappingType="Normal" className={styles.pageTitle}>
                        {tNav('marketplace')}
                    </Title>
                    <Text className={styles.subtitle}>ข้อมูลสินค้าที่ดึงมาจาก Shopee, Lazada, TikTok และ WooCommerce</Text>
                </div>

                <FioriResponsiveTable<HubRow>
                    columns={columns}
                    rows={rows}
                    getRowKey={(row) => row.url}
                    onRowClick={(row) => router.visit(row.url)}
                />
            </div>
        </AppLayout>
    );
}
