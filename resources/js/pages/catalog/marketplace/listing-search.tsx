import { FioriMessageStrip } from '@/components/fiori-form';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import { ProductAvatar } from '@/components/product-avatar';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/alert.js';
import '@ui5/webcomponents-icons/dist/question-mark.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import { Button, Input, Label, ObjectStatus } from '@ui5/webcomponents-react';
import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { useTranslation } from 'react-i18next';

import { ListingMappingDialog } from './listing-mapping-dialog';
import { PlatformBadge, type Platform } from './listing-sync-ui';
import { Body, Caption } from './marketplace-ui';
import pm from './product-matching.module.css';

interface Row {
    id: number;
    image_url: string | null;
    name: string | null;
    seller_sku: string | null;
    item_id: string;
    /** '' for an item with a single SKU */
    variant_id: string;
    platform: Platform | null;
    platform_label: string | null;
    shop: string | null;
    status: string | null;
    is_active: boolean;
    price: string | null;
    quantity: number | null;
    /** whether what the "จัดการ" dialog binds is all in place (ListingBindingStatus) */
    binding: { state: 'complete' | 'incomplete' | 'unknown'; missing: string[] };
    /** null: the item's detail was never fetched — category / brand unknown */
    detail: { category: string | null; category_id: string | null; brand: string | null } | null;
}

const BINDING: Record<Row['binding']['state'], { icon: string; label: string; color: string }> = {
    complete: { icon: 'sys-enter-2', label: 'ผูกครบแล้ว', color: 'var(--sapPositiveElementColor)' },
    incomplete: { icon: 'alert', label: 'ยังผูกไม่ครบ', color: 'var(--sapCriticalElementColor)' },
    unknown: { icon: 'question-mark', label: 'ยังไม่รู้', color: 'var(--sapNeutralElementColor)' },
};

interface Props {
    q: string;
    hasShops: boolean;
    /** null: nothing searched yet */
    results: { rows: Row[]; truncated: boolean } | null;
}

const PAGE_URL = '/catalog/marketplace/listing-search';
const LIMIT = 500;
const LOW_STOCK = 5;

const money = (v: string | null) => (v === null || v === '' ? null : `฿${Number(v).toLocaleString('th-TH', { maximumFractionDigits: 2 })}`);
const NOT_FETCHED = 'ยังไม่ได้ดึงรายละเอียดของสินค้านี้';

/**
 * "ค้นหารายการสินค้ามาร์เกตเพลส": type a product number, get every listing of it on every
 * marketplace shop the user can access — from the stored listing sync, not the platforms' APIs.
 * See MarketplaceListingSearchController.
 */
export default function ListingSearch({ q, hasShops, results }: Props) {
    const { t: tNav } = useTranslation('nav');
    // the same name as its menu item
    const pageTitle = tNav('marketplaceListingSearch');
    const [search, setSearch] = useState(q);
    const [loading, setLoading] = useState(false);
    // the row whose "จัดการ" dialog is open
    const [managing, setManaging] = useState<Row | null>(null);
    const savedInDialog = useRef(false);
    // back / forward between searches
    useEffect(() => setSearch(q), [q]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: pageTitle, href: PAGE_URL },
    ];

    const submit = () => {
        const value = search.trim();
        if (!value) return;
        router.get(
            PAGE_URL,
            { q: value },
            { preserveState: true, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) },
        );
    };

    // the column header sort and filters, over the found rows
    const foundRows = results?.rows ?? [];
    const table = useClientTable(foundRows, {
        binding: { type: 'option', value: (row) => row.binding.state },
        name: { type: 'text', value: (row) => [row.name, row.seller_sku] },
        item_id: { type: 'text' },
        variant_id: { type: 'text' },
        platform: { type: 'option' },
        shop: { type: 'text' },
        status: { type: 'text' },
        price: { type: 'text', value: (row) => (row.price === null || row.price === '' ? null : Number(row.price)) },
        quantity: { type: 'text' },
        category: { type: 'text', value: (row) => row.detail?.category },
        brand: { type: 'text', value: (row) => row.detail?.brand },
    });
    const header = (key: string, options?: { value: string; label: string }[]) => ({
        sort: table.sortFor(key),
        filter: table.filterFor(key, options),
    });
    const platformOptions = [
        ...new Map(foundRows.filter((row) => row.platform).map((row) => [row.platform as string, row.platform_label ?? String(row.platform)])),
    ].map(([value, label]) => ({ value, label }));

    const columns: SmartTableColumn<Row>[] = [
        {
            key: 'binding',
            header: 'สถานะ',
            ...header(
                'binding',
                Object.entries(BINDING).map(([value, b]) => ({ value, label: b.label })),
            ),
            priority: 'always',
            minWidth: 64,
            render: (row) => {
                const b = BINDING[row.binding.state];
                const tip = row.binding.state === 'complete' ? b.label : `${b.label}: ${row.binding.missing.join(', ')}`;
                return (
                    <Button
                        design="Transparent"
                        icon={b.icon}
                        tooltip={`${tip} — คลิกเพื่อจัดการ`}
                        accessibleName={tip}
                        // the Transparent button draws its icon in its text color
                        style={{ '--sapButton_Lite_TextColor': b.color, '--sapButton_Hover_TextColor': b.color } as CSSProperties}
                        onClick={(e) => {
                            e.stopPropagation();
                            setManaging(row);
                        }}
                    />
                );
            },
        },
        {
            key: 'image',
            header: 'รูปภาพสินค้า',
            priority: 'always',
            minWidth: 80,
            render: (row) => <ProductAvatar src={row.image_url} />,
        },
        {
            key: 'name',
            header: 'ชื่อสินค้า',
            ...header('name'),
            priority: 'always',
            minWidth: 260,
            render: (row) => (
                <div className={pm.cellStack}>
                    <Body style={{ fontWeight: 600 }}>{row.name || '—'}</Body>
                    {row.seller_sku && <Caption mono>{row.seller_sku}</Caption>}
                </div>
            ),
        },
        {
            key: 'item_id',
            header: 'itemId',
            ...header('item_id'),
            priority: 'high',
            minWidth: 130,
            render: (row) => <Caption mono>{row.item_id}</Caption>,
        },
        {
            key: 'variant_id',
            header: 'modelId / skuId',
            ...header('variant_id'),
            priority: 'high',
            minWidth: 140,
            render: (row) => (row.variant_id ? <Caption mono>{row.variant_id}</Caption> : <Body>—</Body>),
        },
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            ...header('platform', platformOptions),
            priority: 'high',
            minWidth: 110,
            render: (row) => <PlatformBadge platform={row.platform} label={row.platform_label} />,
        },
        {
            key: 'shop',
            header: 'ร้านค้า',
            ...header('shop'),
            priority: 'high',
            minWidth: 150,
            render: (row) => <Body>{row.shop ?? '—'}</Body>,
        },
        {
            // เปิดขาย = เขียว, ไม่ได้ขาย = แดง; the platform's own status word as the text
            key: 'status',
            header: 'สถานะสินค้า',
            ...header('status'),
            priority: 'high',
            minWidth: 110,
            render: (row) => (
                <ObjectStatus state={row.is_active ? 'Positive' : 'Negative'} showDefaultIcon>
                    {row.status ?? (row.is_active ? 'active' : 'inactive')}
                </ObjectStatus>
            ),
        },
        {
            key: 'price',
            header: 'ราคา',
            ...header('price'),
            priority: 'high',
            align: 'right',
            minWidth: 100,
            render: (row) => {
                const price = money(row.price);
                return price ? <Body>{price}</Body> : <ObjectStatus state="Critical">ไม่มีราคา</ObjectStatus>;
            },
        },
        {
            // หมด = แดง, เหลือน้อย = ส้ม, พอ = เขียว
            key: 'quantity',
            header: 'คลัง / สต๊อก',
            ...header('quantity'),
            priority: 'high',
            align: 'right',
            minWidth: 100,
            render: (row) =>
                row.quantity === null ? (
                    <Body>—</Body>
                ) : (
                    <ObjectStatus
                        state={row.quantity <= 0 ? 'Negative' : row.quantity <= LOW_STOCK ? 'Critical' : 'Positive'}
                        title={row.quantity <= 0 ? 'สินค้าหมด' : row.quantity <= LOW_STOCK ? `เหลือน้อย (≤ ${LOW_STOCK})` : undefined}
                    >
                        {row.quantity.toLocaleString('th-TH')}
                    </ObjectStatus>
                ),
        },
        {
            key: 'category',
            header: 'หมวดหมู่',
            ...header('category'),
            priority: 'medium',
            minWidth: 180,
            render: (row) =>
                row.detail ? (
                    <div className={pm.cellStack}>
                        <Body>{row.detail.category ?? '—'}</Body>
                        {row.detail.category_id && <Caption mono>{row.detail.category_id}</Caption>}
                    </div>
                ) : (
                    <Label title={NOT_FETCHED}>—</Label>
                ),
        },
        {
            key: 'brand',
            header: 'แบรนด์',
            ...header('brand'),
            priority: 'medium',
            minWidth: 130,
            render: (row) => (row.detail ? <Body>{row.detail.brand ?? '—'}</Body> : <Label title={NOT_FETCHED}>—</Label>),
        },
        {
            key: 'manage',
            header: 'จัดการ',
            priority: 'always',
            minWidth: 100,
            render: (row) => (
                <Button
                    design="Transparent"
                    icon="action-settings"
                    onClick={(e) => {
                        e.stopPropagation();
                        setManaging(row);
                    }}
                >
                    จัดการ
                </Button>
            ),
        },
    ];

    const rows = results?.rows ?? [];
    const notFetched = rows.filter((row) => !row.detail).length;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description="กรอกเลขสินค้า (SKU ของ PIM, Seller SKU, itemId หรือ modelId / skuId) แล้วกดค้นหา — แสดงสินค้านั้นในทุกร้านของทุกมาร์เกตเพลสที่คุณมีสิทธิ์ จากข้อมูลที่ซิงค์ไว้ล่าสุด"
                filterBar={
                    <div style={{ display: 'flex', gap: '0.5rem', alignItems: 'center', maxWidth: '36rem' }}>
                        <Input
                            value={search}
                            placeholder="เลขสินค้า เช่น SKU, itemId, skuId"
                            accessibleName="เลขสินค้า"
                            showClearIcon
                            style={{ flex: 1 }}
                            onInput={(e) => setSearch(e.target.value ?? '')}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') submit();
                            }}
                        />
                        <Button design="Emphasized" icon="search" disabled={!search.trim() || loading} onClick={() => submit()}>
                            ค้นหา
                        </Button>
                    </div>
                }
            >
                {!hasShops ? (
                    <FioriMessageStrip severity="information">ไม่มีร้านที่คุณมีสิทธิ์เข้าถึง</FioriMessageStrip>
                ) : results === null ? (
                    <FioriMessageStrip severity="information">กรอกเลขสินค้าแล้วกดค้นหา เพื่อดูสินค้านั้นในทุกมาร์เกตเพลส</FioriMessageStrip>
                ) : (
                    <>
                        {results.truncated && (
                            <FioriMessageStrip severity="warning">
                                พบมากกว่า {LIMIT.toLocaleString('th-TH')} รายการ — แสดงเฉพาะ {LIMIT.toLocaleString('th-TH')} รายการแรก
                            </FioriMessageStrip>
                        )}
                        {notFetched > 0 && (
                            <FioriMessageStrip severity="information">
                                {notFetched} รายการยังไม่ได้ดึงรายละเอียดจากแพลตฟอร์ม จึงยังไม่มีหมวดหมู่และแบรนด์ (แสดงเป็น —)
                            </FioriMessageStrip>
                        )}
                        <SmartTable<Row>
                            tableId="marketplace-listing-search"
                            title={`ผลการค้นหา "${q}"`}
                            count={table.rows.length}
                            columns={columns}
                            rows={table.rows}
                            getRowKey={(row) => row.id}
                            rowHeight={56}
                            loading={loading}
                            rowHighlight={(row) => (row.is_active ? 'None' : 'Negative')}
                            emptyMessage={`ไม่พบสินค้าเลข "${q}" ในมาร์เกตเพลส`}
                        />
                    </>
                )}
            </ListReportPage>
            <ListingMappingDialog
                listing={managing}
                onSaved={() => (savedInDialog.current = true)}
                onClose={() => {
                    setManaging(null);
                    // a link saved there can change which rows this search finds
                    if (savedInDialog.current) {
                        savedInDialog.current = false;
                        router.reload({ only: ['results'] });
                    }
                }}
            />
        </AppLayout>
    );
}
