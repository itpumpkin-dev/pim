import { FioriMessageStrip } from '@/components/fiori-form';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import { Button, FilterGroupItem, Link, Option, OptionGroup, Select } from '@ui5/webcomponents-react';
import { useTranslation } from 'react-i18next';

import { formatNumber, LISTING_BINDINGS_URL, PlatformBadge, type Platform } from './listing-sync-ui';
import { Body, Caption, HStack } from './marketplace-ui';
import { MatchedListingCell, type ProductMatching } from './matched-listing-cell';
import pm from './product-matching.module.css';

interface MappingRow {
    /** platform:product id — one product shows once per platform */
    key: string;
    id: number;
    platform: Platform;
    platform_label: string;
    sku: string | null;
    name: string | null;
    variants_count: number;
    master_category: { id: number; path: string } | null;
    /** path is null when the platform's category tree hasn't been synced */
    platform_category: { id: number | string; path: string | null } | null;
    category_mapped: boolean;
    matching: ProductMatching;
}

interface Filters extends ServerTableFilters {
    platform: Platform | '';
    shop_id: number | null;
    search: string;
    mapping: 'all' | 'mapped' | 'unmapped';
    matching: 'all' | 'matched' | 'unmatched';
    per_page: number;
    ids: number[];
}

interface Props {
    rows: { data: MappingRow[]; current_page: number; last_page: number; per_page: number; total: number };
    shops: { id: number; name: string; platform: Platform; platform_label: string }[];
    platforms: { value: Platform; label: string }[];
    filters: Filters;
}

const PAGE_URL = '/catalog/marketplace/product-mapping';
const PER_PAGE = [25, 50, 100];

/** the platform's own Product Mapping object page, opened on this product */
const objectPageUrl = (row: MappingRow) => `/catalog/marketplace/${row.platform}/products?search=${encodeURIComponent(row.sku ?? '')}&open=${row.id}`;

/**
 * "สินค้า (Product Mapping)" of every platform in one table — a row per PIM product and platform,
 * with the shops it is matched on, its category mapping and matching state; filtered by platform /
 * shop. A row opens that platform's own mapping object page. See MarketplaceProductMappingController.
 */
export default function ProductMapping({ rows, shops, platforms, filters }: Props) {
    const permissions = usePage<SharedData>().props.auth.permissions || [];
    const canEditProducts = permissions.includes('products.edit_products');
    const { t: tNav } = useTranslation('nav');
    // "จับคู่หมวดหมู่สินค้า" — the same name as its menu item
    const pageTitle = tNav('productCategoryMapping');

    // search, the column header filters and sort; the FilterBar filters, page size and picked ids ride along
    const barParams = (next: Filters) => ({
        platform: next.platform || undefined,
        shop_id: next.shop_id ?? undefined,
        mapping: next.mapping !== 'all' ? next.mapping : undefined,
        matching: next.matching !== 'all' ? next.matching : undefined,
        per_page: next.per_page,
        ids: next.ids.length > 0 ? next.ids.join(',') : undefined,
    });
    const table = useServerTable(PAGE_URL, filters, barParams(filters));

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: pageTitle, href: PAGE_URL },
    ];

    const visit = (overrides: Partial<Omit<Filters, keyof ServerTableFilters | 'search'>> & { page?: number }) => {
        if (overrides.page && Object.keys(overrides).length === 1) {
            table.goToPage(overrides.page);
            return;
        }
        table.reload(barParams({ ...filters, ...overrides }));
    };

    const shopsOfPlatform = filters.platform ? shops.filter((s) => s.platform === filters.platform) : shops;
    const activeCount =
        (filters.platform ? 1 : 0) + (filters.shop_id ? 1 : 0) + (filters.mapping !== 'all' ? 1 : 0) + (filters.matching !== 'all' ? 1 : 0);

    const columns: SmartTableColumn<MappingRow>[] = [
        {
            key: 'product',
            header: 'สินค้า',
            sort: table.sortFor('product'),
            filter: { ...table.filterFor('product', 'text'), presence: false },
            priority: 'always',
            minWidth: 260,
            render: (row) => (
                <div className={pm.cellStack}>
                    <Link
                        href={objectPageUrl(row)}
                        style={{ fontWeight: 600 }}
                        onClick={(e) => {
                            e.preventDefault();
                            router.visit(objectPageUrl(row));
                        }}
                    >
                        <span className={pm.clamp}>{row.name ?? row.sku ?? '—'}</span>
                    </Link>
                    <HStack gap="0.5rem">
                        <Caption mono>{row.sku}</Caption>
                        {row.variants_count > 0 && <FioriStatus label={`${row.variants_count} variants`} tone="neutral" />}
                    </HStack>
                </div>
            ),
        },
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            sort: table.sortFor('platform'),
            filter: { ...table.filterFor('platform', 'option', platforms), presence: false },
            priority: 'high',
            minWidth: 110,
            render: (row) => <PlatformBadge platform={row.platform} label={row.platform_label} />,
        },
        {
            key: 'shop',
            header: 'ร้าน',
            filter: {
                ...table.filterFor(
                    'shop',
                    'option',
                    shops.map((shop) => ({ value: String(shop.id), label: `${shop.name} (${shop.platform_label})` })),
                ),
                presence: false,
            },
            priority: 'high',
            minWidth: 160,
            render: (row) =>
                row.matching.shops.length > 0 ? (
                    <div className={pm.cellStack}>
                        {row.matching.shops.map((name) => (
                            <Body key={name}>{name}</Body>
                        ))}
                    </div>
                ) : (
                    <Caption>— ยังไม่ได้จับคู่ —</Caption>
                ),
        },
        {
            key: 'matching',
            header: 'Matching',
            filter: {
                ...table.filterFor('matching', 'option', [
                    { value: 'matched', label: 'จับคู่แล้ว' },
                    { value: 'unmatched', label: 'ยังไม่ได้จับคู่' },
                ]),
                presence: false,
            },
            popinText: 'Matching',
            priority: 'medium',
            align: 'center',
            width: 96,
            minWidth: 96,
            render: (row) => <MatchedListingCell matching={row.matching} canRefresh={canEditProducts} canOpenProduct={canEditProducts} />,
        },
        {
            key: 'master_category',
            header: 'Master Category',
            priority: 'medium',
            minWidth: 220,
            render: (row) =>
                row.master_category ? (
                    <Body style={{ fontSize: '0.8125rem' }}>{row.master_category.path}</Body>
                ) : (
                    <FioriStatus label="ไม่มีหมวดหมู่ PIM" tone="neutral" />
                ),
        },
        {
            key: 'platform_category',
            header: 'Category บนแพลตฟอร์ม',
            filter: table.filterFor('platform_category', 'presence'),
            priority: 'high',
            minWidth: 240,
            render: (row) =>
                row.platform_category ? (
                    <div className={pm.cellStack}>
                        <Body style={{ fontSize: '0.8125rem', fontWeight: 600 }}>{row.platform_category.path ?? `#${row.platform_category.id}`}</Body>
                        <Caption mono>{row.platform_category.id}</Caption>
                    </div>
                ) : (
                    <FioriStatus label="ยังไม่ได้ map" tone="warning" />
                ),
        },
        {
            key: 'action',
            header: '',
            popinText: 'จัดการ',
            priority: 'always',
            align: 'right',
            minWidth: 140,
            render: (row) => (
                <Button design={row.category_mapped ? 'Default' : 'Emphasized'} onClick={() => router.visit(objectPageUrl(row))}>
                    {row.category_mapped ? 'แก้ไขการแมพ' : 'เริ่มแมพ'}
                </Button>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <ListReportPage
                title={pageTitle}
                description="สินค้าใน PIM ของทุกแพลตฟอร์มในตารางเดียว — แมพหมวดหมู่ / แอตทริบิวต์ แล้ว Push ไปแต่ละแพลตฟอร์ม (กดสินค้าเพื่อเปิดหน้าแมพของแพลตฟอร์มนั้น)"
                actions={
                    <Button design="Transparent" icon="chain-link" onClick={() => router.visit(LISTING_BINDINGS_URL)}>
                        รายการผูกข้อมูลสินค้า
                    </Button>
                }
                filterBar={
                    <SearchFilterBar
                        id="product-mapping"
                        search={table.search}
                        onSearchChange={table.setSearch}
                        searchPlaceholder="ค้นหา SKU หรือชื่อสินค้า..."
                        activeCount={activeCount}
                        onClear={() => visit({ platform: '', shop_id: null, mapping: 'all', matching: 'all', page: 1 })}
                        variantValue={{ platform: filters.platform, shop_id: filters.shop_id, mapping: filters.mapping, matching: filters.matching }}
                        variantStandard={{ platform: '', shop_id: null, mapping: 'all', matching: 'all' }}
                        onApplyVariant={(v) =>
                            visit({
                                platform: typeof v.platform === 'string' ? (v.platform as Platform | '') : '',
                                shop_id: typeof v.shop_id === 'number' ? v.shop_id : null,
                                mapping: v.mapping === 'mapped' || v.mapping === 'unmapped' ? v.mapping : 'all',
                                matching: v.matching === 'matched' || v.matching === 'unmatched' ? v.matching : 'all',
                                page: 1,
                            })
                        }
                        filters={
                            <>
                                <FilterGroupItem filterKey="platform" label="แพลตฟอร์ม" active={filters.platform !== ''}>
                                    <Select
                                        value={filters.platform}
                                        accessibleName="แพลตฟอร์ม"
                                        onChange={(e) => {
                                            const platform = (e.detail.selectedOption.value ?? '') as Platform | '';
                                            const keepShop = shops.some((s) => s.id === filters.shop_id && (!platform || s.platform === platform));
                                            visit({ platform, shop_id: keepShop ? filters.shop_id : null, page: 1 });
                                        }}
                                    >
                                        <Option value="">ทุกแพลตฟอร์ม</Option>
                                        {platforms.map((p) => (
                                            <Option key={p.value} value={p.value}>
                                                {p.label}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="shop_id" label="ร้าน" active={filters.shop_id !== null}>
                                    <Select
                                        value={filters.shop_id ? String(filters.shop_id) : ''}
                                        accessibleName="ร้าน (สินค้าที่จับคู่ไว้กับร้านนี้)"
                                        onChange={(e) => visit({ shop_id: Number(e.detail.selectedOption.value) || null, page: 1 })}
                                    >
                                        <Option value="">ทุกร้าน</Option>
                                        {platforms
                                            .filter(
                                                (p) =>
                                                    (!filters.platform || p.value === filters.platform) &&
                                                    shopsOfPlatform.some((s) => s.platform === p.value),
                                            )
                                            .map((p) => (
                                                <OptionGroup key={p.value} headerText={p.label}>
                                                    {shopsOfPlatform
                                                        .filter((s) => s.platform === p.value)
                                                        .map((s) => (
                                                            <Option key={s.id} value={String(s.id)}>
                                                                {s.name}
                                                            </Option>
                                                        ))}
                                                </OptionGroup>
                                            ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="mapping" label="แมพหมวดหมู่" active={filters.mapping !== 'all'}>
                                    <Select
                                        value={filters.mapping}
                                        accessibleName="แมพหมวดหมู่"
                                        onChange={(e) => visit({ mapping: (e.detail.selectedOption.value ?? 'all') as Filters['mapping'], page: 1 })}
                                    >
                                        <Option value="all">ทั้งหมด</Option>
                                        <Option value="mapped">แมปแล้ว</Option>
                                        <Option value="unmapped">ยังไม่ได้แมป</Option>
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="matching" label="Matching" active={filters.matching !== 'all'}>
                                    <Select
                                        value={filters.matching}
                                        accessibleName="Matching"
                                        onChange={(e) =>
                                            visit({ matching: (e.detail.selectedOption.value ?? 'all') as Filters['matching'], page: 1 })
                                        }
                                    >
                                        <Option value="all">ทั้งหมด</Option>
                                        <Option value="matched">จับคู่แล้ว</Option>
                                        <Option value="unmatched">ยังไม่ได้จับคู่</Option>
                                    </Select>
                                </FilterGroupItem>
                            </>
                        }
                    />
                }
            >
                {filters.ids.length > 0 && (
                    <FioriMessageStrip severity="information">
                        แสดงเฉพาะ {formatNumber(filters.ids.length)} สินค้าที่เลือกมาจาก Marketplace Product Master{' '}
                        <Link onClick={() => visit({ ids: [], page: 1 })}>แสดงทั้งหมด</Link>
                    </FioriMessageStrip>
                )}
                <SmartTable<MappingRow>
                    tableId="marketplace-product-mapping"
                    title="สินค้า"
                    count={rows.total}
                    columns={columns}
                    rows={rows.data}
                    getRowKey={(row) => row.key}
                    rowHeight={64}
                    emptyMessage="ไม่พบสินค้าที่ตรงตามเงื่อนไข"
                    toolbarEnd={
                        <ListPager
                            currentPage={rows.current_page}
                            lastPage={rows.last_page}
                            onPageChange={(page) => visit({ page })}
                            perPage={filters.per_page}
                            perPageOptions={PER_PAGE}
                            onPerPageChange={(value) => visit({ per_page: PER_PAGE.includes(value) ? value : 25, page: 1 })}
                        />
                    }
                />
            </ListReportPage>
        </AppLayout>
    );
}
