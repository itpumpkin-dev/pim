/**
 * Shared UI5 building blocks for the catalog/marketplace/* product pages
 * (Lazada/Shopee/TikTok/WooCommerce "สินค้า (Product Mapping)" + Lazada
 * Master Product List). Pure presentation — no data fetching, no Inertia
 * calls — so each page keeps its own data flow exactly as before and only
 * the markup is shared.
 *
 * NB: lives under pages/ (Inertia's page glob picks it up as a lazy chunk but
 * nothing ever resolves it as a page — it has no default export).
 */
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/locked.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-left.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/sys-first-page.js';
import '@ui5/webcomponents-icons/dist/sys-last-page.js';
import {
    BusyIndicator,
    Button,
    Icon,
    Input,
    Link,
    ObjectStatus,
    Option,
    SegmentedButton,
    SegmentedButtonItem,
    Select,
    Table,
    TableCell,
    TableHeaderCell,
    TableHeaderRow,
    TableRow,
    Text,
    Title,
} from '@ui5/webcomponents-react';
import { forwardRef, useEffect, useState, type CSSProperties, type ReactNode } from 'react';

import { ColumnResizer, useColumnWidths } from '@/components/table-column-resize';

import styles from './marketplace.module.css';

export { styles as marketplaceStyles };

export const cx = (...names: Array<string | false | null | undefined>) => names.filter(Boolean).join(' ');

/** semantic text colours (UI5 theme) — replaces FIORI.success/warning/error/textSecondary in converted code */
export const TONE_TEXT = {
    success: 'var(--sapPositiveTextColor)',
    warning: 'var(--sapCriticalTextColor)',
    error: 'var(--sapNegativeTextColor)',
    neutral: 'var(--sapContent_LabelColor)',
    brand: 'var(--sapBrandColor)',
    text: 'var(--sapTextColor)',
} as const;

/** `window.matchMedia` hook (replaces MUI useMediaQuery / responsive `sx` breakpoints). */
export function useMediaQuery(query: string): boolean {
    const [matches, setMatches] = useState(() => (typeof window !== 'undefined' ? window.matchMedia(query).matches : false));

    useEffect(() => {
        const mql = window.matchMedia(query);
        const onChange = () => setMatches(mql.matches);
        onChange();
        mql.addEventListener('change', onChange);
        return () => mql.removeEventListener('change', onChange);
    }, [query]);

    return matches;
}

/** Small/medium inline busy indicator (MUI CircularProgress replacement). */
export function Spinner({ size = 'S', style }: { size?: 'S' | 'M' | 'L'; style?: CSSProperties }) {
    return <BusyIndicator active delay={0} size={size} style={style} />;
}

/** Centered spinner block used while a section is loading. */
export function CenteredSpinner({ padding = '2rem 0' }: { padding?: string }) {
    return (
        <div style={{ display: 'flex', justifyContent: 'center', padding }}>
            <Spinner size="M" />
        </div>
    );
}

/** Secondary caption text (MUI Typography variant="caption"). */
export function Caption({ children, mono, block, style }: { children: ReactNode; mono?: boolean; block?: boolean; style?: CSSProperties }) {
    return (
        <span className={styles.caption} style={{ display: block ? 'block' : undefined, fontFamily: mono ? 'monospace' : undefined, ...style }}>
            {children}
        </span>
    );
}

/** Body text paragraph (MUI Typography variant="body2"). */
export function Body({ children, style }: { children: ReactNode; style?: CSSProperties }) {
    return <div style={{ fontSize: 'var(--sapFontSize)', color: 'var(--sapTextColor)', ...style }}>{children}</div>;
}

/** Page title + subtitle row with optional trailing actions. */
export function PageHeader({ title, subtitle, actions }: { title: ReactNode; subtitle?: ReactNode; actions?: ReactNode }) {
    return (
        <div
            style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', flexWrap: 'wrap', gap: '1rem', marginBottom: '1.5rem' }}
        >
            <div>
                <Title level="H4" size="H4" wrappingType="Normal" className={styles.pageTitle}>
                    {title}
                </Title>
                {subtitle && <Text className={styles.subtitle}>{subtitle}</Text>}
            </div>
            {actions}
        </div>
    );
}

export type MappingPlatform = 'lazada' | 'shopee' | 'tiktok' | 'woocommerce';
export const MAPPING_PLATFORM_LABEL: Record<MappingPlatform, string> = {
    lazada: 'Lazada',
    shopee: 'Shopee',
    tiktok: 'TikTok',
    woocommerce: 'WooCommerce',
};
const MAPPING_PLATFORM_ORDER: MappingPlatform[] = ['lazada', 'shopee', 'tiktok', 'woocommerce'];
const LAST_MAPPING_PLATFORM_KEY = 'marketplace.productMapping.lastPlatform';

/** platform ล่าสุดที่เปิดหน้า สินค้า (Product Mapping) — ปุ่มบน Product Master ("ทุก platform") พาเข้าตัวนี้ตรงๆ */
export function lastMappingPlatform(): MappingPlatform {
    try {
        const v = localStorage.getItem(LAST_MAPPING_PLATFORM_KEY) as MappingPlatform | null;
        if (v && MAPPING_PLATFORM_ORDER.includes(v)) return v;
    } catch {
        // storage ใช้ไม่ได้ (private window ฯลฯ) — ใช้ค่าเริ่มต้น
    }
    return 'lazada';
}

/**
 * ตัวสลับ platform บนหัวหน้า สินค้า (Product Mapping) — 4 หน้าแยกกันต่อ platform อยู่แล้ว ตัวนี้แค่พาไปหน้า
 * platform อื่นโดยพก ?ids= (PIM product id ที่เลือกมาจาก Product Master — ความหมายเดียวกันทุก platform)
 * และ ?search= ติดไปด้วย จะได้ไม่ต้องเลือก platform ตั้งแต่หน้า Product Master
 */
export function MappingPlatformSwitch({ current }: { current: MappingPlatform }) {
    useEffect(() => {
        try {
            localStorage.setItem(LAST_MAPPING_PLATFORM_KEY, current);
        } catch {
            // ไม่สำคัญ — แค่จำไว้ให้ครั้งหน้า
        }
    }, [current]);

    const go = (platform: MappingPlatform) => {
        if (platform === current) return;
        const from = new URLSearchParams(window.location.search);
        const params = new URLSearchParams();
        for (const key of ['ids', 'search']) {
            const v = from.get(key);
            if (v) params.set(key, v);
        }
        router.visit(`/catalog/marketplace/${platform}/products${params.size ? `?${params}` : ''}`);
    };

    return (
        <SegmentedButton
            accessibleName="Platform"
            onSelectionChange={(e) => {
                const p = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.platform as MappingPlatform | undefined;
                if (p) go(p);
            }}
        >
            {MAPPING_PLATFORM_ORDER.map((p) => (
                <SegmentedButtonItem key={p} data-platform={p} selected={p === current}>
                    {MAPPING_PLATFORM_LABEL[p]}
                </SegmentedButtonItem>
            ))}
        </SegmentedButton>
    );
}

/** Search box with a trailing search icon (MUI TextField + InputAdornment). */
export function SearchField({ value, onChange, placeholder }: { value: string; onChange: (value: string) => void; placeholder: string }) {
    return (
        <Input
            value={value}
            placeholder={placeholder}
            onInput={(e) => onChange(e.target.value ?? '')}
            icon={<Icon name="search" />}
            showClearIcon
            className={styles.searchField}
        />
    );
}

/** per-page select + current page / last page + first/prev/next/last buttons — same pattern as products/index.tsx. */
export function Pager({
    currentPage,
    lastPage,
    perPage,
    perPageLabel,
    onPerPageChange,
    onGoToPage,
}: {
    currentPage: number;
    lastPage: number;
    perPage: number;
    perPageLabel: string;
    onPerPageChange: (value: number) => void;
    onGoToPage: (page: number) => void;
}) {
    return (
        <div className={styles.pager}>
            <Select
                value={String(perPage)}
                onChange={(e) => onPerPageChange(Number(e.detail.selectedOption.value))}
                style={{ width: '5rem', minWidth: 0 }}
                accessibleName={perPageLabel}
            >
                {[10, 25, 50, 100].map((n) => (
                    <Option key={n} value={String(n)}>
                        {n}
                    </Option>
                ))}
            </Select>
            <span className={styles.muted} style={{ fontSize: 'var(--sapFontSize)' }}>
                {perPageLabel}
            </span>
            <span className={styles.pageBox}>{currentPage}</span>
            <span className={styles.muted} style={{ fontSize: 'var(--sapFontSize)' }}>
                / {lastPage}
            </span>
            <div style={{ display: 'flex' }}>
                <Button
                    design="Transparent"
                    icon="sys-first-page"
                    accessibleName="First page"
                    disabled={currentPage <= 1}
                    onClick={() => onGoToPage(1)}
                />
                <Button
                    design="Transparent"
                    icon="slim-arrow-left"
                    accessibleName="Previous page"
                    disabled={currentPage <= 1}
                    onClick={() => onGoToPage(currentPage - 1)}
                />
                <Button
                    design="Transparent"
                    icon="slim-arrow-right"
                    accessibleName="Next page"
                    disabled={currentPage >= lastPage}
                    onClick={() => onGoToPage(currentPage + 1)}
                />
                <Button
                    design="Transparent"
                    icon="sys-last-page"
                    accessibleName="Last page"
                    disabled={currentPage >= lastPage}
                    onClick={() => onGoToPage(lastPage)}
                />
            </div>
        </div>
    );
}

export interface KpiTile<F extends string> {
    label: string;
    value: number;
    tone?: 'success' | 'warning';
    filterValue: F;
}

/** Clickable KPI strip above the product table — clicking a tile applies its filter. */
export function KpiTiles<F extends string>({ tiles, active, onSelect }: { tiles: KpiTile<F>[]; active: F; onSelect: (value: F) => void }) {
    return (
        <div className={styles.kpiStrip}>
            {tiles.map((kpi) => (
                <div
                    key={kpi.label}
                    role="button"
                    tabIndex={0}
                    onClick={() => onSelect(kpi.filterValue)}
                    onKeyDown={(e) => {
                        if (e.key === 'Enter' || e.key === ' ') {
                            e.preventDefault();
                            onSelect(kpi.filterValue);
                        }
                    }}
                    className={cx(styles.kpiTile, active === kpi.filterValue && styles.kpiTileActive)}
                >
                    <span className={styles.kpiLabel}>{kpi.label}</span>
                    <span className={styles.kpiValue} style={{ color: kpi.tone ? TONE_TEXT[kpi.tone] : TONE_TEXT.text }}>
                        {kpi.value}
                    </span>
                </div>
            ))}
        </div>
    );
}

/** Object Page section card — forwards its ref for the scroll-spy anchor bar. */
export const SectionCard = forwardRef<HTMLDivElement, { children: ReactNode; scrollMarginTop?: number; style?: CSSProperties }>(function SectionCard(
    { children, scrollMarginTop, style },
    ref,
) {
    return (
        <div
            ref={ref}
            // sectionCard = hover tint per step (see marketplace.module.css)
            className={`${styles.card} ${styles.sectionCard}`}
            style={{ padding: '1.5rem', scrollMarginTop: scrollMarginTop ? `${scrollMarginTop}px` : undefined, ...style }}
        >
            {children}
        </div>
    );
});

/** Bold section heading + secondary description. */
export function SectionHeading({ title, description }: { title: ReactNode; description?: ReactNode }) {
    return (
        <div>
            <Title level="H6" size="H6" wrappingType="Normal" style={{ display: 'block' }}>
                {title}
            </Title>
            {description && (
                <div style={{ fontSize: 'var(--sapFontSize)', color: 'var(--sapContent_LabelColor)', marginTop: '0.25rem' }}>{description}</div>
            )}
        </div>
    );
}

/** Centered lock icon + message for a section that isn't available yet. */
export function LockedNotice({ children }: { children: ReactNode }) {
    return (
        <div
            style={{
                display: 'flex',
                flexDirection: 'column',
                alignItems: 'center',
                gap: '0.5rem',
                padding: '2rem 0',
                color: 'var(--sapContent_LabelColor)',
            }}
        >
            <Icon name="locked" style={{ width: '1.25rem', height: '1.25rem', color: 'var(--sapContent_LabelColor)' }} />
            <span style={{ fontSize: 'var(--sapFontSize)' }}>{children}</span>
        </div>
    );
}

/** Vertical gap stack (MUI Stack spacing). */
export function VStack({ gap = '1rem', children, style }: { gap?: string; children: ReactNode; style?: CSSProperties }) {
    return <div style={{ display: 'flex', flexDirection: 'column', gap, ...style }}>{children}</div>;
}

/** Horizontal row (MUI Stack direction="row"). */
export function HStack({
    gap = '0.5rem',
    align = 'center',
    justify,
    wrap,
    children,
    style,
}: {
    gap?: string;
    align?: CSSProperties['alignItems'];
    justify?: CSSProperties['justifyContent'];
    wrap?: boolean;
    children: ReactNode;
    style?: CSSProperties;
}) {
    return (
        <div style={{ display: 'flex', alignItems: align, justifyContent: justify, flexWrap: wrap ? 'wrap' : undefined, gap, ...style }}>
            {children}
        </div>
    );
}

/**
 * Mapping table (platform attribute ↔ PIM attribute [↔ option mapping]) on the UI5 Table — children
 * are `MappingRow`s holding one `MappingCell` per header. The first column (the platform field) is
 * fixed-ish width; the rest share the remaining space.
 */
export function MappingTable({ headers, children }: { headers: ReactNode[]; children: ReactNode }) {
    const { widths, setWidth } = useColumnWidths(`marketplace-mapping:${headers.length}`);
    return (
        <Table
            className={styles.mapTable}
            headerRow={
                <TableHeaderRow>
                    {headers.map((h, i) => (
                        <TableHeaderCell key={i} minWidth={i === 0 ? '14rem' : '12rem'} width={widths[i] ?? (i === 0 ? '32%' : undefined)}>
                            {h}
                            <ColumnResizer minWidth={160} onResize={(width, done) => setWidth(String(i), width, done)} />
                        </TableHeaderCell>
                    ))}
                </TableHeaderRow>
            }
        >
            {children}
        </Table>
    );
}

export const MappingRow = TableRow;

/** UI5 table cells lay their children out as a flex row — wrap so stacked content (label over caption) stays stacked. */
export function MappingCell({ children }: { children?: ReactNode }) {
    return (
        <TableCell>
            <div className={styles.mapCell}>{children}</div>
        </TableCell>
    );
}

/** First column of a mapping row: the platform field's name (+ required mark) over its key / type. */
export function MappingFieldLabel({ label, required, meta }: { label: ReactNode; required?: boolean; meta?: ReactNode }) {
    return (
        <>
            <span className={styles.mapFieldName}>
                {label}
                {required && <span className={styles.mapRequired}> *</span>}
            </span>
            {meta && <span className={styles.mapFieldMeta}>{meta}</span>}
        </>
    );
}

/**
 * "ตัวเลือก" column of an attribute mapping row: how many of the platform's options are matched
 * (green when all are, orange when some are missing) + a link that opens the option-mapping dialog.
 * `hint` replaces both when option mapping doesn't apply yet (e.g. no PIM attribute picked).
 */
export function OptionMappingStatus({ mapped, total, onOpen, hint }: { mapped: number; total: number; onOpen?: () => void; hint?: string }) {
    if (hint || !onOpen) return <span className={styles.mapFieldMeta}>{hint ?? '—'}</span>;
    const state = total === 0 ? 'None' : mapped >= total ? 'Positive' : 'Critical';
    return (
        <div className={styles.mapOptions}>
            <ObjectStatus state={state} showDefaultIcon={total > 0}>
                {total === 0 ? 'ไม่มีตัวเลือกจากแพลตฟอร์ม' : `จับคู่แล้ว ${mapped}/${total}`}
            </ObjectStatus>
            <Link onClick={onOpen}>จับคู่ตัวเลือก</Link>
        </div>
    );
}

export interface ValueRow {
    label: string;
    value: string | null;
    type?: string | null;
    mandatory?: boolean;
}

/** label/value list with dividers (quick-view tabs + push-confirm review). Empty values show in the error colour. */
export function ValueRows({
    rows,
    showRequired,
    requiredLabel = 'จำเป็น',
    emptyLabel = '— ยังไม่ได้กรอก —',
    rowPadding = '0.5rem 0',
    style,
}: {
    rows: ValueRow[];
    showRequired?: boolean;
    requiredLabel?: string;
    emptyLabel?: string;
    rowPadding?: string;
    style?: CSSProperties;
}) {
    return (
        <div style={style}>
            {rows.map((row, idx) => (
                <div
                    key={idx}
                    style={{
                        display: 'flex',
                        justifyContent: 'space-between',
                        alignItems: 'flex-start',
                        gap: '1rem',
                        padding: rowPadding,
                        borderTop: idx > 0 ? '1px solid var(--sapGroup_ContentBorderColor)' : undefined,
                    }}
                >
                    <div style={{ flexShrink: 0 }}>
                        <Body>
                            {row.label}{' '}
                            {showRequired && row.mandatory && (
                                <span style={{ fontSize: 'var(--sapFontSmallSize)', color: TONE_TEXT.warning, fontWeight: 700 }}>
                                    {requiredLabel}
                                </span>
                            )}
                        </Body>
                        {row.type && <Caption block>{row.type}</Caption>}
                    </div>
                    <Body style={{ color: row.value ? TONE_TEXT.text : TONE_TEXT.error, fontWeight: row.value ? 400 : 600, textAlign: 'right' }}>
                        {row.value ?? emptyLabel}
                    </Body>
                </div>
            ))}
        </div>
    );
}

/** Thumbnail strip for the platform images (hides broken images instead of showing the browser's broken icon). */
export function ImageThumbs({ urls, size, alt, style }: { urls: string[]; size: number; alt: (idx: number) => string; style?: CSSProperties }) {
    return (
        <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.5rem', ...style }}>
            {urls.map((url, idx) => (
                <img
                    key={idx}
                    src={url}
                    alt={alt(idx)}
                    loading="lazy"
                    decoding="async"
                    onError={(e) => {
                        (e.target as HTMLImageElement).style.visibility = 'hidden';
                    }}
                    className={styles.thumb}
                    style={{ width: size, height: size }}
                />
            ))}
        </div>
    );
}
