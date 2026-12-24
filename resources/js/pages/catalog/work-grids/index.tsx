import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FioriColumnSort } from '@/components/fiori-responsive-table';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/cart.js';
import '@ui5/webcomponents-icons/dist/clear-filter.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/document.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/filter.js';
import '@ui5/webcomponents-icons/dist/hint.js';
import '@ui5/webcomponents-icons/dist/locked.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import '@ui5/webcomponents-icons/dist/upload-to-cloud.js';
import {
    Bar,
    Button,
    CheckBox,
    Dialog,
    Icon,
    IllustratedMessage,
    Input,
    Label,
    MessageStrip,
    ObjectStatus,
    Option,
    SegmentedButton,
    SegmentedButtonItem,
    Select,
    Tag,
    Text,
} from '@ui5/webcomponents-react';
import { useCallback, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { ListingMappingDialog, type MappingListing } from '../marketplace/listing-mapping-dialog';
import { PlatformBadge, type Platform } from '../marketplace/listing-sync-ui';
import { MasterListPage, MasterPagination, masterStyles, StrongText } from '../master-crud';
import { AdvancedPermissionsDialog } from './advanced-permissions-dialog';
import { ColumnFilterDialog } from './column-filter-dialog';
import { CreateListingDialog, NewDraftsDialog } from './create-listing';
import { MAX_PUSH, PushCell, PushConfirm, useEcommercePush, type PushInfo, type PushOutcome } from './ecommerce-push';
import { WorkGridColumnsDialog } from './work-grid-columns-dialog';
import styles from './work-grids.module.css';

const URL = '/catalog/work-grids';
const STATUSES = ['not_started', 'in_progress', 'done'] as const;
type WorkStatus = (typeof STATUSES)[number];
const FILTERS = ['all', ...STATUSES] as const;
type StatusFilter = (typeof FILTERS)[number];
const STATUS_DESIGN: Record<WorkStatus, 'Neutral' | 'Information' | 'Positive'> = {
    not_started: 'Neutral',
    in_progress: 'Information',
    done: 'Positive',
};

interface ViewRef {
    id: number;
    name: string;
    /** rows are marketplace listings (bound to PIM), not products */
    is_ecommerce: boolean;
    access: 'manage' | 'edit' | 'view' | 'none';
}
interface Column {
    id: number;
    code: string;
    name: string;
    type: string;
    /** its header filter (WorkGridColumnQuery::filterType) and whether it sorts */
    filter: 'text' | 'option' | 'boolean' | 'presence';
    sortable: boolean;
    can_add: boolean;
    can_edit: boolean;
}
interface Cell {
    text?: string;
    url?: string;
    image?: boolean;
    count?: number;
}

interface Row {
    /** the product; in an E-Commerce grid the listing */
    id: number;
    /** null: a product grid's row is the product itself; in an E-Commerce grid the listing's product (null for a bundle) */
    sku: string | null;
    product_id?: number | null;
    item_id?: string;
    variant_id?: string;
    seller_sku?: string | null;
    platform?: Platform | null;
    platform_label?: string | null;
    shop?: string | null;
    listing_status?: string | null;
    /** E-Commerce: the item's category / brand on the platform */
    category?: string | null;
    brand?: string | null;
    is_active?: boolean;
    product_status?: string;
    name: string | null;
    image: string | null;
    filled: number;
    /** E-Commerce grid: what a push needs, of which `filled` are there */
    total?: number;
    /** E-Commerce grid: "ส่งอัปเดต" — why not now, and the last push from here */
    push?: PushInfo;
    work_status: WorkStatus;
    manual: boolean;
    cells: Record<string, Cell>;
    /** the "ALL" grid: each other grid's status of the product, by grid id (current.status_grids) */
    grid_statuses?: Record<string, { status: WorkStatus; manual: boolean } | null>;
    /** the "ALL" grid: their overall status — done when all are, not started when none has started */
    all_status?: WorkStatus | null;
    /** the "ALL" grid: when each grid's status became done ("CompleteOn"), by grid id; when all were */
    grid_completed?: Record<string, string | null>;
    all_completed_at?: string | null;
    created_by?: string | null;
    created_at?: string | null;
    updated_by?: string | null;
    updated_at?: string | null;
    status_by: string | null;
    status_at: string | null;
}
interface Props {
    views: ViewRef[];
    current: {
        id: number;
        name: string;
        is_ecommerce: boolean;
        access: 'manage' | 'edit' | 'view' | 'none';
        column_ids: number[];
        columns: Column[];
        /** the columns the user shows (column filter); cells come for these only */
        shown_ids: number[];
        total_columns: number;
        hidden_columns: number;
        /** the "ALL" grid: the other grids whose status it shows, a column each */
        /** an E-Commerce grid's status of a product sums up the product's listings there */
        status_grids?: { id: number; name: string; is_ecommerce: boolean }[];
    } | null;
    rows: { data: Row[]; total: number; current_page: number; last_page: number } | null;
    /** deferred (counting every row is slow on a big grid): undefined until it comes, after the rows */
    counts?: Record<StatusFilter, number> | null;
    filters: {
        search: string;
        status: StatusFilter;
        per_page: number;
        platform: PlatformFilter;
        shop: number | null;
        /** the column header filters that apply (f[key]=value) and the header sort */
        columns: Record<string, string>;
        sort: string | null;
        dir: 'asc' | 'desc';
    };
    /** E-Commerce grid: rows on each platform (searched, any status) */
    platformCounts: Record<PlatformFilter, number> | null;
    /** E-Commerce grid: the shops with rows on the platform picked (searched, any status) */
    shopOptions: { id: number; name: string; platform: string; platform_label: string; count: number }[] | null;
    can: {
        create: boolean;
        edit: boolean;
        delete: boolean;
        /** drag the tabs into another order (everyone's) */
        reorder?: boolean;
        setStatus: boolean;
        permissions: boolean;
        openProduct: boolean;
        /** E-Commerce grid: the "จัดการ" dialog */
        manageListing: boolean;
        /** E-Commerce grid: "ส่งอัปเดต" on some platform */
        push: boolean;
        createListing: boolean;
    };
    /** sent only when asked for (a partial reload as Customize Field / Advanced permissions opens) */
    attributeOptions?: { id: number; code: string; name: string }[];
    attributeFamilies?: { id: number; code: string; name: string }[];
}

type FilterOption = { value: string; label: string };

/**
 * A tab switch asks for these only: the grid's own props — not the shared ones (the user's
 * permissions, the menu…) nor the dialogs' attribute lists; the status counts come after
 * (WorkGridController: deferred, and a partial visit doesn't load deferred props by itself).
 */
const TAB_PROPS = ['views', 'current', 'rows', 'filters', 'platformCounts', 'shopOptions', 'can'];

/** attribute columns a grid shows until the user picks others (WorkGridController::DEFAULT_SHOWN) */
const DEFAULT_SHOWN = 20;

const PLATFORM_FILTERS = ['all', 'lazada', 'shopee', 'tiktok', 'woocommerce'] as const;
type PlatformFilter = (typeof PLATFORM_FILTERS)[number];
const PLATFORM_NAME: Record<Exclude<PlatformFilter, 'all'>, string> = {
    lazada: 'Lazada',
    shopee: 'Shopee',
    tiktok: 'TikTok',
    woocommerce: 'WooCommerce',
};

const isFilter = (v: unknown): v is StatusFilter => typeof v === 'string' && (FILTERS as readonly string[]).includes(v);

export default function WorkGridIndex({
    views,
    current,
    rows,
    counts,
    filters,
    platformCounts,
    shopOptions,
    can,
    attributeOptions,
    attributeFamilies,
}: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('workGrids.title'), href: URL },
    ];

    const [search, setSearch] = useState(filters.search);
    const [viewDialog, setViewDialog] = useState<'create' | 'edit' | null>(null);
    const [columnsOpen, setColumnsOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);
    // a Customize Field save the server refused (the dialog has closed by then)
    const [columnsError, setColumnsError] = useState<string | null>(null);
    const [permissionsOpen, setPermissionsOpen] = useState(false);

    // the dialogs' attribute lists: fetched the first time one opens, then kept here — a later visit
    // (a Customize Field save inside the open Advanced permissions) doesn't send them again
    const [pickLists, setPickLists] = useState<{
        options: NonNullable<Props['attributeOptions']>;
        families: NonNullable<Props['attributeFamilies']>;
    } | null>(attributeOptions && attributeFamilies ? { options: attributeOptions, families: attributeFamilies } : null);
    const [pickListsLoading, setPickListsLoading] = useState(false);
    const withPickLists = (open: () => void) => {
        if (pickLists) {
            open();
            return;
        }
        setPickListsLoading(true);
        router.reload({
            only: ['attributeOptions', 'attributeFamilies'],
            onSuccess: (page) => {
                const props = page.props as unknown as Pick<Props, 'attributeOptions' | 'attributeFamilies'>;
                setPickLists({ options: props.attributeOptions ?? [], families: props.attributeFamilies ?? [] });
                open();
            },
            onFinish: () => setPickListsLoading(false),
        });
    };

    // a tab: the grid's props only, the page stays (header, dialogs); the counts follow
    const [countsLoading, setCountsLoading] = useState(false);
    // the tab clicked, until its grid comes: shown selected at once, the table busy meanwhile (the
    // table's own busy indicator leaves partial visits alone)
    const [switchingTo, setSwitchingTo] = useState<number | null>(null);
    // the tabs dragged into another order: shown at once, then saved (everyone's order)
    const [tabOrder, setTabOrder] = useState<number[] | null>(null);
    const [dragTab, setDragTab] = useState<number | null>(null);
    const [dropAt, setDropAt] = useState<{ id: number; after: boolean } | null>(null);
    const orderedViews = useMemo(() => {
        if (!tabOrder) return views;
        const byId = new Map(views.map((v) => [v.id, v]));
        const ordered = tabOrder.map((id) => byId.get(id)).filter((v): v is (typeof views)[number] => v !== undefined);
        // a grid added or gone since: the server's order
        return ordered.length === views.length ? ordered : views;
    }, [views, tabOrder]);
    const dropTab = (targetId: number, after: boolean) => {
        const from = dragTab;
        setDragTab(null);
        setDropAt(null);
        if (from === null || from === targetId) return;
        const ids = orderedViews.map((v) => v.id).filter((id) => id !== from);
        ids.splice(ids.indexOf(targetId) + (after ? 1 : 0), 0, from);
        if (ids.join() === orderedViews.map((v) => v.id).join()) return;
        setTabOrder(ids);
        router.put(
            route('catalog.workGrids.reorder'),
            { ids },
            {
                only: ['views'],
                preserveState: true,
                preserveScroll: true,
                // saved: the server's order from here on; refused: back to it
                onFinish: () => setTabOrder(null),
            },
        );
    };

    const switchTab = (id: number) => {
        setSwitchingTo(id);
        router.get(
            URL,
            { view: id },
            {
                only: TAB_PROPS,
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    setSearch('');
                    setSelected([]);
                    setConfirmIds([]);
                    setPushOutcome(null);
                    setManaging(null);
                    setCountsLoading(true);
                    // once this visit is done: a visit started inside its callbacks would cut it off
                    window.setTimeout(() => router.reload({ only: ['counts'], onFinish: () => setCountsLoading(false) }), 0);
                },
                // another tab clicked meanwhile keeps its own
                onFinish: () => setSwitchingTo((now) => (now === id ? null : now)),
            },
        );
    };

    // a select column's header filter options: fetched as its filter opens, once per grid and column
    const optionCache = useRef(new Map<string, Promise<FilterOption[]>>());
    const loadFilterOptions = useCallback((gridId: number, attributeId: number) => {
        const key = `${gridId}:${attributeId}`;
        let options = optionCache.current.get(key);
        if (!options) {
            options = fetch(`${URL}/${gridId}/filter-options/${attributeId}`, { headers: { Accept: 'application/json' } })
                .then((res) => (res.ok ? (res.json() as Promise<{ options: FilterOption[] }>) : Promise.reject(res)))
                .then((body) => body.options);
            // a failed fetch is tried again next time
            options.catch(() => optionCache.current.delete(key));
            optionCache.current.set(key, options);
        }
        return options;
    }, []);

    // the grid shows a few of its columns (the column filter picks which, kept per user on the
    // server): the server sends cells for those only, the table draws those only
    const defaultShown = useMemo(() => (current?.columns ?? []).slice(0, DEFAULT_SHOWN).map((c) => c.id), [current?.columns]);
    const shownIds = useMemo(() => current?.shown_ids ?? defaultShown, [current?.shown_ids, defaultShown]);
    const applyShown = (ids: number[]) => {
        if (current) router.put(`${URL}/${current.id}/shown-columns`, { columns: ids }, { preserveScroll: true, preserveState: true });
    };
    const [filterOpen, setFilterOpen] = useState(false);

    // E-Commerce grid: "จัดการ" (listing search's dialog) and "ส่งอัปเดต"
    const [managing, setManaging] = useState<MappingListing | null>(null);
    const savedInDialog = useRef(false);
    const [selected, setSelected] = useState<string[]>([]);
    const [confirmIds, setConfirmIds] = useState<number[]>([]);
    const [pushOutcome, setPushOutcome] = useState<PushOutcome | null>(null);
    const reloadRows = () => router.reload({ only: ['rows', 'counts', 'platformCounts', 'shopOptions'] });
    const { jobs: pushJobs, push: queuePush, sending } = useEcommercePush(current?.is_ecommerce ? current.id : undefined, reloadRows);
    const canPush = !!current?.is_ecommerce && can.push;
    const [createListingOpen, setCreateListingOpen] = useState(false);
    const [draftsOpen, setDraftsOpen] = useState(false);
    const sendPush = async () => {
        const outcome = await queuePush(confirmIds);
        setConfirmIds([]);
        setPushOutcome(outcome);
        if (!outcome.error) setSelected([]);
        if (outcome.queued > 0) reloadRows();
    };

    const load = (params: Record<string, string | number | Record<string, string> | undefined>) =>
        router.get(
            URL,
            {
                view: current?.id,
                search: filters.search || undefined,
                status: filters.status,
                per_page: filters.per_page,
                platform: filters.platform === 'all' ? undefined : filters.platform,
                shop: filters.shop ?? undefined,
                f: filters.columns,
                sort: filters.sort ?? undefined,
                dir: filters.sort ? filters.dir : undefined,
                ...params,
            },
            { preserveState: true, preserveScroll: true },
        );
    // the column header menus call it from the memoized columns: always the latest
    const loadRef = useRef(load);
    loadRef.current = load;
    const columnFilterCount = Object.keys(filters.columns).length;

    const setStatus = (row: Row, status: string) =>
        router.put(`${URL}/${current?.id}/status`, current?.is_ecommerce ? { listing_id: row.id, status } : { product_id: row.id, status }, {
            preserveScroll: true,
            preserveState: true,
        });

    const statusLabel = (s: WorkStatus) => t(`workGrids.status_${s}`);

    // the status picker (or a read-only tag) — the grid and the list view both show it
    const statusControl = (row: Row) =>
        can.setStatus ? (
            <Select
                style={{ width: '10.5rem' }}
                accessibleName={t('workGrids.workStatus')}
                value={row.manual ? row.work_status : 'auto'}
                onChange={(e) => setStatus(row, e.detail.selectedOption.value ?? 'auto')}
            >
                <Option value="auto">{t('workGrids.statusAuto', { status: statusLabel(row.work_status) })}</Option>
                {STATUSES.map((s) => (
                    <Option key={s} value={s}>
                        {statusLabel(s)}
                    </Option>
                ))}
            </Select>
        ) : (
            <Tag design={STATUS_DESIGN[row.work_status]} hideStateIcon>
                {statusLabel(row.work_status)}
            </Tag>
        );

    // memoized: a grid can have hundreds of columns, and the table lays them all out again
    // whenever it gets new column objects (any re-render: busy indicator, a dialog opening)
    const shownSet = useMemo(() => new Set(shownIds), [shownIds]);
    const columns: SmartTableColumn<Row>[] = useMemo(() => {
        if (!current) return [];
        // the column header menu: sort (the server, over every row) and filter (f[key])
        const sortFor = (key: string): FioriColumnSort => ({
            active: filters.sort === key,
            direction: filters.dir,
            onSort: () => loadRef.current({ sort: key, dir: filters.sort === key && filters.dir === 'asc' ? 'desc' : 'asc', page: 1 }),
            onSortDirection: (direction) =>
                loadRef.current(direction === 'clear' ? { sort: undefined, dir: undefined, page: 1 } : { sort: key, dir: direction, page: 1 }),
        });
        const filterFor = (
            key: string,
            type: SmartTableColumnFilter['type'],
            options?: SmartTableColumnFilter['options'],
        ): SmartTableColumnFilter => ({
            type,
            value: filters.columns[key] ?? null,
            options,
            onChange: (value) => {
                // nothing changed (e.g. back to "contains" with an empty box): no reload
                if ((value ?? null) === (filters.columns[key] ?? null)) return;
                const next = { ...filters.columns };
                if (value) next[key] = value;
                else delete next[key];
                loadRef.current({ f: next, page: 1 });
            },
        });
        const skuCell = (row: Row) => {
            if (!row.sku) return <span className={masterStyles.dash}>-</span>;
            // E-Commerce: the listing's own page (มาสเตอร์สินค้าออนไลน์), not the PIM product's
            if (current.is_ecommerce) {
                return (
                    <Link href={`/catalog/online-products/${row.id}`} style={{ fontWeight: 600 }}>
                        {row.sku}
                    </Link>
                );
            }
            return can.openProduct ? (
                <Link href={`/catalog/products/${row.id}`} style={{ fontWeight: 600 }}>
                    {row.sku}
                </Link>
            ) : (
                <Text style={{ fontWeight: 600 }}>{row.sku}</Text>
            );
        };
        const image: SmartTableColumn<Row> = {
            key: 'image',
            header: t('workGrids.image'),
            priority: 'medium',
            width: 64,
            render: (row) =>
                row.image ? (
                    <img
                        src={row.image}
                        alt=""
                        loading="lazy"
                        style={{ width: '2.5rem', height: '2.5rem', objectFit: 'contain', display: 'block' }}
                    />
                ) : (
                    <span className={masterStyles.dash}>-</span>
                ),
        };
        const sku: SmartTableColumn<Row> = {
            key: 'sku',
            header: t('workGrids.sku'),
            priority: 'always',
            width: 150,
            render: skuCell,
            sort: sortFor('sku'),
            filter: filterFor('sku', 'text'),
        };
        const name: SmartTableColumn<Row> = {
            key: 'name',
            header: t('workGrids.productName'),
            priority: 'high',
            minWidth: 220,
            render: (row) => <StrongText>{row.name ?? '-'}</StrongText>,
            sort: sortFor('name'),
            filter: filterFor('name', 'text'),
        };
        const workStatus: SmartTableColumn<Row> = {
            key: 'work_status',
            header: t('workGrids.workStatus'),
            priority: 'always',
            width: 210,
            sort: sortFor('work_status'),
            // grid rows are one line high: who set the status goes in the tooltip there
            renderGrid: (row) => (
                <span
                    style={{ display: 'inline-flex' }}
                    title={row.manual ? t('workGrids.statusSetBy', { name: row.status_by ?? '-', at: formatDateTime(row.status_at) }) : undefined}
                >
                    {statusControl(row)}
                </span>
            ),
            render: (row) => (
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', padding: '0.25rem 0' }}>
                    {statusControl(row)}
                    {row.manual && (
                        <span className={masterStyles.secondary} style={{ fontSize: 'var(--sapFontSmallSize)' }}>
                            {t('workGrids.statusSetBy', { name: row.status_by ?? '-', at: formatDateTime(row.status_at) })}
                        </span>
                    )}
                </div>
            ),
        };
        const attributes = current.columns
            .filter((col) => shownSet.has(col.id))
            .map(
                (col): SmartTableColumn<Row> => ({
                    key: `attr_${col.id}`,
                    header: col.name,
                    priority: 'low',
                    width: 170,
                    render: (row) => <CellView cell={row.cells[col.id]} />,
                    sort: col.sortable ? sortFor(`attr_${col.id}`) : undefined,
                    filter: {
                        ...filterFor(`attr_${col.id}`, col.filter),
                        loadOptions: col.filter === 'option' ? () => loadFilterOptions(current.id, col.id) : undefined,
                    },
                }),
            );

        if (current.is_ecommerce) {
            // รูป | SKU | ชื่อสินค้า | Item ID | Sku ID / Model ID | แพลตฟอร์ม | ร้าน | หมวดหมู่ | แบรนด์ | สถานะสินค้า | สถานะงาน
            return [
                image,
                sku,
                name,
                {
                    key: 'item_id',
                    header: t('workGrids.itemId'),
                    priority: 'high',
                    width: 150,
                    render: (row) => <span className={styles.mono}>{row.item_id || '-'}</span>,
                    sort: sortFor('item_id'),
                    filter: filterFor('item_id', 'text'),
                },
                {
                    key: 'variant_id',
                    header: t('workGrids.modelId'),
                    priority: 'high',
                    width: 160,
                    render: (row) =>
                        row.variant_id ? <span className={styles.mono}>{row.variant_id}</span> : <span className={masterStyles.dash}>-</span>,
                    sort: sortFor('variant_id'),
                    filter: filterFor('variant_id', 'text'),
                },
                {
                    key: 'platform',
                    header: t('workGrids.platform'),
                    priority: 'high',
                    width: 120,
                    render: (row) => <PlatformBadge platform={row.platform ?? null} label={row.platform_label ?? null} />,
                    // filtered by the platform picker above the table
                    sort: sortFor('platform'),
                },
                {
                    key: 'shop',
                    header: t('workGrids.shop'),
                    priority: 'medium',
                    width: 160,
                    render: (row) => row.shop ?? <span className={masterStyles.dash}>-</span>,
                    sort: sortFor('shop'),
                },
                {
                    // the item's category / brand on the platform (from its fetched details)
                    key: 'category',
                    header: t('workGrids.listingCategory'),
                    priority: 'medium',
                    width: 200,
                    render: (row) => row.category || <span className={masterStyles.dash}>-</span>,
                    sort: sortFor('category'),
                    filter: filterFor('category', 'text'),
                },
                {
                    key: 'brand',
                    header: t('workGrids.listingBrand'),
                    priority: 'medium',
                    width: 150,
                    render: (row) => row.brand || <span className={masterStyles.dash}>-</span>,
                    sort: sortFor('brand'),
                    filter: filterFor('brand', 'text'),
                },
                {
                    // เปิดขาย = เขียว, ไม่ได้ขาย = แดง; the platform's own status word as the text
                    key: 'listing_status',
                    header: t('workGrids.listingStatus'),
                    priority: 'high',
                    width: 130,
                    sort: sortFor('listing_status'),
                    filter: filterFor('listing_status', 'option', [
                        { value: 'active', label: t('workGrids.listingActive') },
                        { value: 'inactive', label: t('workGrids.listingInactive') },
                    ]),
                    render: (row) => (
                        <ObjectStatus state={row.is_active ? 'Positive' : 'Negative'} showDefaultIcon>
                            {row.listing_status ?? (row.is_active ? 'active' : 'inactive')}
                        </ObjectStatus>
                    ),
                },
                workStatus,
                {
                    key: 'actions',
                    header: t('workGrids.actions'),
                    priority: 'always',
                    width: 170,
                    render: (row) => (
                        <PushCell
                            push={row.push}
                            job={pushJobs[row.id]}
                            canManage={can.manageListing}
                            canPush={can.push}
                            onManage={() =>
                                setManaging({
                                    id: row.id,
                                    name: row.name,
                                    seller_sku: row.seller_sku ?? null,
                                    item_id: row.item_id ?? '',
                                    platform_label: row.platform_label ?? null,
                                    shop: row.shop ?? null,
                                })
                            }
                            onPush={() => setConfirmIds([row.id])}
                        />
                    ),
                },
                ...attributes,
            ];
        }

        // "ALL": each other grid's status — sorted and filtered on the server like the grid's own
        // "CompleteOn": when the status became done — a date range filter, like "created on"
        const completedOn = (key: string, header: string, at: (row: Row) => string | null | undefined): SmartTableColumn<Row> => ({
            key,
            header,
            priority: 'low',
            width: 170,
            render: (row) => <span className={masterStyles.secondary}>{formatDateTime(at(row) ?? null)}</span>,
            sort: sortFor(key),
            filter: filterFor(key, 'date'),
        });
        const gridStatuses: SmartTableColumn<Row>[] = (current.status_grids ?? []).flatMap((g): SmartTableColumn<Row>[] => [
            {
                key: `grid_${g.id}`,
                header: t('workGrids.gridStatus', { name: g.name }),
                priority: 'medium',
                width: 170,
                render: (row) => {
                    const s = row.grid_statuses?.[g.id];
                    if (!s) return <span className={masterStyles.dash}>-</span>;
                    const hint = g.is_ecommerce ? t('workGrids.gridStatusListings') : s.manual ? t('workGrids.gridStatusManual') : undefined;
                    return (
                        <span style={{ display: 'inline-flex' }} title={hint}>
                            <Tag design={STATUS_DESIGN[s.status]} hideStateIcon>
                                {statusLabel(s.status)}
                            </Tag>
                        </span>
                    );
                },
                sort: sortFor(`grid_${g.id}`),
                filter: {
                    ...filterFor(
                        `grid_${g.id}`,
                        'option',
                        STATUSES.map((s) => ({ value: s, label: statusLabel(s) })),
                    ),
                    presence: false,
                },
            },
            completedOn(`done_${g.id}`, t('workGrids.gridCompletedOn', { name: g.name }), (row) => row.grid_completed?.[g.id]),
        ]);
        if (gridStatuses.length > 0) {
            gridStatuses.push({
                key: 'all_status',
                header: t('workGrids.allStatus'),
                priority: 'medium',
                width: 150,
                render: (row) =>
                    row.all_status ? (
                        <span style={{ display: 'inline-flex' }} title={t('workGrids.allStatusHint')}>
                            <Tag design={STATUS_DESIGN[row.all_status]} hideStateIcon>
                                {statusLabel(row.all_status)}
                            </Tag>
                        </span>
                    ) : (
                        <span className={masterStyles.dash}>-</span>
                    ),
                sort: sortFor('all_status'),
                filter: {
                    ...filterFor(
                        'all_status',
                        'option',
                        STATUSES.map((s) => ({ value: s, label: statusLabel(s) })),
                    ),
                    presence: false,
                },
            });
            gridStatuses.push(completedOn('all_done', t('workGrids.allCompletedOn'), (row) => row.all_completed_at));
        }

        return [
            image,
            sku,
            name,
            workStatus,
            {
                key: 'progress',
                header: t('workGrids.progress'),
                priority: 'medium',
                align: 'right',
                width: 90,
                render: (row) => <span className={masterStyles.secondary}>{`${row.filled}/${current.total_columns}`}</span>,
                sort: sortFor('progress'),
            },
            ...attributes,
            // who made / last edited the product, after its attribute columns
            {
                key: 'created_by',
                header: t('workGrids.createdBy'),
                priority: 'low',
                width: 140,
                render: (row) => row.created_by ?? <span className={masterStyles.dash}>-</span>,
            },
            {
                key: 'created_at',
                header: t('workGrids.createdAt'),
                priority: 'low',
                width: 180,
                render: (row) => <span className={masterStyles.secondary}>{formatDateTime(row.created_at ?? null)}</span>,
                sort: sortFor('created_at'),
                filter: filterFor('created_at', 'date'),
            },
            {
                key: 'updated_by',
                header: t('workGrids.updatedBy'),
                priority: 'low',
                width: 140,
                render: (row) => row.updated_by ?? <span className={masterStyles.dash}>-</span>,
            },
            {
                key: 'updated_at',
                header: t('workGrids.updatedAt'),
                priority: 'low',
                width: 180,
                render: (row) => <span className={masterStyles.secondary}>{formatDateTime(row.updated_at ?? null)}</span>,
            },
            // "ALL": each grid's status and CompleteOn, then the overall ones — last of all
            ...gridStatuses,
        ];
        // setStatus / statusLabel only read current and t
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [
        current,
        can.openProduct,
        can.setStatus,
        can.manageListing,
        can.push,
        t,
        shownSet,
        pushJobs,
        filters.columns,
        filters.sort,
        filters.dir,
        loadFilterOptions,
    ]);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('workGrids.title')} />
            <MasterListPage
                // the intro in a tooltip: a line less above the table
                title={
                    <span style={{ display: 'inline-flex', alignItems: 'center', gap: '0.375rem' }}>
                        {t('workGrids.title')}
                        <Icon name="hint" showTooltip accessibleName={t('workGrids.intro')} style={{ color: 'var(--sapContent_IconColor)' }} />
                    </span>
                }
                addLabel={t('workGrids.create')}
                onAdd={can.create ? () => setViewDialog('create') : undefined}
                actions={
                    can.permissions ? (
                        <Button icon="locked" disabled={pickListsLoading} onClick={() => withPickLists(() => setPermissionsOpen(true))}>
                            {t('workGrids.advancedPermissions')}
                        </Button>
                    ) : undefined
                }
                before={
                    views.length > 0 ? (
                        // the grid tabs, and the search at their end (no FilterBar header: more rows show)
                        <div className={styles.tabsBar}>
                            {/* Lark-style compact tabs: icon + name on one line, a thin bar between them */}
                            <div className={styles.tabs} role="tablist" aria-label={t('workGrids.title')}>
                                {orderedViews.map((v) => {
                                    const selected = v.id === (switchingTo ?? current?.id);
                                    const drop = dropAt?.id === v.id && dragTab !== null && dragTab !== v.id ? dropAt : null;
                                    return (
                                        <button
                                            key={v.id}
                                            type="button"
                                            role="tab"
                                            aria-selected={selected}
                                            className={[
                                                styles.tab,
                                                selected ? styles.tabSelected : '',
                                                dragTab === v.id ? styles.tabDragging : '',
                                                drop ? (drop.after ? styles.tabDropAfter : styles.tabDropBefore) : '',
                                            ]
                                                .filter(Boolean)
                                                .join(' ')}
                                            onClick={() => !selected && switchTab(v.id)}
                                            title={can.reorder ? t('workGrids.dragTab') : undefined}
                                            draggable={can.reorder || undefined}
                                            onDragStart={
                                                can.reorder
                                                    ? (e) => {
                                                          e.dataTransfer.effectAllowed = 'move';
                                                          e.dataTransfer.setData('text/plain', String(v.id));
                                                          setDragTab(v.id);
                                                      }
                                                    : undefined
                                            }
                                            onDragOver={
                                                dragTab !== null
                                                    ? (e) => {
                                                          e.preventDefault();
                                                          e.dataTransfer.dropEffect = 'move';
                                                          const box = e.currentTarget.getBoundingClientRect();
                                                          const after = e.clientX > box.left + box.width / 2;
                                                          setDropAt((now) => (now?.id === v.id && now.after === after ? now : { id: v.id, after }));
                                                      }
                                                    : undefined
                                            }
                                            onDrop={
                                                dragTab !== null
                                                    ? (e) => {
                                                          e.preventDefault();
                                                          const box = e.currentTarget.getBoundingClientRect();
                                                          dropTab(v.id, e.clientX > box.left + box.width / 2);
                                                      }
                                                    : undefined
                                            }
                                            onDragEnd={() => {
                                                setDragTab(null);
                                                setDropAt(null);
                                            }}
                                        >
                                            <Icon name={v.is_ecommerce ? 'cart' : 'table-view'} className={styles.tabIcon} />
                                            <span className={styles.tabText}>{v.name}</span>
                                        </button>
                                    );
                                })}
                            </div>
                            {current && (
                                <div className={styles.tabsSearch}>
                                    <Input
                                        type="Search"
                                        style={{ width: '100%' }}
                                        value={search}
                                        placeholder={t(current.is_ecommerce ? 'workGrids.searchListings' : 'workGrids.search')}
                                        accessibleName={t(current.is_ecommerce ? 'workGrids.searchListings' : 'workGrids.search')}
                                        icon={<Icon name="search" />}
                                        showClearIcon
                                        onInput={(e) => setSearch(e.target.value ?? '')}
                                        // Enter, or leaving the field
                                        onChange={(e) => {
                                            const next = (e.target.value ?? '').trim();
                                            if (next !== filters.search) load({ search: next || undefined, page: 1 });
                                        }}
                                    />
                                    <Button
                                        design="Transparent"
                                        icon="clear-filter"
                                        accessibleName={t('workGrids.clearAll')}
                                        tooltip={t('workGrids.clearAllHelp')}
                                        onClick={() => {
                                            setSearch('');
                                            load({
                                                search: undefined,
                                                status: 'all',
                                                platform: undefined,
                                                shop: undefined,
                                                f: undefined,
                                                sort: undefined,
                                                dir: undefined,
                                                page: 1,
                                            });
                                        }}
                                    />
                                </div>
                            )}
                        </div>
                    ) : undefined
                }
            >
                {!current || !rows ? (
                    <IllustratedMessage
                        name="NoData"
                        titleText={t('workGrids.emptyTitle')}
                        subtitleText={t(can.create ? 'workGrids.emptyCreate' : 'workGrids.emptyNone')}
                    />
                ) : (
                    <>
                        {pushOutcome && (
                            <MessageStrip
                                design={pushOutcome.error ? 'Negative' : pushOutcome.skipped.length > 0 ? 'Critical' : 'Positive'}
                                onClose={() => setPushOutcome(null)}
                                style={{ marginBottom: '0.5rem' }}
                            >
                                {pushOutcome.error ??
                                    [
                                        t('workGrids.pushQueued', { count: pushOutcome.queued }),
                                        ...pushOutcome.skipped.map((s) =>
                                            t('workGrids.pushSkippedRow', {
                                                row: rows?.data.find((r) => r.id === s.id)?.sku ?? `#${s.id}`,
                                                reasons: s.reasons.join(', '),
                                            }),
                                        ),
                                    ].join(' · ')}
                            </MessageStrip>
                        )}
                        {selected.length > MAX_PUSH && (
                            <MessageStrip design="Critical" hideCloseButton style={{ marginBottom: '0.5rem' }}>
                                {t('workGrids.pushTooMany', { max: MAX_PUSH })}
                            </MessageStrip>
                        )}
                        {columnsError && (
                            <MessageStrip design="Negative" onClose={() => setColumnsError(null)} style={{ marginBottom: '0.5rem' }}>
                                {columnsError}
                            </MessageStrip>
                        )}
                        {/* an E-Commerce grid works without fields (its rows are the bound listings) */}
                        {current.total_columns === 0 && !current.is_ecommerce && (
                            <Text style={{ display: 'block', marginBottom: '0.5rem', color: 'var(--sapCriticalTextColor)' }}>
                                {t(can.permissions ? 'workGrids.noColumnsAdvanced' : can.edit ? 'workGrids.noColumnsEdit' : 'workGrids.noColumns')}
                            </Text>
                        )}
                        {current.hidden_columns > 0 && (
                            <Text style={{ display: 'block', marginBottom: '0.5rem', color: 'var(--sapContent_LabelColor)' }}>
                                {t('workGrids.hiddenColumns', { count: current.hidden_columns })}
                            </Text>
                        )}
                        <SmartTable
                            // a tab switch keeps the page: the table starts afresh with the grid's own settings
                            key={current.id}
                            tableId={`work-grid-${current.id}`}
                            loading={switchingTo !== null ? true : undefined}
                            // the rows reach the card's bottom: no empty strip under the last one
                            stretchRows
                            title={current.name}
                            count={rows.total}
                            columns={columns}
                            rows={rows.data}
                            getRowKey={(row) => row.id}
                            selectedKeys={canPush ? selected : undefined}
                            onSelectionChange={canPush ? setSelected : undefined}
                            emptyMessage={t(current.is_ecommerce ? 'workGrids.noListings' : 'workGrids.noRows')}
                            // the pager in the footer: the toolbar keeps to one line, more rows show
                            footer={
                                <div style={{ display: 'flex', alignItems: 'center', gap: '1rem', flexWrap: 'wrap' }}>
                                    <Label>{`แสดง ${rows.data.length.toLocaleString('th-TH')} จาก ${rows.total.toLocaleString('th-TH')} รายการ`}</Label>
                                    <MasterPagination
                                        currentPage={rows.current_page}
                                        lastPage={rows.last_page}
                                        label={tGrid('pageOf', { lastPage: rows.last_page })}
                                        onPageChange={(page) => load({ page })}
                                    >
                                        <Select
                                            style={{ width: '5rem' }}
                                            value={String(filters.per_page)}
                                            accessibleName={tGrid('perPage')}
                                            onChange={(e) => load({ page: 1, per_page: Number(e.detail.selectedOption.value) })}
                                        >
                                            {[25, 50, 100].map((n) => (
                                                <Option key={n} value={String(n)}>
                                                    {n}
                                                </Option>
                                            ))}
                                        </Select>
                                    </MasterPagination>
                                </div>
                            }
                            actions={
                                <SegmentedButton
                                    accessibleName={t('workGrids.workStatus')}
                                    onSelectionChange={(e) => {
                                        const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                                        if (isFilter(v)) load({ status: v, page: 1 });
                                    }}
                                >
                                    {FILTERS.map((s) => (
                                        <SegmentedButtonItem key={s} data-value={s} selected={filters.status === s}>
                                            {`${s === 'all' ? t('workGrids.status_all') : statusLabel(s)} (${counts && !countsLoading ? counts[s].toLocaleString('th-TH') : '…'})`}
                                        </SegmentedButtonItem>
                                    ))}
                                </SegmentedButton>
                            }
                            toolbarEnd={
                                <>
                                    {current.is_ecommerce && can.createListing && (
                                        <>
                                            <Button icon="add" onClick={() => setCreateListingOpen(true)}>
                                                {t('onlineProduct.new.button')}
                                            </Button>
                                            <Button icon="document" design="Transparent" onClick={() => setDraftsOpen(true)}>
                                                {t('onlineProduct.new.draftsButton')}
                                            </Button>
                                        </>
                                    )}
                                    {canPush && (
                                        <Button
                                            icon="upload-to-cloud"
                                            design="Emphasized"
                                            disabled={selected.length === 0 || selected.length > MAX_PUSH || sending}
                                            tooltip={selected.length > MAX_PUSH ? t('workGrids.pushTooMany', { max: MAX_PUSH }) : undefined}
                                            onClick={() => setConfirmIds(selected.map(Number))}
                                        >
                                            {t('workGrids.pushSelected', { count: selected.length })}
                                        </Button>
                                    )}
                                    {current.is_ecommerce && platformCounts && (
                                        <Select
                                            style={{ width: '11rem' }}
                                            accessibleName={t('workGrids.platform')}
                                            value={filters.platform}
                                            onChange={(e) => {
                                                const v = e.detail.selectedOption.value;
                                                // a shop is on one platform: another platform starts with every shop
                                                load({ platform: v === 'all' ? undefined : v, shop: undefined, page: 1 });
                                            }}
                                        >
                                            {PLATFORM_FILTERS.map((p) => (
                                                <Option key={p} value={p}>
                                                    {`${p === 'all' ? t('workGrids.allPlatforms') : PLATFORM_NAME[p]} (${platformCounts[p].toLocaleString('th-TH')})`}
                                                </Option>
                                            ))}
                                        </Select>
                                    )}
                                    {current.is_ecommerce && shopOptions && (
                                        <Select
                                            style={{ width: '13rem' }}
                                            accessibleName={t('workGrids.shop')}
                                            value={filters.shop ? String(filters.shop) : 'all'}
                                            onChange={(e) => {
                                                const v = e.detail.selectedOption.value;
                                                load({ shop: v === 'all' ? undefined : v, page: 1 });
                                            }}
                                        >
                                            <Option value="all">
                                                {`${t('workGrids.allShops')} (${shopOptions.reduce((n, s) => n + s.count, 0).toLocaleString('th-TH')})`}
                                            </Option>
                                            {shopOptions.map((s) => (
                                                <Option key={s.id} value={String(s.id)}>
                                                    {`${filters.platform === 'all' ? `${s.platform_label} · ` : ''}${s.name} (${s.count.toLocaleString('th-TH')})`}
                                                </Option>
                                            ))}
                                        </Select>
                                    )}
                                    {columnFilterCount > 0 && (
                                        <Button
                                            icon="clear-filter"
                                            design="Attention"
                                            tooltip={t('workGrids.clearHeaderFiltersHelp')}
                                            onClick={() => load({ f: undefined, page: 1 })}
                                        >
                                            {t('workGrids.clearHeaderFilters', { count: columnFilterCount })}
                                        </Button>
                                    )}
                                    {current.columns.length > 0 && (
                                        <Button icon="filter" onClick={() => setFilterOpen(true)}>
                                            {t('workGrids.columnFilter', { shown: shownIds.length, total: current.columns.length })}
                                        </Button>
                                    )}
                                    {can.edit && (
                                        <>
                                            {/* Customize Field is in Advanced permissions; the grid's creator without it picks the fields here */}
                                            {!can.permissions && (
                                                <Button
                                                    icon="action-settings"
                                                    disabled={pickListsLoading}
                                                    onClick={() => withPickLists(() => setColumnsOpen(true))}
                                                >
                                                    {t('workGrids.customizeField')}
                                                </Button>
                                            )}
                                            <Button
                                                design="Transparent"
                                                icon="edit"
                                                tooltip={t('workGrids.rename')}
                                                accessibleName={t('workGrids.rename')}
                                                onClick={() => setViewDialog('edit')}
                                            />
                                        </>
                                    )}
                                    {can.delete && (
                                        <Button
                                            design="Transparent"
                                            icon="delete"
                                            tooltip={t('workGrids.delete')}
                                            accessibleName={t('workGrids.delete')}
                                            onClick={() => setDeleteOpen(true)}
                                        />
                                    )}
                                </>
                            }
                        />
                    </>
                )}
            </MasterListPage>

            {viewDialog && (
                <ViewDialog
                    mode={viewDialog}
                    initial={{ name: viewDialog === 'edit' && current ? current.name : '' }}
                    onClose={() => setViewDialog(null)}
                    onSave={(data, done) => {
                        const options = { preserveScroll: true, onSuccess: () => setViewDialog(null), onFinish: done };
                        if (viewDialog === 'edit' && current) router.put(`${URL}/${current.id}`, data, options);
                        else router.post(URL, { ...data, columns: [] }, options);
                    }}
                />
            )}

            {current && can.edit && !can.permissions && (
                <WorkGridColumnsDialog
                    open={columnsOpen}
                    gridId={current.id}
                    selected={current.column_ids}
                    attributeOptions={pickLists?.options ?? []}
                    attributeFamilies={pickLists?.families ?? []}
                    onClose={() => setColumnsOpen(false)}
                    onSaved={() => setColumnsError(null)}
                    onError={setColumnsError}
                />
            )}

            {current && (
                <ColumnFilterDialog
                    open={filterOpen}
                    columns={current.columns}
                    shownIds={shownIds}
                    defaultIds={defaultShown}
                    onClose={() => setFilterOpen(false)}
                    onApply={applyShown}
                />
            )}
            {can.permissions && (
                <AdvancedPermissionsDialog
                    open={permissionsOpen}
                    onClose={() => setPermissionsOpen(false)}
                    initialGridId={current?.id}
                    attributeOptions={pickLists?.options ?? []}
                    attributeFamilies={pickLists?.families ?? []}
                />
            )}

            <CreateListingDialog open={createListingOpen} onClose={() => setCreateListingOpen(false)} />
            <NewDraftsDialog open={draftsOpen} onClose={() => setDraftsOpen(false)} />
            <PushConfirm
                count={confirmIds.length}
                blockedHere={confirmIds.filter((id) => (rows?.data.find((r) => r.id === id)?.push?.reasons.length ?? 0) > 0).length}
                sending={sending}
                onConfirm={() => void sendPush()}
                onCancel={() => setConfirmIds([])}
            />
            <ListingMappingDialog
                listing={managing}
                onSaved={() => (savedInDialog.current = true)}
                onClose={() => {
                    setManaging(null);
                    // a link, category or brand saved there changes the row's fields and status
                    if (savedInDialog.current) {
                        savedInDialog.current = false;
                        reloadRows();
                    }
                }}
            />
            <FioriMessageBox
                open={deleteOpen}
                onCancel={() => setDeleteOpen(false)}
                onConfirm={() => current && router.delete(`${URL}/${current.id}`, { onFinish: () => setDeleteOpen(false) })}
                title={tGrid('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={tGrid('delete')}
                cancelLabel={tGrid('cancel')}
            >
                {t('workGrids.confirmDelete', { name: current?.name ?? '' })}
            </FioriMessageBox>
        </AppLayout>
    );
}

function CellView({ cell }: { cell?: Cell }) {
    if (!cell) return <span className={masterStyles.dash}>-</span>;
    if (cell.url) {
        return (
            <a href={cell.url} target="_blank" rel="noreferrer" style={{ display: 'inline-flex', alignItems: 'center', gap: '0.375rem' }}>
                {cell.image ? (
                    <img src={cell.url} alt="" loading="lazy" style={{ width: '2rem', height: '2rem', objectFit: 'contain' }} />
                ) : (
                    <span>{cell.url.split('/').pop()}</span>
                )}
                {(cell.count ?? 0) > 1 && <span className={masterStyles.secondary}>{`+${(cell.count ?? 1) - 1}`}</span>}
            </a>
        );
    }
    return <span title={cell.text}>{cell.text}</span>;
}

function ViewDialog({
    mode,
    initial,
    onClose,
    onSave,
}: {
    mode: 'create' | 'edit';
    initial: { name: string };
    onClose: () => void;
    onSave: (data: { name: string; is_ecommerce?: boolean }, done: () => void) => void;
}) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const [name, setName] = useState(initial.name);
    // what the rows are is set when the grid is made, not after
    const [ecommerce, setEcommerce] = useState(false);
    const [saving, setSaving] = useState(false);

    const save = () => {
        if (name.trim() === '') return;
        setSaving(true);
        onSave(mode === 'create' ? { name: name.trim(), is_ecommerce: ecommerce } : { name: name.trim() }, () => setSaving(false));
    };

    return (
        <Dialog
            open
            headerText={t(mode === 'create' ? 'workGrids.create' : 'workGrids.rename')}
            onClose={onClose}
            style={{ width: '32rem' }}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            <Button design="Emphasized" onClick={save} disabled={saving || name.trim() === ''}>
                                {t('save')}
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                {tGrid('cancel')}
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem', padding: '0.5rem 0' }}>
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                    <Label required for="work-grid-name">
                        {t('workGrids.name')}
                    </Label>
                    <Input
                        id="work-grid-name"
                        value={name}
                        maxlength={150}
                        placeholder={t('workGrids.namePlaceholder')}
                        onInput={(e) => setName(e.target.value ?? '')}
                        style={{ width: '100%' }}
                    />
                </div>
                {mode === 'create' && (
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem' }}>
                        <CheckBox text={t('workGrids.ecommerce')} checked={ecommerce} onChange={(e) => setEcommerce(e.target.checked)} />
                        <Text style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)', paddingInlineStart: '2.75rem' }}>
                            {t('workGrids.ecommerceHelp')}
                        </Text>
                    </div>
                )}
                <Text style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>{t('workGrids.createHelp')}</Text>
            </div>
        </Dialog>
    );
}
