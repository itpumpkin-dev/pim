import { FioriMessageStrip } from '@/components/fiori-form';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import { ProductAvatar } from '@/components/product-avatar';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/alert.js';
import '@ui5/webcomponents-icons/dist/document-text.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/question-mark.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import { Bar, Button, Dialog, Input, Label, ObjectStatus } from '@ui5/webcomponents-react';
import { useEffect, useRef, useState, type CSSProperties } from 'react';
import { useTranslation } from 'react-i18next';

import { ListingMappingDialog } from './listing-mapping-dialog';
import { PlatformBadge, type Platform } from './listing-sync-ui';
import { Body, Caption } from './marketplace-ui';
import pm from './product-matching.module.css';

interface Row {
    id: number;
    /** the PIM product it is linked to (a bundle: its products); null: not linked */
    sku: string | null;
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
    /** null: nothing searched (the list shows) */
    results: { rows: Row[]; truncated: boolean } | null;
    /** รายการผูกข้อมูลสินค้า: every listing of the user's shops, a page of them; null while a search shows */
    list: { data: Row[]; current_page: number; last_page: number; total: number } | null;
    shops: { value: string; label: string }[];
    filters: ServerTableFilters & { per_page: number };
    /** ฉบับร่างสินค้า (?view=drafts): the new products drafted in the E-Commerce work grid, not sent yet */
    drafts: DraftRow[] | null;
}

interface DraftRow {
    id: number;
    sku: string | null;
    name: string | null;
    platform: Platform | null;
    platform_label: string | null;
    shop: string | null;
    /** the platform's category / brand it goes up with, and the PIM ones they came from */
    platform_category: string | null;
    platform_brand: string | null;
    category: string | null;
    brand: string | null;
    created_by: string | null;
    created_at: string | null;
    updated_by: string | null;
    updated_at: string | null;
}

const DRAFTS_TITLE = 'ฉบับร่างสินค้า';
const DRAFT_EDIT_URL = (id: number) => `/catalog/online-products/new/${id}/edit`;

const PAGE_URL = '/catalog/marketplace/listing-search';
const LIST_TITLE = 'รายการผูกข้อมูลสินค้า';
const PLATFORM_OPTIONS = [
    { value: 'lazada', label: 'Lazada' },
    { value: 'shopee', label: 'Shopee' },
    { value: 'tiktok', label: 'TikTok' },
    { value: 'woocommerce', label: 'WooCommerce' },
];
const LIMIT = 500;
const LOW_STOCK = 5;

const money = (v: string | null) => (v === null || v === '' ? null : `฿${Number(v).toLocaleString('th-TH', { maximumFractionDigits: 2 })}`);
const NOT_FETCHED = 'ยังไม่ได้ดึงรายละเอียดของสินค้านี้';

/**
 * "ค้นหารายการสินค้ามาร์เกตเพลส": first รายการผูกข้อมูลสินค้า — every listing of the shops the user
 * can access with what is bound to it (paged on the server); "ค้นหารายการสินค้า" takes a product
 * number and shows every listing of it on every marketplace shop; "ฉบับร่างสินค้า" lists the new
 * products drafted in the E-Commerce work grid. From the stored listing sync, not the platforms'
 * APIs. See MarketplaceListingSearchController.
 */
export default function ListingSearch({ q, hasShops, results, list, shops, filters, drafts }: Props) {
    const { t: tNav } = useTranslation('nav');
    // the same name as its menu item
    const pageTitle = tNav('marketplaceListingSearch');
    const [search, setSearch] = useState(q);
    const [loading, setLoading] = useState(false);
    const [searchOpen, setSearchOpen] = useState(false);
    // the row whose "จัดการ" dialog is open
    const [managing, setManaging] = useState<Row | null>(null);
    const savedInDialog = useRef(false);
    // back / forward between searches
    useEffect(() => setSearch(q), [q]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        // opened by a button of รายการสินค้า (no menu item of its own)
        { title: tNav('marketplaceProductMaster'), href: '/catalog/marketplace/product-master' },
        { title: pageTitle, href: PAGE_URL },
    ];

    const submit = () => {
        const value = search.trim();
        if (!value) return;
        setSearchOpen(false);
        router.get(
            PAGE_URL,
            { q: value },
            { preserveState: true, preserveScroll: true, onStart: () => setLoading(true), onFinish: () => setLoading(false) },
        );
    };
    const backToList = () => router.get(PAGE_URL, {}, { onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    // the list: column header sort and filters on the server (TableQuery), with its rows per page
    const perPage = filters.per_page;
    const listTable = useServerTable(PAGE_URL, filters, { search: undefined, per_page: perPage }, { onBusy: setLoading });
    const searching = results !== null;
    const showDrafts = drafts !== null;
    const openDrafts = () => router.get(PAGE_URL, { view: 'drafts' }, { onStart: () => setLoading(true), onFinish: () => setLoading(false) });

    // ฉบับร่างสินค้า: all in the browser, column header sort and filters there
    const draftRows = drafts ?? [];
    const draftTable = useClientTable(draftRows, {
        sku: { type: 'text' },
        name: { type: 'text' },
        platform: { type: 'option' },
        shop: { type: 'text' },
        platform_category: { type: 'text', value: (d) => [d.platform_category, d.category] },
        platform_brand: { type: 'text', value: (d) => [d.platform_brand, d.brand] },
        created_at: { type: 'date' },
        updated_at: { type: 'date' },
    });
    const draftHeader = (key: string, options?: { value: string; label: string }[]) => ({
        sort: draftTable.sortFor(key),
        filter: draftTable.filterFor(key, options),
    });
    const draftPlatformOptions = [
        ...new Map(draftRows.filter((d) => d.platform).map((d) => [d.platform as string, d.platform_label ?? String(d.platform)])),
    ].map(([value, label]) => ({ value, label }));
    const nameWithPim = (platformValue: string | null, pimValue: string | null) =>
        platformValue || pimValue ? (
            <div className={pm.cellStack}>
                <Body>{platformValue ?? '—'}</Body>
                {pimValue && <Caption>PIM: {pimValue}</Caption>}
            </div>
        ) : (
            <Body>—</Body>
        );
    const whoWhen = (by: string | null, at: string | null) => (
        <div className={pm.cellStack}>
            <Body>{at ? formatDateTime(at) : '—'}</Body>
            {by && <Caption>{by}</Caption>}
        </div>
    );
    const draftColumns: SmartTableColumn<DraftRow>[] = [
        {
            key: 'sku',
            header: 'รหัสสินค้า',
            ...draftHeader('sku'),
            priority: 'always',
            minWidth: 130,
            render: (d) => <Caption mono>{d.sku ?? '—'}</Caption>,
        },
        {
            key: 'name',
            header: 'ชื่อสินค้า',
            ...draftHeader('name'),
            priority: 'always',
            minWidth: 260,
            render: (d) => <Body style={{ fontWeight: 600 }}>{d.name || '—'}</Body>,
        },
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            ...draftHeader('platform', draftPlatformOptions),
            priority: 'high',
            minWidth: 110,
            render: (d) => <PlatformBadge platform={d.platform} label={d.platform_label} />,
        },
        {
            key: 'shop',
            header: 'ร้านค้า',
            ...draftHeader('shop'),
            priority: 'high',
            minWidth: 150,
            render: (d) => <Body>{d.shop ?? '—'}</Body>,
        },
        {
            key: 'platform_category',
            header: 'หมวดหมู่',
            ...draftHeader('platform_category'),
            priority: 'medium',
            minWidth: 200,
            render: (d) => nameWithPim(d.platform_category, d.category),
        },
        {
            key: 'platform_brand',
            header: 'แบรนด์',
            ...draftHeader('platform_brand'),
            priority: 'medium',
            minWidth: 140,
            render: (d) => nameWithPim(d.platform_brand, d.brand),
        },
        {
            key: 'created_at',
            header: 'สร้างเมื่อ',
            ...draftHeader('created_at'),
            priority: 'low',
            minWidth: 150,
            render: (d) => whoWhen(d.created_by, d.created_at),
        },
        {
            key: 'updated_at',
            header: 'แก้ไขล่าสุด',
            ...draftHeader('updated_at'),
            priority: 'medium',
            minWidth: 150,
            render: (d) => whoWhen(d.updated_by, d.updated_at),
        },
        {
            key: 'manage',
            header: 'จัดการ',
            priority: 'always',
            minWidth: 100,
            render: (d) => (
                <Button
                    design="Transparent"
                    icon="edit"
                    onClick={(e) => {
                        e.stopPropagation();
                        router.visit(DRAFT_EDIT_URL(d.id));
                    }}
                >
                    แก้ไข
                </Button>
            ),
        },
    ];

    // the found rows: column header sort and filters in the browser
    const foundRows = results?.rows ?? [];
    const table = useClientTable(foundRows, {
        sku: { type: 'text' },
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
    // the list's columns filter on the server: the binding status is worked out per row, so not there
    const LIST_FILTER: Record<string, 'text' | 'option'> = {
        sku: 'text',
        name: 'text',
        item_id: 'text',
        variant_id: 'text',
        platform: 'option',
        shop: 'option',
        category: 'text',
        brand: 'text',
    };
    const header = (key: string, options?: { value: string; label: string }[]) =>
        searching
            ? { sort: table.sortFor(key), filter: table.filterFor(key, options) }
            : LIST_FILTER[key]
              ? { sort: listTable.sortFor(key), filter: listTable.filterFor(key, LIST_FILTER[key], options) }
              : {};
    const platformOptions = searching
        ? [
              ...new Map(foundRows.filter((row) => row.platform).map((row) => [row.platform as string, row.platform_label ?? String(row.platform)])),
          ].map(([value, label]) => ({ value, label }))
        : PLATFORM_OPTIONS;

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
            key: 'sku',
            header: 'รหัสสินค้า',
            ...header('sku'),
            priority: 'always',
            minWidth: 130,
            render: (row) => (row.sku ? <Caption mono>{row.sku}</Caption> : <Label title="ยังไม่ได้ผูกกับสินค้าใน PIM">—</Label>),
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
            header: 'Model ID / SKU ID',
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
            ...header('shop', searching ? undefined : shops),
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

    // the list: สถานะ | รหัสสินค้า | ชื่อสินค้า | itemId | Model ID / SKU ID | แพลตฟอร์ม | ร้านค้า | หมวดหมู่ | แบรนด์ | จัดการ;
    // a search also shows the listing's picture, status, price and stock
    const LIST_KEYS = ['binding', 'sku', 'name', 'item_id', 'variant_id', 'platform', 'shop', 'category', 'brand', 'manage'];
    const SEARCH_KEYS = [
        'binding',
        'image',
        'sku',
        'name',
        'item_id',
        'variant_id',
        'platform',
        'shop',
        'category',
        'brand',
        'status',
        'price',
        'quantity',
        'manage',
    ];
    const byKey = new Map(columns.map((c) => [c.key, c]));
    const shownColumns = (searching ? SEARCH_KEYS : LIST_KEYS).map((key) => byKey.get(key)).filter((c): c is SmartTableColumn<Row> => !!c);

    const rows = searching ? (results?.rows ?? []) : (list?.data ?? []);
    const notFetched = rows.filter((row) => !row.detail).length;
    const toolbarButtons = (
        <>
            {(searching || showDrafts) && (
                <Button design="Transparent" icon="nav-back" onClick={backToList}>
                    {LIST_TITLE}
                </Button>
            )}
            <Button design="Transparent" icon="search" onClick={() => setSearchOpen(true)}>
                ค้นหารายการสินค้า
            </Button>
            {!showDrafts && (
                <Button design="Transparent" icon="document-text" onClick={openDrafts}>
                    {DRAFTS_TITLE}
                </Button>
            )}
        </>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description={
                    showDrafts
                        ? 'ร่างสินค้าใหม่ที่สร้างจากตารางงานแผนก E-Commerce และยังไม่ได้ส่งขึ้นหน้าร้าน — กด แก้ไข เพื่อเปิดร่างนั้น'
                        : 'รายการสินค้าของทุกร้านในทุกมาร์เกตเพลสที่คุณมีสิทธิ์ พร้อมสิ่งที่ผูกกับ PIM (รหัสสินค้า หมวดหมู่ แบรนด์) — กด จัดการ เพื่อดูหรือแก้การผูก จากข้อมูลที่ซิงค์ไว้ล่าสุด'
                }
            >
                {!hasShops ? (
                    <FioriMessageStrip severity="information">ไม่มีร้านที่คุณมีสิทธิ์เข้าถึง</FioriMessageStrip>
                ) : showDrafts ? (
                    <SmartTable<DraftRow>
                        tableId="marketplace-new-listing-drafts"
                        title={DRAFTS_TITLE}
                        count={draftTable.rows.length}
                        columns={draftColumns}
                        rows={draftTable.rows}
                        getRowKey={(d) => d.id}
                        rowHeight={56}
                        loading={loading}
                        emptyMessage="ไม่มีร่างสินค้าใหม่ที่ยังไม่ส่งขึ้นหน้าร้าน (หรือคุณไม่มีสิทธิ์สร้างสินค้าบนร้านเหล่านั้น)"
                        actions={toolbarButtons}
                    />
                ) : (
                    <>
                        {results?.truncated && (
                            <FioriMessageStrip severity="warning">
                                พบมากกว่า {LIMIT.toLocaleString('th-TH')} รายการ — แสดงเฉพาะ {LIMIT.toLocaleString('th-TH')} รายการแรก
                            </FioriMessageStrip>
                        )}
                        {notFetched > 0 && (
                            <FioriMessageStrip severity="information">
                                {notFetched} รายการ{searching ? '' : 'ในหน้านี้'}ยังไม่ได้ดึงรายละเอียดจากแพลตฟอร์ม จึงยังไม่มีหมวดหมู่และแบรนด์
                                (แสดงเป็น —)
                            </FioriMessageStrip>
                        )}
                        <SmartTable<Row>
                            tableId={searching ? 'marketplace-listing-search' : 'marketplace-listing-bindings'}
                            title={searching ? `ผลการค้นหา "${q}"` : LIST_TITLE}
                            count={searching ? table.rows.length : (list?.total ?? 0)}
                            columns={shownColumns}
                            rows={searching ? table.rows : rows}
                            getRowKey={(row) => row.id}
                            rowHeight={56}
                            loading={loading}
                            rowHighlight={(row) => (row.is_active ? 'None' : 'Negative')}
                            emptyMessage={searching ? `ไม่พบสินค้าเลข "${q}" ในมาร์เกตเพลส` : 'ไม่พบรายการ'}
                            actions={toolbarButtons}
                            toolbarEnd={
                                !searching && list ? (
                                    <ListPager
                                        currentPage={list.current_page}
                                        lastPage={list.last_page}
                                        onPageChange={listTable.goToPage}
                                        perPage={perPage}
                                        perPageOptions={[25, 50, 100]}
                                        onPerPageChange={(next) => listTable.reload({ per_page: next })}
                                    />
                                ) : undefined
                            }
                        />
                    </>
                )}
            </ListReportPage>
            {/* ค้นหารายการสินค้า: one product number → its listings on every shop */}
            <Dialog
                open={searchOpen}
                headerText="ค้นหารายการสินค้า"
                onClose={() => setSearchOpen(false)}
                style={{ width: '32rem' }}
                footer={
                    <Bar
                        design="Footer"
                        endContent={
                            <>
                                <Button design="Emphasized" icon="search" disabled={!search.trim() || loading} onClick={() => submit()}>
                                    ค้นหา
                                </Button>
                                <Button design="Transparent" onClick={() => setSearchOpen(false)}>
                                    ยกเลิก
                                </Button>
                            </>
                        }
                    />
                }
            >
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.5rem' }}>
                    <Label wrappingType="Normal">
                        กรอกเลขสินค้า (SKU ของ PIM, Seller SKU, itemId หรือ modelId / skuId) — แสดงสินค้านั้นในทุกร้านของทุกมาร์เกตเพลสที่คุณมีสิทธิ์
                    </Label>
                    <Input
                        value={search}
                        placeholder="เลขสินค้า เช่น SKU, itemId, skuId"
                        accessibleName="เลขสินค้า"
                        showClearIcon
                        style={{ width: '100%' }}
                        onInput={(e) => setSearch(e.target.value ?? '')}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') submit();
                        }}
                    />
                </div>
            </Dialog>
            <ListingMappingDialog
                listing={managing}
                onSaved={() => (savedInDialog.current = true)}
                onClose={() => {
                    setManaging(null);
                    // a link saved there can change which rows this search finds, and the list's status
                    if (savedInDialog.current) {
                        savedInDialog.current = false;
                        router.reload({ only: [searching ? 'results' : 'list'] });
                    }
                }}
            />
        </AppLayout>
    );
}
