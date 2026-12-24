import { AnalyticalTableNoData } from '@/components/empty-illustration';
import { FioriMessageStrip } from '@/components/fiori-form';
import { FioriResponsiveTable, type FioriColumnSort, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { ProductAvatar } from '@/components/product-avatar';
import AppLayout from '@/layouts/app-layout';
import { useFioriBusy } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/action.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/detail-view.js';
import '@ui5/webcomponents-icons/dist/excel-attachment.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/source-code.js';
import '@ui5/webcomponents-icons/dist/status-positive.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import {
    AnalyticalTable,
    Button,
    DynamicPage,
    DynamicPageHeader,
    DynamicPageTitle,
    FilterBar,
    FilterBarSearchIcon,
    FilterGroupItem,
    Icon,
    Input,
    Label,
    Link,
    MultiComboBox,
    MultiComboBoxItem,
    ObjectStatus,
    SegmentedButton,
    SegmentedButtonItem,
    Text,
    Title,
    Toolbar,
    ToolbarButton,
    ToolbarSeparator,
    VariantItem,
    VariantManagement,
    type AnalyticalTableCellInstance,
    type AnalyticalTableColumnDefinition,
} from '@ui5/webcomponents-react';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import lr from '@/components/list-report/list-report.module.css';
import { ColumnWidthModeButtons, useTableColumnWidths } from '@/components/list-report/table-column-widths';
import { TableSettingsDialog, type TableColumnPrefs } from '@/components/list-report/table-settings-dialog';
import { ListingRawJsonDialog } from './listing-raw-json-dialog';
import { LISTING_BINDINGS_URL } from './listing-sync-ui';
import { Pager } from './marketplace-ui';
import styles from './marketplace.module.css';
import pm from './product-master.module.css';
import { ProductMatchingDetailDialog } from './product-matching-detail-dialog';

type Platform = 'lazada' | 'shopee' | 'tiktok' | 'woocommerce';
type StatusValue = 'active' | 'inactive';
type MatchingValue = 'matched' | 'unmatched';

interface PimRef {
    id: number;
    sku: string;
    name: string | null;
}

interface Row {
    id: number;
    item_id: string;
    variant_id: string;
    seller_sku: string | null;
    name: string | null;
    status: string | null;
    is_active: boolean;
    price: string | null;
    quantity: number | null;
    image_url: string | null;
    url: string | null;
    last_synced_at: string | null;
    /** last time the synced data (sku / name / status / price / qty / image / url) actually changed — first seen until then */
    data_changed_at: string | null;
    shop: string | null;
    platform: Platform | string;
    mapping_ids: number[];
    detail: { brand: string | null; category: string | null; image_count: number; weight_kg: number | null; fetched_at: string | null } | null;
    pim: { type: 'single' | 'bundle'; pack_quantity: number | null; products: PimRef[] } | null;
}

interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

/** what the FilterBar holds — every filter takes several values (MultiComboBox) */
interface FilterValues {
    platforms: Platform[];
    shop_ids: number[];
    search: string;
    status: StatusValue[];
    matching: MatchingValue[];
}

interface Props {
    platforms: { value: Platform; label: string }[];
    shops: { id: number; name: string; platform: Platform | null }[];
    rows: Paginated<Row>;
    stats: { total: number; active: number; matched: number; last_synced_at: string | null };
    filters: FilterValues & { per_page: number; sort: string | null; dir: 'asc' | 'desc' };
    canExportPostman: boolean;
}

/** a saved view (VariantManagement) — kept in this browser */
interface SavedVariant {
    name: string;
    isDefault: boolean;
    filters: FilterValues;
    hidden: FilterKey[];
}

type FilterKey = 'platforms' | 'shop_ids' | 'status' | 'matching';

const FILTER_LABEL: Record<FilterKey | 'search', string> = {
    platforms: 'Platform',
    shop_ids: 'ร้าน',
    status: 'สถานะ',
    matching: 'การจับคู่กับ PIM',
    search: 'ค้นหา',
};
const STATUS_LABEL: Record<StatusValue, string> = { active: 'เปิดขาย', inactive: 'ไม่ได้ขาย' };
const MATCHING_LABEL: Record<MatchingValue, string> = { matched: 'จับคู่แล้ว', unmatched: 'ยังไม่จับคู่' };

const STANDARD = 'มาตรฐาน';
const PAGE_DESCRIPTION =
    'สินค้าทั้งหมดที่ดึงมาจากทุกร้าน แยกตาม platform (จากการซิงค์ listing) พร้อมรายละเอียดสินค้าและสินค้าใน PIM ที่จับคู่ไว้ — อ่านอย่างเดียว คลิกแถวเพื่อดูรายละเอียดเต็ม';
const EMPTY_FILTERS: FilterValues = { platforms: [], shop_ids: [], search: '', status: [], matching: [] };
const VARIANTS_KEY = 'pim:product-master:variants:v1';
/** saved views picker (VariantManagement) — hidden for now, like SmartFilterBar's `views` */
const SAVED_VIEWS = false;
/** header actions จับคู่สินค้า / จับคู่หมวดหมู่สินค้า — hidden for now (both have their own menu items) */
const MATCHING_ACTIONS = false;
const COLUMNS_KEY = 'pim:product-master:columns:v1';
const TABLE_TYPE_KEY = 'pim:product-master:table-type:v1';
/** criticality (SmartTable): stock at or below this is "low" (orange), 0 is red */
const LOW_STOCK = 5;
/** criticality: a listing not synced for this many days is shown orange */
const STALE_SYNC_DAYS = 7;
const DEFAULT_COLUMN_ORDER = ['platform', 'listing', 'shop', 'info', 'price', 'quantity', 'status', 'changed', 'synced', 'pim', 'actions'];
const DEFAULT_COLUMN_PREFS: TableColumnPrefs = { order: DEFAULT_COLUMN_ORDER, hidden: ['changed'] };
const REQUIRED_COLUMNS = ['listing', 'actions'];

function loadColumnPrefs(): TableColumnPrefs {
    try {
        const parsed = JSON.parse(window.localStorage.getItem(COLUMNS_KEY) ?? 'null');
        if (!parsed || !Array.isArray(parsed.order) || !Array.isArray(parsed.hidden)) return DEFAULT_COLUMN_PREFS;
        // keep known columns in the saved order, append any new ones
        const order = [
            ...parsed.order.filter((k: string) => DEFAULT_COLUMN_ORDER.includes(k)),
            ...DEFAULT_COLUMN_ORDER.filter((k) => !parsed.order.includes(k)),
        ];
        return { order, hidden: parsed.hidden.filter((k: string) => !REQUIRED_COLUMNS.includes(k)) };
    } catch {
        return DEFAULT_COLUMN_PREFS;
    }
}

const PLATFORM_LABEL: Record<string, string> = { shopee: 'Shopee', lazada: 'Lazada', tiktok: 'TikTok', woocommerce: 'WooCommerce' };
const PLATFORM_STATE: Record<string, 'Critical' | 'Information' | 'Positive' | 'Indication05'> = {
    shopee: 'Critical',
    lazada: 'Information',
    tiktok: 'Indication05',
    woocommerce: 'Positive',
};
const MAPPING_PLATFORMS: Platform[] = ['shopee', 'lazada', 'tiktok', 'woocommerce'];

const number = (n: number) => n.toLocaleString('th-TH');
const money = (v: string | null) => (v === null || v === '' ? '—' : `฿${Number(v).toLocaleString('th-TH', { maximumFractionDigits: 2 })}`);
const dateTime = (v: string | null) => (v ? new Date(v).toLocaleString('th-TH', { dateStyle: 'medium', timeStyle: 'short' }) : '—');

const sameFilters = (a: FilterValues, b: FilterValues) =>
    a.search.trim() === b.search.trim() &&
    (['platforms', 'shop_ids', 'status', 'matching'] as const).every(
        (k) => [...a[k]].map(String).sort().join(',') === [...b[k]].map(String).sort().join(','),
    );

/** filter keys that hold a value (search included), in FilterBar order */
const filtersWithValues = (f: FilterValues): (FilterKey | 'search')[] => [
    ...(f.search.trim() ? (['search'] as const) : []),
    ...(['platforms', 'shop_ids', 'status', 'matching'] as const).filter((k) => f[k].length > 0),
];

function loadVariants(): SavedVariant[] {
    try {
        const parsed = JSON.parse(window.localStorage.getItem(VARIANTS_KEY) ?? '[]');
        return Array.isArray(parsed) ? parsed.filter((v) => v && typeof v.name === 'string' && v.filters) : [];
    } catch {
        return [];
    }
}

function storeVariants(variants: SavedVariant[]) {
    try {
        window.localStorage.setItem(VARIANTS_KEY, JSON.stringify(variants));
    } catch {
        // private mode / storage full — views just aren't kept
    }
}

/** keys (MultiComboBoxItem data-key) of the items a MultiComboBox reports as selected */
const selectedKeys = (items: readonly unknown[]) => items.map((i) => (i as HTMLElement).dataset.key ?? '').filter(Boolean);

/**
 * "Marketplace Product Master" (มาสเตอร์ > มาร์เก็ตเพลส) — ทุก listing ที่ร้านของทุก platform ขายอยู่จริง แยกด้วยคอลัมน์ Platform (ข้อมูลจากการซิงค์
 * listing ของหน้าจับคู่สินค้า) + รายละเอียดสินค้าที่ดึงไว้ + สินค้าใน PIM ที่จับคู่ไว้ อ่านอย่างเดียว —
 * คลิกแถวเพื่อดูรายละเอียดเต็ม (dialog ตัวเดียวกับหน้าจับคู่สินค้า) ดู MarketplaceProductMasterController
 *
 * หน้าตาแบบ SAP Fiori List Report (sap.ui.comp.sample.filterbar.DynamicPageListReport): DynamicPage ที่หัวเป็น
 * VariantManagement (บันทึกมุมมอง = ชุดตัวกรอง เก็บในเบราว์เซอร์นี้) + สรุปตัวกรองที่ใช้อยู่, ส่วนหัวเป็น FilterBar
 * (ทุกตัวกรองเลือกได้หลายค่า, ปุ่ม "Adapt Filters" เลือกว่าจะโชว์ตัวกรองไหน) — เปลี่ยนตัวกรองแล้วตารางจะถูกบังไว้
 * จนกว่าจะกด Go (ค้นหาก็เช่นกัน กด Enter / ไอคอนแว่นขยาย)
 */
export default function ProductMaster({ platforms, shops, rows, stats, filters, canExportPostman }: Props) {
    const { t: tNav } = useTranslation('nav');
    // "รายการสินค้ามาร์เก็ตเพลส" in Thai, "Marketplace Product Master" in the other languages
    const pageTitle = tNav('marketplaceProductMaster');
    const { auth } = usePage<SharedData>().props;
    const canEdit = (auth.permissions || []).includes('products.edit_products');
    const pageUrl = '/catalog/marketplace/product-master';
    const applied: FilterValues = useMemo(
        () => ({
            platforms: filters.platforms ?? [],
            shop_ids: filters.shop_ids ?? [],
            search: filters.search ?? '',
            status: filters.status ?? [],
            matching: filters.matching ?? [],
        }),
        [filters],
    );
    const appliedPlatform = applied.platforms.length === 1 ? applied.platforms[0] : null;

    // แถวที่ติ๊กไว้ (คงไว้ข้ามหน้า/ข้ามการกรอง) — เก็บ platform + PIM product ids ไว้ด้วย เพราะแถวจาก
    // หน้าอื่นไม่อยู่ใน rows.data แล้ว ปุ่ม จับคู่สินค้า / Product Mapping ส่งเป็น ?ids= ให้หน้าปลายทาง
    // กรองเฉพาะสินค้านั้นทันที ไม่ต้องค้นหาซ้ำ (ไม่ติ๊กอะไร = เปิดแบบแสดงทั้งหมดตามปกติ)
    const [selected, setSelected] = useState<Record<number, { platform: string; mapping_ids: number[] }>>({});
    const selectedIds = Object.keys(selected).map(Number);
    const selectedMappingIds = (platform?: string) => [
        ...new Set(
            Object.values(selected)
                .filter((s) => !platform || s.platform === platform)
                .flatMap((s) => s.mapping_ids),
        ),
    ];
    const onSelectionChange = (keys: string[]) => {
        setSelected((prev) => {
            const next: typeof prev = {};
            for (const key of keys.map(Number)) {
                const row = rows.data.find((r) => r.id === key);
                const known = row ? { platform: String(row.platform), mapping_ids: row.mapping_ids } : prev[key];
                if (known) next[key] = known;
            }
            return next;
        });
    };

    const goToMatching = () => {
        const params = new URLSearchParams();
        if (selectedIds.length > 0) params.set('ids', selectedIds.join(','));
        else if (appliedPlatform) params.set('platform', appliedPlatform);
        router.visit(`/catalog/marketplace/product-matching${params.size ? `?${params}` : ''}`);
    };
    // "สินค้า (Product Mapping)" — every platform in one table (product-mapping.tsx); ticked rows go as
    // ?ids= (PIM product ids), else the one platform filtered here
    const goToMapping = () => {
        const params = new URLSearchParams();
        const ids = selectedMappingIds();
        if (selectedIds.length > 0 && ids.length > 0) params.set('ids', ids.join(','));
        else if (appliedPlatform && MAPPING_PLATFORMS.includes(appliedPlatform)) params.set('platform', appliedPlatform);
        router.visit(`/catalog/marketplace/product-mapping${params.size ? `?${params}` : ''}`);
    };

    const [detailTarget, setDetailTarget] = useState<Row | null>(null);
    const [rawTarget, setRawTarget] = useState<Row | null>(null);
    const [navigating, setNavigating] = useState(false);
    const showBusy = useFioriBusy(navigating, 150);

    // ---- FilterBar: draft values (what the bar shows) vs applied (what the table shows) ----
    const [draft, setDraft] = useState<FilterValues>(applied);
    const [hidden, setHidden] = useState<FilterKey[]>([]);
    const dirty = !sameFilters(draft, applied);

    // a new server response (Go, paging, variant) → the bar follows what was applied
    useEffect(() => setDraft(applied), [applied]);

    const visit = (
        next: FilterValues,
        extra: { page?: number; per_page?: number; sort?: string | null; dir?: 'asc' | 'desc' } = {},
        replace = false,
    ) => {
        const sort = extra.sort !== undefined ? extra.sort : filters.sort;
        router.get(
            pageUrl,
            {
                platforms: next.platforms.length ? next.platforms.join(',') : undefined,
                shop_ids: next.shop_ids.length ? next.shop_ids.join(',') : undefined,
                search: next.search.trim() || undefined,
                status: next.status.length ? next.status.join(',') : undefined,
                matching: next.matching.length ? next.matching.join(',') : undefined,
                per_page: extra.per_page ?? filters.per_page,
                sort: sort ?? undefined,
                dir: sort ? (extra.dir ?? filters.dir) : undefined,
                page: extra.page,
            },
            { preserveState: true, preserveScroll: true, replace, onStart: () => setNavigating(true), onFinish: () => setNavigating(false) },
        );
    };
    const go = () => visit(draft);

    // shops offered = the chosen platforms' shops (all when none chosen)
    const shopOptions = draft.platforms.length ? shops.filter((s) => s.platform && draft.platforms.includes(s.platform)) : shops;
    const setPlatforms = (values: Platform[]) =>
        setDraft((d) => ({
            ...d,
            platforms: values,
            // drop chosen shops that no longer belong to a chosen platform
            shop_ids: values.length ? d.shop_ids.filter((id) => values.includes(shops.find((s) => s.id === id)?.platform as Platform)) : d.shop_ids,
        }));

    // ---- VariantManagement: saved views (filters + which filters are shown), kept in this browser ----
    const [variants, setVariants] = useState<SavedVariant[]>(() => loadVariants());
    const [currentVariant, setCurrentVariant] = useState<string>(STANDARD);
    const variantOf = (name: string): SavedVariant =>
        variants.find((v) => v.name === name) ?? {
            name: STANDARD,
            isDefault: !variants.some((v) => v.isDefault),
            filters: EMPTY_FILTERS,
            hidden: [],
        };
    const current = variantOf(currentVariant);
    const variantDirty = !sameFilters(draft, current.filters) || [...hidden].sort().join() !== [...current.hidden].sort().join();
    const saveVariants = (next: SavedVariant[]) => {
        setVariants(next);
        storeVariants(next);
    };
    const applyVariant = (v: SavedVariant, replace = false) => {
        setCurrentVariant(v.name);
        setHidden(v.hidden);
        setDraft(v.filters);
        if (!sameFilters(v.filters, applied)) visit(v.filters, {}, replace);
    };

    // first visit without filters in the URL → open the default view ("Apply automatically")
    const appliedDefault = useRef(false);
    useEffect(() => {
        if (appliedDefault.current || !SAVED_VIEWS) return;
        appliedDefault.current = true;
        const def = variants.find((v) => v.isDefault);
        if (!def) return;
        if (window.location.search === '' || window.location.search === '?') applyVariant(def, true);
        else setCurrentVariant(def.name);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // ---- summary under the title (expanded / snapped) like the sample ----
    const withValues = filtersWithValues(draft);
    const hiddenWithValues = withValues.filter((k) => k !== 'search' && hidden.includes(k));
    const expandedSummary =
        withValues.length === 0
            ? 'ไม่มีตัวกรองที่ใช้อยู่'
            : `ใช้ตัวกรอง ${withValues.length} รายการ${hiddenWithValues.length ? ` (ซ่อนอยู่ ${hiddenWithValues.length})` : ''}`;
    const snappedSummary =
        withValues.length === 0
            ? 'ไม่มีตัวกรองที่ใช้อยู่'
            : `ใช้ตัวกรอง ${withValues.length} รายการ: ${withValues.map((k) => FILTER_LABEL[k]).join(', ')}`;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: pageTitle, href: pageUrl },
    ];

    // ---- SmartTable: header-click sort (server side), column settings, Excel export ----
    const sortFor = (key: string): FioriColumnSort => ({
        active: filters.sort === key,
        direction: filters.sort === key ? filters.dir : 'asc',
        // asc → desc → back to the default order
        onSort: () =>
            filters.sort !== key
                ? visit(applied, { sort: key, dir: 'asc' })
                : filters.dir === 'asc'
                  ? visit(applied, { sort: key, dir: 'desc' })
                  : visit(applied, { sort: null }),
    });

    const [columnPrefs, setColumnPrefs] = useState<TableColumnPrefs>(() => loadColumnPrefs());
    const [settingsOpen, setSettingsOpen] = useState(false);

    // SmartTable tableType: Grid (AnalyticalTable) or Responsive (sap.m.Table → FioriResponsiveTable).
    // Remembered per browser; without a choice, narrow screens get Responsive (Fiori: no grid table on phones).
    const [tableType, setTableType] = useState<'grid' | 'responsive'>(() => {
        try {
            const saved = window.localStorage.getItem(TABLE_TYPE_KEY);
            if (saved === 'grid' || saved === 'responsive') return saved;
        } catch {
            // storage unavailable
        }
        return window.innerWidth < 900 ? 'responsive' : 'grid';
    });
    const chooseTableType = (type: 'grid' | 'responsive') => {
        setTableType(type);
        try {
            window.localStorage.setItem(TABLE_TYPE_KEY, type);
        } catch {
            // storage unavailable — choice lasts until reload
        }
    };

    // SmartTable sample: the table fills the screen below the header and scrolls inside itself
    // (the page doesn't scroll — so its horizontal scrollbar is always in view and the DynamicPage
    // header doesn't snap/unsnap while scrolling). Card height = viewport − its top; re-measured on
    // resize, when the header is collapsed/expanded and when the FilterBar wraps to more lines.
    const fillRef = useRef<HTMLDivElement>(null);
    const [fillHeight, setFillHeight] = useState<number | null>(null);
    const measureFill = useCallback(() => {
        const el = fillRef.current;
        if (!el) return;
        const top = el.getBoundingClientRect().top;
        setFillHeight(Math.max(420, Math.floor(window.innerHeight - top - 16)));
    }, []);
    useLayoutEffect(() => {
        measureFill();
        window.addEventListener('resize', measureFill);
        const header = fillRef.current?.closest('ui5-dynamic-page')?.querySelector('ui5-dynamic-page-header');
        const observer = header ? new ResizeObserver(measureFill) : null;
        if (header && observer) observer.observe(header);
        return () => {
            window.removeEventListener('resize', measureFill);
            observer?.disconnect();
        };
    }, [measureFill]);
    // the header collapse animation moves the card — measure again once it settles
    const remeasureSoon = () => window.setTimeout(measureFill, 350);
    const saveColumnPrefs = (prefs: TableColumnPrefs) => {
        setColumnPrefs(prefs);
        try {
            window.localStorage.setItem(COLUMNS_KEY, JSON.stringify(prefs));
        } catch {
            // storage unavailable — settings last until reload
        }
    };

    const exportUrl = () => {
        const params = new URLSearchParams();
        if (applied.platforms.length) params.set('platforms', applied.platforms.join(','));
        if (applied.shop_ids.length) params.set('shop_ids', applied.shop_ids.join(','));
        if (applied.search.trim()) params.set('search', applied.search.trim());
        if (applied.status.length) params.set('status', applied.status.join(','));
        if (applied.matching.length) params.set('matching', applied.matching.join(','));
        if (filters.sort) {
            params.set('sort', filters.sort);
            params.set('dir', filters.dir);
        }
        params.set('columns', visibleColumns.map((c) => c.key).join(','));
        return `${pageUrl}/export?${params}`;
    };

    const pimCell = (row: Row) => {
        if (!row.pim) return <ObjectStatus state="Critical">ยังไม่จับคู่</ObjectStatus>;
        return (
            <span style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', minWidth: 0 }}>
                {row.pim.type === 'bundle' && <Label>ชุดรวม (bundle)</Label>}
                {row.pim.products.map((p) => (
                    <span key={p.id} style={{ display: 'flex', alignItems: 'center', gap: '0.25rem', minWidth: 0 }}>
                        <Icon name="status-positive" style={{ width: 14, height: 14, color: 'var(--sapPositiveColor)', flexShrink: 0 }} />
                        <Link href={canEdit ? `/catalog/products/${p.id}/edit` : undefined} title={p.name ?? undefined} wrappingType="None">
                            {p.sku}
                        </Link>
                        {row.pim?.pack_quantity && row.pim.pack_quantity > 1 && <Label>× {row.pim.pack_quantity}</Label>}
                    </span>
                ))}
            </span>
        );
    };

    const columns: FioriResponsiveColumn<Row>[] = [
        {
            key: 'platform',
            header: 'Platform',
            priority: 'always',
            minWidth: 110,
            sort: sortFor('platform'),
            render: (row) => (
                <ObjectStatus state={PLATFORM_STATE[row.platform] ?? 'None'} inverted>
                    {PLATFORM_LABEL[row.platform] ?? row.platform}
                </ObjectStatus>
            ),
        },
        {
            key: 'listing',
            header: 'สินค้า',
            priority: 'always',
            minWidth: 280,
            sort: sortFor('listing'),
            render: (row) => (
                <span style={{ display: 'flex', alignItems: 'center', gap: '0.75rem', minWidth: 0, maxWidth: '100%', overflow: 'hidden' }}>
                    <ProductAvatar src={row.image_url} />
                    <span style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', minWidth: 0, overflow: 'hidden' }}>
                        <Text maxLines={2} style={{ fontWeight: 600 }}>
                            {row.name || row.seller_sku || '—'}
                        </Text>
                        <Label
                            wrappingType="None"
                            title={`${row.seller_sku ?? '(ไม่มี SKU)'} · Item ${row.item_id}${row.variant_id ? ` · Var ${row.variant_id}` : ''}`}
                            style={{
                                fontFamily: 'var(--sapFontFamilyMono, monospace)',
                                display: 'block',
                                overflow: 'hidden',
                                textOverflow: 'ellipsis',
                            }}
                        >
                            {row.seller_sku ?? '(ไม่มี SKU)'} · Item {row.item_id}
                            {row.variant_id ? ` · Var ${row.variant_id}` : ''}
                        </Label>
                    </span>
                </span>
            ),
        },
        { key: 'shop', header: 'ร้าน', priority: 'medium', minWidth: 140, render: (row) => <Text maxLines={2}>{row.shop ?? '—'}</Text> },
        {
            key: 'info',
            header: 'แบรนด์ / หมวดหมู่',
            priority: 'medium',
            minWidth: 180,
            render: (row) =>
                row.detail ? (
                    <span style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem' }}>
                        <Text>{row.detail.brand ?? '—'}</Text>
                        <Label wrappingType="Normal">{row.detail.category ?? '—'}</Label>
                    </span>
                ) : (
                    <Label title="ยังไม่ได้ดึงรายละเอียด — คลิกแถวเพื่อดึง">ยังไม่ได้ดึงรายละเอียด</Label>
                ),
        },
        {
            key: 'price',
            header: 'ราคา',
            priority: 'high',
            align: 'right',
            minWidth: 90,
            sort: sortFor('price'),
            render: (row) =>
                row.price === null || row.price === '' ? <ObjectStatus state="Critical">ไม่มีราคา</ObjectStatus> : <Text>{money(row.price)}</Text>,
        },
        {
            // criticality: หมด = แดง, เหลือน้อย = ส้ม, พอ = เขียว
            key: 'quantity',
            header: 'สต็อก',
            priority: 'high',
            align: 'right',
            minWidth: 80,
            sort: sortFor('quantity'),
            render: (row) =>
                row.quantity === null ? (
                    <Text>—</Text>
                ) : (
                    <ObjectStatus
                        state={row.quantity <= 0 ? 'Negative' : row.quantity <= LOW_STOCK ? 'Critical' : 'Positive'}
                        showDefaultIcon={row.quantity <= LOW_STOCK}
                        title={row.quantity <= 0 ? 'สินค้าหมด' : row.quantity <= LOW_STOCK ? `เหลือน้อย (≤ ${LOW_STOCK})` : undefined}
                    >
                        {number(row.quantity)}
                    </ObjectStatus>
                ),
        },
        {
            // criticality: เปิดขาย = เขียว, ไม่ได้ขาย = แดง
            key: 'status',
            header: 'สถานะ',
            priority: 'high',
            minWidth: 110,
            sort: sortFor('status'),
            render: (row) => (
                <ObjectStatus state={row.is_active ? 'Positive' : 'Negative'} showDefaultIcon>
                    {row.status ?? (row.is_active ? 'active' : 'inactive')}
                </ObjectStatus>
            ),
        },
        {
            key: 'changed',
            header: 'เปลี่ยนแปลงล่าสุด',
            priority: 'low',
            minWidth: 130,
            sort: sortFor('changed'),
            render: (row) => (
                <Text title="ครั้งล่าสุดที่ข้อมูลจากร้าน (SKU ชื่อ สถานะ ราคา สต็อก รูป ลิงก์) เปลี่ยน — นับตั้งแต่ระบบเริ่มเก็บ ก่อนหน้านั้นคือวันที่พบครั้งแรก">
                    {dateTime(row.data_changed_at)}
                </Text>
            ),
        },
        {
            key: 'synced',
            header: 'ซิงค์ล่าสุด',
            priority: 'low',
            minWidth: 130,
            sort: sortFor('synced'),
            // criticality: ไม่ได้ซิงค์นานเกิน STALE_SYNC_DAYS วัน = ส้ม
            render: (row) => {
                const stale = !row.last_synced_at || Date.now() - new Date(row.last_synced_at).getTime() > STALE_SYNC_DAYS * 86_400_000;
                return stale ? (
                    <ObjectStatus state="Critical" showDefaultIcon title={`ไม่ได้ซิงค์เกิน ${STALE_SYNC_DAYS} วัน`}>
                        {dateTime(row.last_synced_at)}
                    </ObjectStatus>
                ) : (
                    <Text>{dateTime(row.last_synced_at)}</Text>
                );
            },
        },
        { key: 'pim', header: 'สินค้าใน PIM', priority: 'high', minWidth: 160, render: pimCell },
        {
            key: 'actions',
            header: '',
            popinText: 'จัดการ',
            priority: 'always',
            align: 'right',
            minWidth: 136,
            render: (row) => (
                <span style={{ display: 'inline-flex', gap: '0.125rem' }}>
                    <Button
                        design="Transparent"
                        icon="detail-view"
                        tooltip="รายละเอียดสินค้าบนแพลตฟอร์ม"
                        accessibleName="รายละเอียด"
                        onClick={() => setDetailTarget(row)}
                    />
                    <Button
                        design="Transparent"
                        icon="source-code"
                        tooltip="Raw JSON — response จาก API ของแพลตฟอร์ม"
                        accessibleName="Raw JSON"
                        onClick={() => setRawTarget(row)}
                    />
                    {row.url && (
                        <Button
                            design="Transparent"
                            icon="action"
                            tooltip={`เปิดบน ${PLATFORM_LABEL[row.platform] ?? row.platform}`}
                            accessibleName={`เปิดบน ${PLATFORM_LABEL[row.platform] ?? row.platform}`}
                            onClick={() => window.open(row.url ?? undefined, '_blank', 'noopener,noreferrer')}
                        />
                    )}
                </span>
            ),
        },
    ];
    const columnByKey = new Map(columns.map((c) => [c.key, c]));
    const visibleColumns = columnPrefs.order
        .filter((k) => !columnPrefs.hidden.includes(k))
        .map((k) => columnByKey.get(k))
        .filter((c): c is FioriResponsiveColumn<Row> => Boolean(c));
    // SmartTable criticality → row highlight bar: red = out of stock / not selling, orange = needs a look
    const rowCriticality = (row: Row): 'Negative' | 'Critical' | 'None' => {
        if (!row.is_active || row.quantity === 0) return 'Negative';
        if (!row.pim || row.price === null || row.price === '' || (row.quantity !== null && row.quantity <= LOW_STOCK)) return 'Critical';
        return 'None';
    };
    const CRITICALITY_CLASS: Record<'Negative' | 'Critical' | 'None', string | undefined> = {
        Negative: pm.rowNegative,
        Critical: pm.rowCritical,
        None: undefined,
    };
    const tableSortBy = filters.sort ? [{ id: filters.sort, desc: filters.dir === 'desc' }] : [];
    // column widths (sap.ui.table ColumnResizing): drag a header edge, double-click to fit,
    // "Column Widths" static / flexible / mixed in the footer — remembered per browser
    const tableAreaRef = useRef<HTMLDivElement>(null);
    const columnWidths = useTableColumnWidths({
        tableId: 'marketplace-product-master',
        gridActive: tableType === 'grid',
        resizableKeys: visibleColumns.filter((c) => c.key !== 'actions').map((c) => c.key),
        areaRef: tableAreaRef,
    });
    const tableColumns: AnalyticalTableColumnDefinition[] = visibleColumns.map((c) => {
        const userWidth = c.key === 'actions' ? undefined : columnWidths.gridWidths[c.key];
        return {
            id: c.key,
            accessor: 'id',
            Header: typeof c.header === 'string' ? c.header : '',
            headerLabel: c.popinText ?? (typeof c.header === 'string' ? c.header : undefined),
            // data-column-id-cell-text: the table's double-click auto-fit and the width modes measure it
            Cell: ({ row }: AnalyticalTableCellInstance) => (
                <span data-column-id-cell-text={c.key} className={lr.gridCell}>
                    {c.render(row.original as Row)}
                </span>
            ),
            // a user-set width may go below the column's own min width — down to the drag minimum
            minWidth: userWidth !== undefined ? 48 : typeof c.minWidth === 'number' ? c.minWidth : undefined,
            width: c.key === 'actions' ? 96 : userWidth,
            hAlign: c.align === 'right' ? 'End' : 'Begin',
            vAlign: 'Middle',
            disableSortBy: !c.sort,
            disableResizing: c.key === 'actions',
            autoResizable: c.key !== 'actions',
            disableDragAndDrop: c.key === 'actions',
        };
    });
    const columnLabels: Record<string, string> = {
        platform: 'Platform',
        listing: 'สินค้า',
        shop: 'ร้าน',
        info: 'แบรนด์ / หมวดหมู่',
        price: 'ราคา',
        quantity: 'สต็อก',
        status: 'สถานะ',
        changed: 'เปลี่ยนแปลงล่าสุด',
        synced: 'ซิงค์ล่าสุด',
        pim: 'สินค้าใน PIM',
        actions: 'จัดการ (รายละเอียด / เปิดบนแพลตฟอร์ม)',
    };

    const variantManagement = (
        <VariantManagement
            titleText="มุมมอง"
            closeOnItemSelect
            dirtyState={variantDirty}
            hideShare
            hideCreatedBy
            onSelect={(e) => {
                const name = e.detail.selectedVariant.children;
                applyVariant(variantOf(name));
            }}
            onSave={() =>
                current.name !== STANDARD && saveVariants(variants.map((v) => (v.name === current.name ? { ...v, filters: draft, hidden } : v)))
            }
            onSaveAs={(e) => {
                const name = e.detail.children.trim();
                const isDefault = Boolean(e.detail.isDefault);
                const others = variants.filter((v) => v.name !== name).map((v) => (isDefault ? { ...v, isDefault: false } : v));
                saveVariants([...others, { name, isDefault, filters: draft, hidden }]);
                setCurrentVariant(name);
            }}
            onSaveManageViews={(e) => {
                const { deletedVariants, updatedVariants, variants: after } = e.detail;
                const deleted = new Set(deletedVariants.map((v) => v.children));
                const renamed = new Map(updatedVariants.map((u) => [u.prevVariant?.children ?? u.children, u.children]));
                const defaultName = after.find((v) => v.isDefault)?.children;
                const next = variants
                    .filter((v) => !deleted.has(v.name))
                    .map((v) => {
                        const name = renamed.get(v.name) ?? v.name;
                        return { ...v, name, isDefault: defaultName !== undefined ? name === defaultName : v.isDefault };
                    });
                saveVariants(next);
                if (deleted.has(currentVariant)) applyVariant(variantOf(STANDARD));
                else if (renamed.has(currentVariant)) setCurrentVariant(renamed.get(currentVariant) ?? currentVariant);
            }}
        >
            <VariantItem readOnly hideDelete labelReadOnly isDefault={!variants.some((v) => v.isDefault)} selected={currentVariant === STANDARD}>
                {STANDARD}
            </VariantItem>
            {variants.map((v) => (
                <VariantItem key={v.name} isDefault={v.isDefault} selected={currentVariant === v.name}>
                    {v.name}
                </VariantItem>
            ))}
        </VariantManagement>
    );

    const pageHeading = (size: 'H3' | 'H4') => (
        <span className={pm.heading}>
            <Title level="H2" size={size} wrappingType="Normal" className={lr.pageTitle}>
                {pageTitle}
            </Title>
        </span>
    );

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={pageTitle} />
            <DynamicPage
                className={`${lr.dynamicPage} ${pm.dynamicPage}`}
                onTitleToggle={remeasureSoon}
                onPinButtonToggle={remeasureSoon}
                titleArea={
                    <DynamicPageTitle
                        // ชื่อหน้า + มุมมอง (VariantManagement) ข้างกัน; ใต้ชื่อเป็นคำอธิบายหน้า + สรุปตัวกรอง
                        className={lr.title}
                        heading={pageHeading('H3')}
                        snappedHeading={pageHeading('H4')}
                        subheading={
                            <span className={pm.subheading}>
                                <Text>{PAGE_DESCRIPTION}</Text>
                                <Label>{expandedSummary}</Label>
                            </span>
                        }
                        snappedSubheading={<Label>{snappedSummary}</Label>}
                        actionsBar={
                            <Toolbar design="Transparent">
                                {/* ค้นหารายการสินค้า (listing-search): the binding list, the search of one product number, the drafts */}
                                <ToolbarButton
                                    design="Transparent"
                                    icon="search"
                                    text={tNav('marketplaceListingSearch')}
                                    onClick={() => router.visit(LISTING_BINDINGS_URL)}
                                />
                                {selectedIds.length > 0 && (
                                    <>
                                        <ToolbarButton
                                            design="Transparent"
                                            icon="decline"
                                            text={`ล้างที่เลือก (${number(selectedIds.length)})`}
                                            onClick={() => setSelected({})}
                                        />
                                        {MATCHING_ACTIONS && <ToolbarSeparator />}
                                    </>
                                )}
                                {MATCHING_ACTIONS && (
                                    <ToolbarButton
                                        icon="chain-link"
                                        text={`จับคู่สินค้า (Product Matching)${selectedIds.length > 0 ? ` (${number(selectedIds.length)})` : ''}`}
                                        onClick={goToMatching}
                                    />
                                )}
                                {MATCHING_ACTIONS && (
                                    <ToolbarButton
                                        design="Emphasized"
                                        icon="product"
                                        disabled={selectedIds.length > 0 && selectedMappingIds().length === 0}
                                        tooltip={
                                            selectedIds.length > 0 && selectedMappingIds().length === 0
                                                ? 'สินค้าที่เลือกยังไม่ได้จับคู่กับ PIM — ไม่มีสินค้าให้แมพ (จับคู่ก่อน)'
                                                : 'สินค้าของทุกแพลตฟอร์มในตารางเดียว'
                                        }
                                        text={`${tNav('productCategoryMapping')}${appliedPlatform ? ` · ${PLATFORM_LABEL[appliedPlatform]}` : ''}${
                                            selectedIds.length > 0 && selectedMappingIds().length > 0
                                                ? ` (${number(selectedMappingIds().length)})`
                                                : ''
                                        }`}
                                        onClick={goToMapping}
                                    />
                                )}
                            </Toolbar>
                        }
                    />
                }
                headerArea={
                    <DynamicPageHeader>
                        <FilterBar
                            // SmartFilterBar (sample FiscalDates): own toolbar — saved views at the start,
                            // Hide/Show Filter Bar, Filters (n) and Go at the end
                            className={lr.smartFilterBar}
                            header={SAVED_VIEWS ? variantManagement : undefined}
                            showGoOnFB
                            showClearOnFB
                            showRestoreOnFB={SAVED_VIEWS && variantDirty}
                            showResetButton
                            activeFiltersCount={withValues.filter((k) => k !== 'search').length || undefined}
                            filterContainerWidth="14rem"
                            onGo={go}
                            onClear={() => setDraft(EMPTY_FILTERS)}
                            onRestore={() => {
                                setDraft(current.filters);
                                setHidden(current.hidden);
                            }}
                            onFiltersDialogSave={(e) =>
                                setHidden(
                                    (['platforms', 'shop_ids', 'status', 'matching'] as FilterKey[]).filter(
                                        (k) => !e.detail.selectedFilterKeys.includes(k),
                                    ),
                                )
                            }
                            search={
                                <Input
                                    placeholder="ค้นหา ชื่อ, SKU, Item ID หรือ SKU ใน PIM..."
                                    value={draft.search}
                                    icon={<FilterBarSearchIcon onClick={go} />}
                                    onInput={(e) => {
                                        const value = e.target.value;
                                        setDraft((d) => ({ ...d, search: value }));
                                    }}
                                    onKeyDown={(e) => {
                                        if (e.key === 'Enter') go();
                                    }}
                                />
                            }
                        >
                            <FilterGroupItem
                                filterKey="platforms"
                                label={FILTER_LABEL.platforms}
                                active={draft.platforms.length > 0}
                                hiddenInFilterBar={hidden.includes('platforms')}
                            >
                                <MultiComboBox
                                    showSelectAll
                                    placeholder="ทุก platform"
                                    onSelectionChange={(e) => setPlatforms(selectedKeys(e.detail.items) as Platform[])}
                                >
                                    {platforms.map((p) => (
                                        <MultiComboBoxItem
                                            key={p.value}
                                            data-key={p.value}
                                            text={p.label}
                                            selected={draft.platforms.includes(p.value)}
                                        />
                                    ))}
                                </MultiComboBox>
                            </FilterGroupItem>
                            <FilterGroupItem
                                filterKey="shop_ids"
                                label={FILTER_LABEL.shop_ids}
                                active={draft.shop_ids.length > 0}
                                hiddenInFilterBar={hidden.includes('shop_ids')}
                            >
                                <MultiComboBox
                                    showSelectAll
                                    placeholder={`ทุกร้าน (${shopOptions.length})`}
                                    onSelectionChange={(e) => {
                                        const ids = selectedKeys(e.detail.items).map(Number);
                                        setDraft((d) => ({ ...d, shop_ids: ids }));
                                    }}
                                >
                                    {shopOptions.map((s) => (
                                        <MultiComboBoxItem
                                            key={s.id}
                                            data-key={String(s.id)}
                                            text={s.name}
                                            additionalText={PLATFORM_LABEL[s.platform ?? ''] ?? s.platform ?? ''}
                                            selected={draft.shop_ids.includes(s.id)}
                                        />
                                    ))}
                                </MultiComboBox>
                            </FilterGroupItem>
                            <FilterGroupItem
                                filterKey="status"
                                label={FILTER_LABEL.status}
                                active={draft.status.length > 0}
                                hiddenInFilterBar={hidden.includes('status')}
                            >
                                <MultiComboBox
                                    showSelectAll
                                    placeholder="ทุกสถานะ"
                                    onSelectionChange={(e) => {
                                        const values = selectedKeys(e.detail.items) as StatusValue[];
                                        setDraft((d) => ({ ...d, status: values }));
                                    }}
                                >
                                    {(Object.keys(STATUS_LABEL) as StatusValue[]).map((v) => (
                                        <MultiComboBoxItem key={v} data-key={v} text={STATUS_LABEL[v]} selected={draft.status.includes(v)} />
                                    ))}
                                </MultiComboBox>
                            </FilterGroupItem>
                            <FilterGroupItem
                                filterKey="matching"
                                label={FILTER_LABEL.matching}
                                active={draft.matching.length > 0}
                                hiddenInFilterBar={hidden.includes('matching')}
                            >
                                <MultiComboBox
                                    showSelectAll
                                    placeholder="ทั้งหมด"
                                    onSelectionChange={(e) => {
                                        const values = selectedKeys(e.detail.items) as MatchingValue[];
                                        setDraft((d) => ({ ...d, matching: values }));
                                    }}
                                >
                                    {(Object.keys(MATCHING_LABEL) as MatchingValue[]).map((v) => (
                                        <MultiComboBoxItem key={v} data-key={v} text={MATCHING_LABEL[v]} selected={draft.matching.includes(v)} />
                                    ))}
                                </MultiComboBox>
                            </FilterGroupItem>
                        </FilterBar>
                    </DynamicPageHeader>
                }
            >
                <div className={pm.content}>
                    {shops.length === 0 ? (
                        <FioriMessageStrip severity="information">ไม่มีร้านที่คุณมีสิทธิ์เข้าถึง</FioriMessageStrip>
                    ) : (
                        <div ref={fillRef} className={`${styles.card} ${pm.fillCard}`} style={fillHeight ? { height: fillHeight } : undefined}>
                            <div className={pm.kpis}>
                                {[
                                    { label: 'สินค้าทั้งหมด', value: number(stats.total) },
                                    { label: 'เปิดขาย', value: number(stats.active) },
                                    { label: 'จับคู่กับ PIM แล้ว', value: number(stats.matched) },
                                    { label: 'ซิงค์ล่าสุด', value: dateTime(stats.last_synced_at) },
                                ].map((k) => (
                                    <span key={k.label} className={pm.kpi}>
                                        <Label>{k.label}</Label>
                                        <Text style={{ fontSize: 'var(--sapFontLargeSize)', fontWeight: 700 }}>{k.value}</Text>
                                    </span>
                                ))}
                            </div>

                            {/* SmartTable header: title + row count, paging, settings, export */}
                            <div className={pm.tableToolbar}>
                                <Title level="H3" size="H5">
                                    สินค้า ({number(rows.total)})
                                </Title>
                                <span className={pm.tableToolbarEnd}>
                                    <Pager
                                        currentPage={rows.current_page}
                                        lastPage={rows.last_page}
                                        perPage={rows.per_page}
                                        perPageLabel="ต่อหน้า"
                                        onPerPageChange={(value) => visit(applied, { per_page: value })}
                                        onGoToPage={(page) => visit(applied, { page })}
                                    />
                                    <SegmentedButton
                                        accessibleName="ประเภทตาราง"
                                        onSelectionChange={(e) => {
                                            const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                                            if (v === 'grid' || v === 'responsive') chooseTableType(v);
                                        }}
                                    >
                                        <SegmentedButtonItem
                                            data-value="grid"
                                            icon="table-view"
                                            tooltip="Grid Table — ตารางแบบช่อง ลากขยาย/สลับคอลัมน์ได้"
                                            selected={tableType === 'grid'}
                                        />
                                        <SegmentedButtonItem
                                            data-value="responsive"
                                            icon="list"
                                            tooltip="Responsive Table — คอลัมน์ที่ไม่พอที่จะย้ายไปแสดงใต้แถว (เหมาะกับจอเล็ก)"
                                            selected={tableType === 'responsive'}
                                        />
                                    </SegmentedButton>
                                    <Button
                                        design="Transparent"
                                        icon="action-settings"
                                        tooltip="ตั้งค่าตาราง (เลือก/เรียงคอลัมน์)"
                                        accessibleName="ตั้งค่าตาราง"
                                        onClick={() => setSettingsOpen(true)}
                                    />
                                    <Button
                                        design="Transparent"
                                        icon="excel-attachment"
                                        tooltip={`ส่งออก Excel — ทุกแถวตามตัวกรอง (${number(rows.total)} รายการ) เฉพาะคอลัมน์ที่แสดง`}
                                        accessibleName="ส่งออก Excel"
                                        disabled={rows.total === 0 || dirty}
                                        onClick={() => {
                                            window.location.href = exportUrl();
                                        }}
                                    />
                                </span>
                            </div>

                            <div className={styles.divider} />

                            <div ref={tableAreaRef} className={`${styles.busyArea} ${pm.tableArea}`} aria-busy={navigating}>
                                {dirty && !navigating && (
                                    <div className={pm.staleOverlay}>
                                        <div className={pm.staleMessage}>
                                            <Text>ตัวกรองเปลี่ยนแล้ว — กด Go เพื่ออัปเดตตาราง</Text>
                                            <Button design="Emphasized" onClick={go}>
                                                Go
                                            </Button>
                                        </div>
                                    </div>
                                )}
                                {/* SmartTable's default table type = grid table (sap.ui.table.Table) → AnalyticalTable */}
                                {tableType === 'grid' ? (
                                    <AnalyticalTable
                                        data={rows.data}
                                        columns={tableColumns}
                                        columnOrder={visibleColumns.map((c) => c.key)}
                                        onColumnsReorder={(e) => {
                                            const moved = e.detail.columnsNewOrder
                                                .map((c) => String(c.id))
                                                .filter((k) => DEFAULT_COLUMN_ORDER.includes(k));
                                            saveColumnPrefs({
                                                ...columnPrefs,
                                                order: [...moved, ...columnPrefs.order.filter((k) => !moved.includes(k))],
                                            });
                                        }}
                                        visibleRowCountMode="Auto"
                                        style={{ height: '100%' }}
                                        rowHeight={64}
                                        {...columnWidths.gridTableProps}
                                        sortable
                                        filterable={false}
                                        groupable={false}
                                        selectionMode="Multiple"
                                        selectionBehavior="RowSelector"
                                        selectedRowIds={Object.fromEntries(selectedIds.map((id) => [String(id), true]))}
                                        onRowSelect={(e) => {
                                            // keep ticks of rows on other pages; this page's rows follow the table
                                            const onPage = new Set(rows.data.map((r) => String(r.id)));
                                            const kept = selectedIds.map(String).filter((id) => !onPage.has(id));
                                            const here = Object.entries(e.detail.selectedRowIds)
                                                .filter(([id, on]) => on && onPage.has(id))
                                                .map(([id]) => id);
                                            onSelectionChange([...kept, ...here]);
                                        }}
                                        onRowClick={(e) => setDetailTarget(e.detail.row.original as Row)}
                                        onSort={(e) => {
                                            const id = String(e.detail.column.id);
                                            const dir = e.detail.sortDirection;
                                            visit(applied, dir === 'asc' || dir === 'desc' ? { sort: id, dir } : { sort: null });
                                        }}
                                        reactTableOptions={{
                                            getRowId: (row: Row) => String(row.id),
                                            manualSortBy: true,
                                            autoResetSelectedRows: false,
                                            autoResetSortBy: false,
                                            // the server sorts — the header shows what it sorted by
                                            useControlledState: (state: Record<string, unknown>) => ({ ...state, sortBy: tableSortBy }),
                                        }}
                                        withRowHighlight
                                        highlightField={(row) => rowCriticality(row as Row)}
                                        loading={showBusy}
                                        noDataText={
                                            stats.total === 0
                                                ? `ยังไม่มีข้อมูล — ซิงค์ listing ของร้านที่หน้า "จับคู่สินค้า" ก่อน`
                                                : 'ไม่พบสินค้าที่ตรงตามเงื่อนไข'
                                        }
                                        NoDataComponent={showBusy ? undefined : AnalyticalTableNoData}
                                    />
                                ) : (
                                    // Responsive Table (sap.m.Table): columns pop in below the row on narrow screens
                                    <div className={pm.responsiveScroll}>
                                        <FioriResponsiveTable
                                            key={columnWidths.responsiveTableProps.key}
                                            columnWidthsKey={columnWidths.responsiveTableProps.columnWidthsKey}
                                            widthMode={columnWidths.widthMode}
                                            variant="plain"
                                            columns={visibleColumns}
                                            rows={rows.data}
                                            getRowKey={(row) => row.id}
                                            onRowClick={setDetailTarget}
                                            selectedKeys={selectedIds}
                                            onSelectionChange={onSelectionChange}
                                            rowClassName={(row) => CRITICALITY_CLASS[rowCriticality(row)]}
                                            emptyMessage={
                                                stats.total === 0
                                                    ? `ยังไม่มีข้อมูล — ซิงค์ listing ของร้านที่หน้า "จับคู่สินค้า" ก่อน`
                                                    : 'ไม่พบสินค้าที่ตรงตามเงื่อนไข'
                                            }
                                        />
                                    </div>
                                )}
                            </div>

                            <div className={pm.footerNote}>
                                <Label>
                                    แสดง {rows.data.length} จาก {number(rows.total)} รายการ
                                </Label>
                                <ColumnWidthModeButtons value={columnWidths.widthMode} onChange={columnWidths.chooseWidthMode} />
                            </div>
                        </div>
                    )}
                </div>
            </DynamicPage>

            <TableSettingsDialog
                open={settingsOpen}
                columns={DEFAULT_COLUMN_ORDER.map((key) => ({ key, label: columnLabels[key] ?? key, required: REQUIRED_COLUMNS.includes(key) }))}
                prefs={columnPrefs}
                defaults={DEFAULT_COLUMN_PREFS}
                onClose={() => setSettingsOpen(false)}
                onSave={saveColumnPrefs}
                onResetWidths={columnWidths.resetWidths}
            />

            <ProductMatchingDetailDialog
                listing={detailTarget}
                pageUrl="/catalog/marketplace/product-matching"
                canRefresh={canEdit}
                canOpenProduct={canEdit}
                onClose={() => setDetailTarget(null)}
            />
            <ListingRawJsonDialog
                listing={rawTarget}
                pageUrl="/catalog/marketplace/product-matching"
                canRefresh={canEdit}
                canExportPostman={canExportPostman}
                onClose={() => setRawTarget(null)}
            />
        </AppLayout>
    );
}
