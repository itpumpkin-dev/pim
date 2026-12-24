import { FioriMessageStrip } from '@/components/fiori-form';
import { useFioriConfirm } from '@/components/fiori-message-box';
import { type SmartTableColumnFilter } from '@/components/list-report/column-header-filter';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import { ProductAvatar } from '@/components/product-avatar';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/accept.js';
import '@ui5/webcomponents-icons/dist/action.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/detail-view.js';
import '@ui5/webcomponents-icons/dist/disconnected.js';
import '@ui5/webcomponents-icons/dist/hide.js';
import '@ui5/webcomponents-icons/dist/history.js';
import '@ui5/webcomponents-icons/dist/map-2.js';
import '@ui5/webcomponents-icons/dist/overflow.js';
import '@ui5/webcomponents-icons/dist/show.js';
import '@ui5/webcomponents-icons/dist/synchronize.js';
import {
    Bar,
    Button,
    Dialog,
    FilterGroupItem,
    Input,
    Label,
    Link,
    Menu,
    MenuItem,
    Option,
    OptionGroup,
    Select,
    Tab,
    TabContainer,
    Tag,
    Title,
} from '@ui5/webcomponents-react';
import { useEffect, useState } from 'react';

import { PlatformBadge } from './listing-sync-ui';
import { Body, Caption, HStack, TONE_TEXT } from './marketplace-ui';
import { ProductMatchingDetailDialog } from './product-matching-detail-dialog';
import { ProductMatchingLinkDialog } from './product-matching-link-dialog';
import pm from './product-matching.module.css';

type Platform = 'lazada' | 'shopee' | 'tiktok' | 'woocommerce';
type MatchTab = 'matched' | 'unmatched' | 'suggested' | 'ignored' | 'not_listed';
type SuggestionType = 'normalized' | 'trimmed' | 'prefix' | 'pack' | 'bundle' | 'barcode' | 'similar';

interface ShopOption {
    id: number;
    name: string;
    platform: Platform;
    platform_label: string;
    listing_count: number;
}

interface Totals {
    shops: number;
    listing_count: number;
    matched_count: number;
    ignored_count: number;
    last_synced_at: string | null;
    /** shops in the filter whose last sync failed */
    failed_shops: { id: number; name: string; error: string | null }[];
}

interface ProductRef {
    id: number;
    sku: string;
    name: string | null;
    /** top-level product (a variant's parent) — the row shown in the platform's Product Mapping table */
    mapping_product?: { id: number; sku: string };
}

interface SuggestionItem {
    product_id: number;
    sku: string;
    name: string | null;
    quantity: number;
}

interface Suggestion {
    type: SuggestionType;
    confidence: 'high' | 'medium' | 'low';
    items: SuggestionItem[];
    pack_quantity: number | null;
    reason: string;
    /** score-based ('similar') suggestions only */
    score?: number;
    reasons?: string[];
}

interface ListingRow {
    id: number;
    shop_id: number;
    shop_name: string | null;
    platform: Platform;
    platform_label: string;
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
    match_method: 'auto_sku' | 'manual' | 'suggested' | 'bundle' | 'pushed' | null;
    matched_at: string | null;
    pack_quantity: number | null;
    /** the listing's category on the platform (matched tab, from the cached item detail) */
    listing_category_id?: number | null;
    product: ProductRef | null;
    components: SuggestionItem[];
    sku_drift: boolean;
    suggestions: Suggestion[];
    ignored_at: string | null;
    ignored_by: string | null;
    ignore_reason: string | null;
}

interface NotListedRow {
    id: number;
    sku: string;
    name: string | null;
}

interface Paginated<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Filters extends ServerTableFilters {
    /** '' = every platform */
    platform: Platform | '';
    /** null = every shop (of the platform) */
    shop_id: number | null;
    tab: MatchTab;
    search: string;
    active_only: boolean;
    min_score: number;
    per_page: number;
    /** listings picked on Marketplace Product Master — only these are shown */
    ids?: number[];
}

interface Props {
    shops: ShopOption[];
    platforms: { value: Platform; label: string }[];
    totals: Totals;
    filters: Filters;
    summary: Record<MatchTab, number>;
    rows: Paginated<ListingRow | NotListedRow> | null;
}

const PAGE_URL = '/catalog/marketplace/product-matching';
const SYNC_URL = '/catalog/marketplace/listing-sync';
const TABS: MatchTab[] = ['matched', 'unmatched', 'suggested', 'ignored', 'not_listed'];
const TAB_LABEL: Record<MatchTab, string> = {
    matched: 'ผูกแล้ว',
    unmatched: 'ยังไม่มีคู่',
    suggested: 'มีคำแนะนำ',
    ignored: 'ซ่อนไว้',
    not_listed: 'PIM ที่ยังไม่ลงขาย',
};
const MATCH_METHOD_LABEL: Record<NonNullable<ListingRow['match_method']>, string> = {
    auto_sku: 'Auto (SKU)',
    manual: 'Manual',
    suggested: 'ยืนยันคำแนะนำ',
    bundle: 'Manual',
    pushed: 'Pushed',
};
const MIN_SCORES = [0, 50, 60, 70, 80];
const CONFIDENCE_LABEL: Record<Suggestion['confidence'], string> = { high: 'มั่นใจสูง', medium: 'ปานกลาง', low: 'ต่ำ' };

const formatDateTime = (value: string | null) => (value ? new Date(value).toLocaleString('th-TH', { dateStyle: 'medium', timeStyle: 'short' }) : '—');
const formatNumber = (value: number) => value.toLocaleString('th-TH');

const suggestionTag = (s: Suggestion) => {
    if (s.type === 'bundle') return 'ชุดรวม';
    if (s.type === 'barcode') return 'บาร์โค้ด';
    if (s.type === 'similar') return 'ชื่อ/แบรนด์ใกล้เคียง';
    if (s.type === 'pack' && s.pack_quantity && s.pack_quantity > 1) return `แพ็ก ×${s.pack_quantity}`;
    return 'SKU ใกล้เคียง';
};

/**
 * "จับคู่สินค้า (Product Matching)": the listings of every shop and platform in one
 * table (platform / shop columns and filters) — which marketplace listings are
 * linked to PIM (auto by exact SKU, by hand, from a confirmed suggestion, as
 * a pack ×N or as a bundle), which aren't (with suggestions), which were
 * hidden, and which PIM products aren't listed on those shops. Syncing and its
 * history have their own pages (listing-sync.tsx / listing-sync-history.tsx). Data comes from
 * marketplace_listings — see ProductMatchingController /
 * ProductMatchingActionsController / ListingMatchSuggester. Every action here
 * only changes PIM's own link table, never the marketplace.
 */
export default function ProductMatching({ shops, platforms, totals, filters, summary, rows }: Props) {
    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canEditProducts = permissions.includes('products.edit_products');
    const canMatch = permissions.includes('products.edit_products');

    const [busyId, setBusyId] = useState<number | null>(null);
    const [selected, setSelected] = useState<string[]>([]);
    const [bulkBusy, setBulkBusy] = useState(false);
    const [linkTarget, setLinkTarget] = useState<ListingRow | null>(null);
    const [detailTarget, setDetailTarget] = useState<ListingRow | null>(null);
    const [ignoreTarget, setIgnoreTarget] = useState<ListingRow | null>(null);
    const [ignoreReason, setIgnoreReason] = useState('');
    const { confirm, confirmElement } = useFioriConfirm();

    const shopOptions = filters.platform ? shops.filter((s) => s.platform === filters.platform) : shops;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Catalog', href: '#' },
        { title: 'Master', href: '#' },
        { title: 'Marketplace', href: '/catalog/marketplace' },
        { title: 'จับคู่สินค้า', href: PAGE_URL },
    ];

    // selection only makes sense within one tab/page of one filter
    useEffect(() => {
        setSelected([]);
    }, [filters.platform, filters.shop_id, filters.tab, rows?.current_page]);

    // search, the column header filters and sort; the FilterBar filters, tab, page size and picked ids ride along
    const barParams = (next: Filters) => ({
        platform: next.platform || undefined,
        shop_id: next.shop_id ?? undefined,
        tab: next.tab,
        active_only: next.active_only ? 1 : 0,
        min_score: next.min_score || undefined,
        per_page: next.per_page,
        ids: next.ids && next.ids.length > 0 ? next.ids.join(',') : undefined,
    });
    const table = useServerTable(PAGE_URL, filters, barParams(filters));

    const visit = (overrides: Partial<Omit<Filters, keyof ServerTableFilters | 'search'>> & { page?: number }) => {
        if (overrides.page && Object.keys(overrides).length === 1) {
            table.goToPage(overrides.page);
            return;
        }
        const next = { ...filters, ...overrides };
        // another tab has other columns: its header filters and sort start over
        const tabChanged = next.tab !== filters.tab;
        table.reload({ ...barParams(next), ...(tabChanged ? { f: undefined, sort: undefined, dir: undefined } : {}) });
    };

    const sortHeader = (field: string, filter: SmartTableColumnFilter['type'] | null = 'text', options?: SmartTableColumnFilter['options']) => ({
        sort: table.sortFor(field),
        filter: filter ? table.filterFor(field, filter, options) : undefined,
    });

    const postAction = (row: ListingRow, action: string, data: Record<string, unknown> = {}, onSuccess?: () => void) => {
        setBusyId(row.id);
        router.post(`${PAGE_URL}/listings/${row.id}/${action}`, data as Record<string, string>, {
            preserveScroll: true,
            onSuccess: () => onSuccess?.(),
            onFinish: () => setBusyId(null),
        });
    };

    /** accept one of the row's suggestions (score-based ones by product, stale-checked server-side) */
    const accept = (row: ListingRow, index = 0) => {
        const s = row.suggestions[index];
        if (!s) return;
        postAction(row, 'accept', s.type === 'similar' ? { index, type: s.type, product_id: s.items[0].product_id } : { index, type: s.type });
    };

    const unlink = async (row: ListingRow) => {
        const ok = await confirm({
            title: 'ยกเลิกการผูก?',
            message: `ยกเลิกการผูก ${row.seller_sku ?? 'Item ' + row.item_id} กับสินค้าใน PIM\nการซิงค์ครั้งถัดไปอาจจับคู่อัตโนมัติอีกถ้า SKU ตรงกับ PIM — ถ้าไม่ต้องการให้จับคู่อีก ให้ "ซ่อน" หลังยกเลิก`,
            confirmLabel: 'ยกเลิกการผูก',
            destructive: true,
        });
        if (ok) postAction(row, 'unlink');
    };

    const submitIgnore = () => {
        if (!ignoreTarget) return;
        postAction(ignoreTarget, 'ignore', { reason: ignoreReason.trim() || null }, () => setIgnoreTarget(null));
    };

    const bulkAccept = () => {
        if (selected.length === 0) return;
        setBulkBusy(true);
        router.post(
            PAGE_URL + '/bulk-accept',
            { listing_ids: selected.map(Number) },
            { preserveScroll: true, onSuccess: () => setSelected([]), onFinish: () => setBulkBusy(false) },
        );
    };

    const matchedPct = totals.listing_count > 0 ? Math.round((totals.matched_count / totals.listing_count) * 1000) / 10 : 0;

    const kpis: { label: string; value: string; small?: boolean; tone?: keyof typeof TONE_TEXT }[] = [
        { label: 'Listing ทั้งหมด', value: formatNumber(totals.listing_count) },
        { label: 'ผูกแล้ว', value: `${matchedPct}%`, tone: matchedPct >= 90 ? 'success' : matchedPct > 0 ? 'warning' : undefined },
        {
            label: 'ยังไม่มีคู่',
            value: formatNumber(Math.max(0, totals.listing_count - totals.matched_count - totals.ignored_count)),
            tone: 'warning',
        },
        { label: 'PIM ที่ยังไม่ลงขาย', value: formatNumber(summary.not_listed) },
        { label: 'ซิงค์ล่าสุด', value: formatDateTime(totals.last_synced_at), small: true },
    ];

    const listingCell = (row: ListingRow) => (
        <HStack gap="0.75rem" align="flex-start">
            <ProductAvatar src={row.image_url} />
            <div className={pm.cellStack}>
                <Body style={{ fontWeight: 600 }}>
                    <span className={pm.clamp}>{row.name || row.seller_sku || '—'}</span>
                </Body>
                <Caption mono>{row.seller_sku ?? '(ไม่มี SKU)'}</Caption>
                <Caption mono>
                    Item {row.item_id}
                    {row.variant_id ? ` · Var ${row.variant_id}` : ''}
                </Caption>
            </div>
        </HStack>
    );

    const productLink = (product: ProductRef, suffix?: string) => (
        <div className={pm.cellStack}>
            <HStack gap="0.375rem">
                {canEditProducts ? (
                    <Link
                        href={`/catalog/products/${product.id}/edit`}
                        className={pm.link}
                        onClick={(e) => {
                            e.preventDefault();
                            router.visit(`/catalog/products/${product.id}/edit`);
                        }}
                    >
                        {product.sku}
                    </Link>
                ) : (
                    <Body style={{ fontWeight: 600 }}>{product.sku}</Body>
                )}
                {suffix && <Body style={{ fontWeight: 600 }}>{suffix}</Body>}
            </HStack>
            {product.name && product.name !== product.sku && <Caption>{product.name}</Caption>}
        </div>
    );

    const linkedCell = (row: ListingRow) => {
        if (row.components.length > 0) {
            return (
                <div className={pm.cellStack}>
                    <Tag design="Set2" colorScheme="6" hideStateIcon>
                        ชุดรวม {row.components.length} รายการ
                    </Tag>
                    {row.components.map((c) => (
                        <div key={c.product_id}>{productLink({ id: c.product_id, sku: c.sku, name: c.name }, `×${c.quantity}`)}</div>
                    ))}
                </div>
            );
        }
        if (!row.product) return <Body>—</Body>;
        return productLink(row.product, row.pack_quantity && row.pack_quantity > 1 ? `แพ็ก ×${row.pack_quantity}` : undefined);
    };

    /** score-based: up to 3 candidates, each with score + reasons and its own "ผูก" */
    const scoreSuggestionCell = (row: ListingRow) => (
        <div className={pm.cellStack}>
            <HStack gap="0.25rem" wrap>
                <Tag design="Information" hideStateIcon>
                    ชื่อ/แบรนด์ใกล้เคียง
                </Tag>
                <Tag design="Neutral" hideStateIcon title="คำแนะนำจากคะแนนความคล้าย — ตรวจสอบก่อนยืนยันทุกครั้ง (ไม่รวมในการยืนยันหลายรายการ)">
                    {CONFIDENCE_LABEL.low}
                </Tag>
            </HStack>
            <div className={pm.scoreList}>
                {row.suggestions.map((s, index) => {
                    const item = s.items[0];
                    const score = s.score ?? 0;
                    return (
                        <div key={item.product_id} className={pm.scoreItem}>
                            <span
                                className={pm.scoreBadge}
                                title="คะแนน 0–100"
                                style={{ color: score >= 80 ? TONE_TEXT.success : score >= 60 ? TONE_TEXT.warning : TONE_TEXT.neutral }}
                            >
                                {score}
                            </span>
                            <div className={pm.cellStack} style={{ flex: 1 }}>
                                <Body style={{ fontWeight: 600, fontFamily: 'monospace' }}>{item.sku}</Body>
                                {item.name && <Caption>{item.name}</Caption>}
                                {s.reasons && s.reasons.length > 0 && <Caption>{s.reasons.join(' · ')}</Caption>}
                            </div>
                            {canMatch && index > 0 && (
                                <Button
                                    design="Transparent"
                                    icon="accept"
                                    tooltip={`ผูกกับ ${item.sku}`}
                                    accessibleName={`ผูกกับ ${item.sku}`}
                                    disabled={busyId === row.id}
                                    onClick={() => accept(row, index)}
                                />
                            )}
                        </div>
                    );
                })}
            </div>
        </div>
    );

    const suggestionCell = (row: ListingRow) => {
        const top = row.suggestions[0];
        if (!top) return <Caption>— ไม่มีคำแนะนำ —</Caption>;
        if (top.type === 'similar') return scoreSuggestionCell(row);
        return (
            <div className={pm.cellStack} title={top.reason}>
                <HStack gap="0.25rem" wrap>
                    <Tag design={top.type === 'bundle' ? 'Set2' : 'Information'} colorScheme={top.type === 'bundle' ? '6' : undefined} hideStateIcon>
                        {suggestionTag(top)}
                    </Tag>
                    <Tag design={top.confidence === 'high' ? 'Positive' : top.confidence === 'medium' ? 'Critical' : 'Neutral'} hideStateIcon>
                        {CONFIDENCE_LABEL[top.confidence]}
                    </Tag>
                </HStack>
                <Body style={{ fontWeight: 600, fontFamily: 'monospace' }}>
                    {top.items.map((i) => (i.quantity > 1 ? `${i.sku} ×${i.quantity}` : i.sku)).join(' + ')}
                </Body>
                {top.items.length === 1 && top.items[0].name && <Caption>{top.items[0].name}</Caption>}
                <Caption>{top.reason}</Caption>
                {row.suggestions.length > 1 && <Caption>+ อีก {row.suggestions.length - 1} คำแนะนำ (ดูใน &quot;ผูกเอง&quot;)</Caption>}
            </div>
        );
    };

    // ---- Grid View (AnalyticalTable): one fixed row height, so each cell is a compact
    // version of its Responsive Table cell — one line per fact, ellipsis, the rest in the tooltip
    const listingGridCell = (row: ListingRow) => {
        const name = row.name || row.seller_sku || '—';
        const ids = `Item ${row.item_id}${row.variant_id ? ` · Var ${row.variant_id}` : ''}`;
        return (
            <div className={pm.gridRow} title={`${name}\n${row.seller_sku ?? '(ไม่มี SKU)'} · ${ids}`}>
                <ProductAvatar src={row.image_url} />
                <div className={pm.gridStack}>
                    <span className={pm.gridLine} style={{ fontWeight: 600 }}>
                        {name}
                    </span>
                    <span className={`${pm.gridLine} ${pm.gridCaption}`} style={{ fontFamily: 'monospace' }}>
                        {row.seller_sku ?? '(ไม่มี SKU)'} · {ids}
                    </span>
                </div>
            </div>
        );
    };

    const suggestionGridCell = (row: ListingRow) => {
        const top = row.suggestions[0];
        if (!top) return <Caption>— ไม่มีคำแนะนำ —</Caption>;
        const similar = top.type === 'similar';
        const skus = similar ? top.items[0].sku : top.items.map((i) => (i.quantity > 1 ? `${i.sku} ×${i.quantity}` : i.sku)).join(' + ');
        const name = top.items.length === 1 ? top.items[0].name : null;
        const score = top.score ?? 0;
        const more = row.suggestions.length - 1;
        const tooltip = similar
            ? row.suggestions.map((s) => `${s.score ?? 0} · ${s.items[0].sku}${s.items[0].name ? ` ${s.items[0].name}` : ''}`).join('\n')
            : [top.reason, more > 0 ? `+ อีก ${more} คำแนะนำ (ดูใน "ผูกเอง")` : ''].filter(Boolean).join('\n');
        return (
            <div className={pm.gridStack} title={tooltip}>
                <div className={pm.gridRow} style={{ gap: '0.25rem' }}>
                    <Tag
                        design={top.type === 'bundle' ? 'Set2' : 'Information'}
                        colorScheme={top.type === 'bundle' ? '6' : undefined}
                        hideStateIcon
                        style={{ flexShrink: 0 }}
                    >
                        {similar ? 'ชื่อ/แบรนด์ใกล้เคียง' : suggestionTag(top)}
                    </Tag>
                    <Tag
                        design={similar ? 'Neutral' : top.confidence === 'high' ? 'Positive' : top.confidence === 'medium' ? 'Critical' : 'Neutral'}
                        hideStateIcon
                        style={{ flexShrink: 0 }}
                    >
                        {CONFIDENCE_LABEL[similar ? 'low' : top.confidence]}
                    </Tag>
                    {more > 0 && <span className={pm.gridCaption}>+{more}</span>}
                </div>
                <span className={pm.gridLine}>
                    {similar && (
                        <span
                            className={pm.scoreBadge}
                            style={{
                                display: 'inline-block',
                                marginRight: '0.375rem',
                                color: score >= 80 ? TONE_TEXT.success : score >= 60 ? TONE_TEXT.warning : TONE_TEXT.neutral,
                            }}
                        >
                            {score}
                        </span>
                    )}
                    <span style={{ fontWeight: 600, fontFamily: 'monospace' }}>{skus}</span>
                    {name && <span className={pm.gridCaption}> · {name}</span>}
                </span>
            </div>
        );
    };

    const linkedGridCell = (row: ListingRow) => {
        if (row.components.length > 0) {
            const list = row.components.map((c) => `${c.sku} ×${c.quantity}`).join(' + ');
            return (
                <div className={pm.gridStack} title={row.components.map((c) => `${c.sku} ×${c.quantity}${c.name ? ` ${c.name}` : ''}`).join('\n')}>
                    <div className={pm.gridRow}>
                        <Tag design="Set2" colorScheme="6" hideStateIcon>
                            ชุดรวม {row.components.length} รายการ
                        </Tag>
                    </div>
                    <span className={pm.gridLine} style={{ fontFamily: 'monospace' }}>
                        {list}
                    </span>
                </div>
            );
        }
        if (!row.product) return <Body>—</Body>;
        const product = row.product;
        return (
            <div className={pm.gridStack} title={product.name ?? undefined}>
                <span className={pm.gridLine}>
                    {canEditProducts ? (
                        <Link
                            href={`/catalog/products/${product.id}/edit`}
                            className={pm.link}
                            onClick={(e) => {
                                e.preventDefault();
                                router.visit(`/catalog/products/${product.id}/edit`);
                            }}
                        >
                            {product.sku}
                        </Link>
                    ) : (
                        <span style={{ fontWeight: 600 }}>{product.sku}</span>
                    )}
                    {row.pack_quantity && row.pack_quantity > 1 ? <span style={{ fontWeight: 600 }}> แพ็ก ×{row.pack_quantity}</span> : null}
                </span>
                {product.name && product.name !== product.sku && <span className={`${pm.gridLine} ${pm.gridCaption}`}>{product.name}</span>}
            </div>
        );
    };

    const textGridCell = (text: string | null | undefined) => (
        <span className={pm.gridClamp} title={text ?? undefined}>
            {text || '—'}
        </span>
    );

    const statusCell = (row: ListingRow) => (
        <Body style={{ color: row.is_active ? TONE_TEXT.success : TONE_TEXT.neutral, fontWeight: 600 }}>{row.status ?? '—'}</Body>
    );

    const openCell = (row: ListingRow) => (
        <div className={pm.actions} style={{ flexWrap: 'nowrap' }}>
            <Button
                design="Transparent"
                icon="detail-view"
                tooltip="รายละเอียดสินค้าบนแพลตฟอร์ม"
                accessibleName={`รายละเอียด ${row.seller_sku ?? 'Item ' + row.item_id}`}
                onClick={() => setDetailTarget(row)}
            />
            {row.url && (
                <Button
                    design="Transparent"
                    icon="action"
                    tooltip={`เปิดบน ${row.platform_label}`}
                    accessibleName={`Open on ${row.platform_label}`}
                    onClick={() => window.open(row.url ?? undefined, '_blank', 'noopener,noreferrer')}
                />
            )}
        </div>
    );

    const unmatchedActions = (row: ListingRow) =>
        canMatch ? (
            <div className={pm.actions}>
                {row.suggestions[0] && (
                    <Button
                        design="Emphasized"
                        icon="accept"
                        disabled={busyId === row.id}
                        loading={busyId === row.id}
                        loadingDelay={0}
                        tooltip={row.suggestions[0].type === 'similar' ? `ผูกกับคำแนะนำอันดับ 1 (${row.suggestions[0].items[0].sku})` : undefined}
                        onClick={() => accept(row)}
                    >
                        ยืนยัน
                    </Button>
                )}
                <Button design="Default" icon="chain-link" disabled={busyId === row.id} onClick={() => setLinkTarget(row)}>
                    ผูกเอง
                </Button>
                <Button
                    design="Transparent"
                    icon="hide"
                    disabled={busyId === row.id}
                    onClick={() => {
                        setIgnoreReason('');
                        setIgnoreTarget(row);
                    }}
                >
                    ซ่อน
                </Button>
            </div>
        ) : null;

    // ไปหน้า "สินค้า (Product Mapping)" ของ platform นี้ แล้วเปิดสินค้าที่ผูกไว้ทันที
    // (ดู deep link ?open= ใน lazada/shopee/tiktok/woocommerce-products.tsx) —
    // เฉพาะการผูกแบบสินค้าเดียว (bundle มีหลายสินค้า เลยไม่มีปุ่มนี้)
    const mappingButton = (row: ListingRow) => {
        const target = row.product?.mapping_product;
        if (!target) return null;
        const url = `/catalog/marketplace/${row.platform}/products?search=${encodeURIComponent(target.sku)}&open=${target.id}${row.listing_category_id ? `&category=${row.listing_category_id}` : ''}`;

        return (
            <Button
                design="Transparent"
                icon="map-2"
                tooltip={`ไปหน้าแมพสินค้า (Product Mapping) บน ${row.platform_label}`}
                accessibleName="ไปหน้าแมพสินค้า"
                onClick={() => router.visit(url)}
            />
        );
    };

    // แท็บ "ผูกแล้ว": ปุ่มทั้งหมดรวมไว้ท้ายแถว — ไปหน้าแมพ + รายละเอียด/เปิดบน platform
    // เป็นไอคอน ส่วน "เปลี่ยน"/"ยกเลิกการผูก" ย้ายเข้าเมนู "เพิ่มเติม" (⋯) ด้านท้าย
    const [rowMenu, setRowMenu] = useState<{ row: ListingRow; opener: HTMLElement } | null>(null);

    const matchedRowActions = (row: ListingRow) => (
        <div className={pm.actions} style={{ flexWrap: 'nowrap' }}>
            {mappingButton(row)}
            {openCell(row)}
            {canMatch && (
                <Button
                    design="Transparent"
                    icon="overflow"
                    tooltip="เพิ่มเติม"
                    accessibleName="เพิ่มเติม"
                    disabled={busyId === row.id}
                    loading={busyId === row.id}
                    loadingDelay={0}
                    onClick={(e) => setRowMenu({ row, opener: e.currentTarget as HTMLElement })}
                />
            )}
        </div>
    );

    const ignoredActions = (row: ListingRow) =>
        canMatch ? (
            <div className={pm.actions}>
                <Button
                    design="Default"
                    icon="show"
                    disabled={busyId === row.id}
                    loading={busyId === row.id}
                    loadingDelay={0}
                    onClick={() => postAction(row, 'unignore')}
                >
                    เลิกซ่อน
                </Button>
            </div>
        ) : null;

    const shopColumns: SmartTableColumn<ListingRow>[] = [
        {
            key: 'platform',
            header: 'แพลตฟอร์ม',
            filter: { ...table.filterFor('platform', 'option', platforms), presence: false },
            priority: 'medium',
            minWidth: 110,
            render: (row) => <PlatformBadge platform={row.platform} label={row.platform_label} />,
        },
        {
            key: 'shop',
            header: 'ร้าน',
            ...sortHeader(
                'shop',
                'option',
                shops.map((shop) => ({ value: String(shop.id), label: `${shop.name} (${shop.platform_label})` })),
            ),
            priority: 'high',
            minWidth: 150,
            render: (row) => <Body>{row.shop_name ?? '—'}</Body>,
            renderGrid: (row) => textGridCell(row.shop_name),
        },
    ];

    const listingColumn: SmartTableColumn<ListingRow> = {
        key: 'listing',
        header: 'Listing',
        ...sortHeader('listing'),
        priority: 'always',
        minWidth: 280,
        render: listingCell,
        renderGrid: listingGridCell,
    };

    const commonListingColumns: SmartTableColumn<ListingRow>[] = [
        { key: 'status', header: 'สถานะ', ...sortHeader('status'), priority: 'low', minWidth: 110, render: statusCell },
        {
            key: 'price',
            header: 'ราคา',
            ...sortHeader('price'),
            priority: 'low',
            align: 'right',
            minWidth: 90,
            render: (row) => <Body>{row.price ?? '—'}</Body>,
        },
        {
            key: 'quantity',
            header: 'คงเหลือ',
            ...sortHeader('quantity'),
            priority: 'low',
            align: 'right',
            minWidth: 80,
            render: (row) => <Body>{row.quantity ?? '—'}</Body>,
        },
        { key: 'open', header: '', popinText: 'รายละเอียด', priority: 'always', align: 'right', minWidth: 96, render: openCell },
    ];

    const matchedColumns: SmartTableColumn<ListingRow>[] = [
        ...shopColumns,
        listingColumn,
        {
            key: 'product',
            header: 'สินค้าใน PIM',
            ...sortHeader('product'),
            priority: 'high',
            minWidth: 220,
            render: linkedCell,
            renderGrid: linkedGridCell,
        },
        {
            key: 'match',
            header: 'วิธีจับคู่',
            ...sortHeader(
                'match',
                'option',
                Object.entries(MATCH_METHOD_LABEL).map(([value, label]) => ({ value, label })),
            ),
            priority: 'medium',
            minWidth: 130,
            render: (row) => (
                <HStack gap="0.25rem" wrap>
                    {row.match_method && (
                        <Tag design={row.match_method === 'auto_sku' ? 'Information' : 'Positive'} hideStateIcon>
                            {MATCH_METHOD_LABEL[row.match_method]}
                        </Tag>
                    )}
                    {row.sku_drift && (
                        <Tag design="Critical" title="SKU บนแพลตฟอร์มไม่ตรงกับ SKU ใน PIM">
                            SKU ไม่ตรง
                        </Tag>
                    )}
                </HStack>
            ),
        },
        ...commonListingColumns.filter((col) => col.key !== 'open'),
        { key: 'actions', header: '', popinText: 'จัดการ', priority: 'always', align: 'right', minWidth: 176, render: matchedRowActions },
    ];

    const unmatchedColumns: SmartTableColumn<ListingRow>[] = [
        ...shopColumns,
        listingColumn,
        { key: 'suggestion', header: 'คำแนะนำ', priority: 'high', minWidth: 300, render: suggestionCell, renderGrid: suggestionGridCell },
        { key: 'actions', header: '', popinText: 'จัดการ', priority: 'high', minWidth: 240, render: unmatchedActions },
        ...commonListingColumns,
    ];

    const ignoredColumns: SmartTableColumn<ListingRow>[] = [
        ...shopColumns,
        listingColumn,
        {
            key: 'reason',
            header: 'เหตุผลที่ซ่อน',
            ...sortHeader('reason'),
            priority: 'high',
            minWidth: 200,
            render: (row) => (
                <div className={pm.cellStack}>
                    <Body>{row.ignore_reason || '—'}</Body>
                    <Caption>
                        {row.ignored_by ?? 'ไม่ทราบผู้ใช้'} · {formatDateTime(row.ignored_at)}
                    </Caption>
                </div>
            ),
            renderGrid: (row) => (
                <div className={pm.gridStack} title={row.ignore_reason ?? undefined}>
                    <span className={pm.gridLine}>{row.ignore_reason || '—'}</span>
                    <span className={`${pm.gridLine} ${pm.gridCaption}`}>
                        {row.ignored_by ?? 'ไม่ทราบผู้ใช้'} · {formatDateTime(row.ignored_at)}
                    </span>
                </div>
            ),
        },
        { key: 'actions', header: '', popinText: 'จัดการ', priority: 'high', minWidth: 120, render: ignoredActions },
        ...commonListingColumns,
    ];

    const notListedColumns: SmartTableColumn<NotListedRow>[] = [
        {
            key: 'sku',
            header: 'SKU (PIM)',
            ...sortHeader('sku'),
            priority: 'always',
            minWidth: 160,
            render: (row) => productLink({ id: row.id, sku: row.sku, name: null }),
        },
        {
            key: 'name',
            header: 'ชื่อสินค้า',
            ...sortHeader('name'),
            priority: 'high',
            minWidth: 260,
            render: (row) => <Body>{row.name ?? '—'}</Body>,
            renderGrid: (row) => textGridCell(row.name),
        },
    ];

    const listingColumns = filters.tab === 'matched' ? matchedColumns : filters.tab === 'ignored' ? ignoredColumns : unmatchedColumns;
    const selectable = canMatch && (filters.tab === 'unmatched' || filters.tab === 'suggested');

    const currentPage = rows?.current_page ?? 1;
    const lastPage = rows?.last_page ?? 1;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="จับคู่สินค้า (Product Matching)" />
            <ListReportPage
                title="จับคู่สินค้า (Product Matching)"
                description="Listing จริงของทุกร้านทุกแพลตฟอร์ม เทียบกับสินค้าใน PIM — จับคู่อัตโนมัติด้วย SKU ที่ตรงกัน พร้อมคำแนะนำสำหรับแพ็ก / ชุดรวม / SKU ใกล้เคียง (แก้เฉพาะข้อมูลใน PIM ไม่แก้อะไรบนร้าน)"
                actions={
                    <>
                        <Button design="Transparent" icon="history" onClick={() => router.visit(`${SYNC_URL}/history`)}>
                            ประวัติการซิงค์
                        </Button>
                        <Button design="Transparent" icon="synchronize" onClick={() => router.visit(SYNC_URL)}>
                            ซิงค์สินค้า
                        </Button>
                    </>
                }
                filterBar={
                    shops.length > 0 && (
                        <SearchFilterBar
                            id="product-matching"
                            search={table.search}
                            onSearchChange={table.setSearch}
                            searchPlaceholder={filters.tab === 'not_listed' ? 'ค้นหา SKU หรือชื่อสินค้า...' : 'ค้นหา SKU, ชื่อ หรือ Item ID...'}
                            activeCount={
                                (filters.platform ? 1 : 0) + (filters.shop_id ? 1 : 0) + (filters.active_only ? 1 : 0) + (filters.min_score ? 1 : 0)
                            }
                            variantValue={{
                                platform: filters.platform,
                                shop_id: filters.shop_id ?? null,
                                active_only: filters.active_only,
                                min_score: filters.min_score ?? 0,
                            }}
                            variantStandard={{ platform: '', shop_id: null, active_only: false, min_score: 0 }}
                            onApplyVariant={(v) =>
                                visit({
                                    platform: typeof v.platform === 'string' ? (v.platform as Platform | '') : '',
                                    shop_id: typeof v.shop_id === 'number' ? v.shop_id : null,
                                    active_only: Boolean(v.active_only),
                                    min_score: typeof v.min_score === 'number' ? v.min_score : 0,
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
                                                // a shop of another platform no longer applies
                                                const keepShop = shops.some(
                                                    (s) => s.id === filters.shop_id && (!platform || s.platform === platform),
                                                );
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
                                            accessibleName="ร้าน"
                                            onChange={(e) => {
                                                const v = Number(e.detail.selectedOption.value);
                                                visit({ shop_id: v || null, page: 1 });
                                            }}
                                        >
                                            <Option value="">ทุกร้าน</Option>
                                            {platforms
                                                .filter((p) => !filters.platform || p.value === filters.platform)
                                                .map((p) => (
                                                    <OptionGroup key={p.value} headerText={p.label}>
                                                        {shopOptions
                                                            .filter((s) => s.platform === p.value)
                                                            .map((s) => (
                                                                <Option
                                                                    key={s.id}
                                                                    value={String(s.id)}
                                                                    additionalText={s.listing_count ? formatNumber(s.listing_count) : 'ยังไม่ซิงค์'}
                                                                >
                                                                    {s.name}
                                                                </Option>
                                                            ))}
                                                    </OptionGroup>
                                                ))}
                                        </Select>
                                    </FilterGroupItem>
                                    <FilterGroupItem filterKey="active_only" label="สถานะบนร้าน" active={filters.active_only}>
                                        <Select
                                            accessibleName="สถานะบนร้าน"
                                            disabled={filters.tab === 'not_listed'}
                                            value={filters.active_only ? '1' : '0'}
                                            onChange={(e) => visit({ active_only: e.detail.selectedOption.value === '1', page: 1 })}
                                        >
                                            <Option value="0">ทั้งหมด</Option>
                                            <Option value="1">เฉพาะที่เปิดขาย</Option>
                                        </Select>
                                    </FilterGroupItem>
                                    <FilterGroupItem filterKey="min_score" label="คะแนนคำแนะนำขั้นต่ำ" active={Boolean(filters.min_score)}>
                                        <Select
                                            accessibleName="เฉพาะคำแนะนำจากชื่อ/แบรนด์ที่คะแนนอย่างน้อย"
                                            disabled={filters.tab !== 'unmatched' && filters.tab !== 'suggested'}
                                            value={String(filters.min_score ?? 0)}
                                            onChange={(e) => visit({ min_score: Number(e.detail.selectedOption.value) || 0, page: 1 })}
                                        >
                                            {MIN_SCORES.map((n) => (
                                                <Option key={n} value={String(n)}>
                                                    {n === 0 ? 'ทั้งหมด' : `≥ ${n}`}
                                                </Option>
                                            ))}
                                        </Select>
                                    </FilterGroupItem>
                                </>
                            }
                        />
                    )
                }
            >
                {shops.length === 0 ? (
                    <FioriMessageStrip severity="information">ไม่มีร้านที่คุณมีสิทธิ์เข้าถึง</FioriMessageStrip>
                ) : (
                    <>
                        {filters.ids && filters.ids.length > 0 && (
                            <FioriMessageStrip severity="information">
                                แสดงเฉพาะ {formatNumber(filters.ids.length)} รายการที่เลือกมาจาก Marketplace Product Master{' '}
                                <Link onClick={() => visit({ ids: [] })}>แสดงทั้งหมด</Link>
                            </FioriMessageStrip>
                        )}
                        {totals.failed_shops.length > 0 && (
                            <FioriMessageStrip severity="error">
                                ซิงค์ล่าสุดล้มเหลว: {totals.failed_shops.map((f) => (f.error ? `${f.name} (${f.error})` : f.name)).join(', ')}{' '}
                                <Link onClick={() => router.visit(SYNC_URL)}>ไปหน้าซิงค์สินค้า</Link>
                            </FioriMessageStrip>
                        )}
                        {totals.listing_count === 0 && (
                            <FioriMessageStrip severity="information">
                                {totals.shops === 1 ? 'ร้านนี้' : 'ร้านที่เลือก'}ยังไม่มีข้อมูล listing — ซิงค์เพื่อดึงข้อมูลจากแพลตฟอร์มก่อน
                                (อ่านอย่างเดียว ไม่แก้ไขอะไรบนร้าน) <Link onClick={() => router.visit(SYNC_URL)}>ไปหน้าซิงค์สินค้า</Link>
                            </FioriMessageStrip>
                        )}
                        <div className={pm.kpiGrid}>
                            {kpis.map((kpi) => (
                                <div key={kpi.label} className={pm.kpi}>
                                    <span className={pm.kpiLabel}>{kpi.label}</span>
                                    <span
                                        className={kpi.small ? pm.kpiValueSmall : pm.kpiValue}
                                        style={kpi.tone ? { color: TONE_TEXT[kpi.tone] } : undefined}
                                        title={kpi.value}
                                    >
                                        {kpi.value}
                                    </span>
                                </div>
                            ))}
                        </div>
                        {rows && (
                            <SmartTable<ListingRow | NotListedRow>
                                key={filters.tab === 'not_listed' ? 'not-listed' : 'listings'}
                                tableId={filters.tab === 'not_listed' ? 'product-matching-not-listed' : 'product-matching-listings'}
                                title={TAB_LABEL[filters.tab]}
                                count={rows.total}
                                header={
                                    <TabContainer
                                        collapsed
                                        className={pm.tabs}
                                        onTabSelect={(e) => {
                                            const tab = TABS[e.detail.tabIndex];
                                            if (tab && tab !== filters.tab) visit({ tab, page: 1 });
                                        }}
                                    >
                                        {TABS.map((tab) => (
                                            <Tab
                                                key={tab}
                                                text={TAB_LABEL[tab]}
                                                additionalText={formatNumber(summary[tab])}
                                                selected={tab === filters.tab}
                                            />
                                        ))}
                                    </TabContainer>
                                }
                                columns={
                                    (filters.tab === 'not_listed' ? notListedColumns : listingColumns) as SmartTableColumn<
                                        ListingRow | NotListedRow
                                    >[]
                                }
                                rows={rows.data as (ListingRow | NotListedRow)[]}
                                getRowKey={(row) => row.id}
                                rowHeight={64}
                                emptyMessage={filters.tab === 'not_listed' ? 'ไม่พบสินค้าที่ตรงตามเงื่อนไข' : 'ไม่พบ listing ที่ตรงตามเงื่อนไข'}
                                selectedKeys={selectable ? selected : undefined}
                                onSelectionChange={selectable ? setSelected : undefined}
                                actions={
                                    selectable && (
                                        <Button
                                            design="Emphasized"
                                            icon="accept"
                                            disabled={selected.length === 0 || bulkBusy}
                                            loading={bulkBusy}
                                            loadingDelay={0}
                                            tooltip="ยืนยันคำแนะนำอันดับแรกของแถวที่เลือก — เฉพาะคำแนะนำที่มั่นใจสูง (SKU ใกล้เคียง / แพ็ก _N) ที่เหลือ (รวมถึงคำแนะนำจากชื่อ/แบรนด์) จะถูกข้าม"
                                            onClick={bulkAccept}
                                        >
                                            ยืนยันคำแนะนำที่เลือก{selected.length > 0 ? ` (${selected.length})` : ''}
                                        </Button>
                                    )
                                }
                                toolbarEnd={
                                    <ListPager
                                        currentPage={currentPage}
                                        lastPage={lastPage}
                                        onPageChange={(page) => visit({ page })}
                                        perPage={filters.per_page}
                                        perPageOptions={[25, 50, 100]}
                                        onPerPageChange={(value) => visit({ per_page: [25, 50, 100].includes(value) ? value : 25, page: 1 })}
                                    />
                                }
                            />
                        )}
                    </>
                )}
            </ListReportPage>

            {/* เมนู "เพิ่มเติม" (⋯) ท้ายแถวของแท็บ "ผูกแล้ว" — ดู matchedRowActions() */}
            <Menu
                open={rowMenu !== null}
                opener={rowMenu?.opener}
                horizontalAlign="End"
                onClose={() => setRowMenu(null)}
                onItemClick={(e) => {
                    const row = rowMenu?.row;
                    const action = (e.detail.item as HTMLElement).dataset.action;
                    setRowMenu(null);
                    if (!row) return;
                    if (action === 'change') setLinkTarget(row);
                    if (action === 'unlink') unlink(row);
                }}
            >
                <MenuItem data-action="change" icon="chain-link" text="เปลี่ยนสินค้าที่ผูก" />
                <MenuItem data-action="unlink" icon="disconnected" text="ยกเลิกการผูก" />
            </Menu>

            <ProductMatchingLinkDialog listing={linkTarget} pageUrl={PAGE_URL} onClose={() => setLinkTarget(null)} />

            <ProductMatchingDetailDialog
                listing={detailTarget}
                pageUrl={PAGE_URL}
                canRefresh={canMatch}
                canOpenProduct={canEditProducts}
                onClose={() => setDetailTarget(null)}
            />

            <Dialog
                open={ignoreTarget !== null}
                onClose={() => setIgnoreTarget(null)}
                style={{ width: 'min(444px, calc(100vw - 2rem))' }}
                header={
                    <div style={{ width: '100%', padding: '0.5rem 0' }}>
                        <Title level="H5" size="H5" wrappingType="Normal">
                            ซ่อน listing นี้?
                        </Title>
                        <Body style={{ color: TONE_TEXT.neutral, marginTop: '0.125rem' }}>
                            {ignoreTarget?.seller_sku ?? `Item ${ignoreTarget?.item_id ?? ''}`}
                        </Body>
                    </div>
                }
                footer={
                    <Bar
                        design="Footer"
                        endContent={
                            <>
                                <Button design="Transparent" onClick={() => setIgnoreTarget(null)}>
                                    ยกเลิก
                                </Button>
                                <Button
                                    design="Emphasized"
                                    disabled={busyId !== null}
                                    loading={busyId !== null && busyId === ignoreTarget?.id}
                                    loadingDelay={0}
                                    onClick={submitIgnore}
                                >
                                    ซ่อน
                                </Button>
                            </>
                        }
                    />
                }
            >
                <div className={pm.dialogBody}>
                    <Body style={{ color: TONE_TEXT.neutral }}>
                        listing ที่ซ่อนจะไม่อยู่ในรายการ &quot;ยังไม่มีคู่&quot; และการซิงค์จะไม่จับคู่อัตโนมัติให้ — เลิกซ่อนได้ภายหลังที่แท็บ
                        &quot;ซ่อนไว้&quot;
                    </Body>
                    <div className={pm.dialogField}>
                        <Label showColon={false} for="pm-ignore-reason">
                            เหตุผล (ไม่บังคับ)
                        </Label>
                        <Input
                            id="pm-ignore-reason"
                            value={ignoreReason}
                            maxlength={255}
                            placeholder="เช่น ของแถม / สินค้าไม่มีใน PIM"
                            style={{ width: '100%' }}
                            onInput={(e) => setIgnoreReason(e.target.value)}
                        />
                    </div>
                </div>
            </Dialog>

            {confirmElement}
        </AppLayout>
    );
}
