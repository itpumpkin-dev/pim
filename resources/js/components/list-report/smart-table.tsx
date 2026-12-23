import { EmptyIllustration, type EmptyIllustrationName } from '@/components/empty-illustration';
import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { FioriBusyIndicator, useFioriBusy } from '@/lib/fiori-style';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/excel-attachment.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import {
    AnalyticalTable,
    AnalyticalTableHooks,
    Button,
    Label,
    Menu,
    MenuItem,
    SegmentedButton,
    SegmentedButtonItem,
    SplitButton,
    Text,
    Title,
    type AnalyticalTableCellInstance,
    type AnalyticalTableColumnDefinition,
} from '@ui5/webcomponents-react';
import { createContext, useCallback, useContext, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { ColumnHeaderFilter, type SmartTableColumnFilter } from './column-header-filter';
import { ExportAsDialog, type ExportFormat } from './export-as-dialog';
import styles from './list-report.module.css';
import { ColumnWidthModeButtons, useTableColumnWidths } from './table-column-widths';
import { TableSettingsDialog, type TableColumnPrefs } from './table-settings-dialog';
import { useDragAutoScroll } from './use-drag-auto-scroll';

export type SmartTableCriticality = 'Negative' | 'Critical' | 'Positive' | 'Information' | 'None';
export type SmartTableType = 'grid' | 'responsive';

export interface SmartTableColumn<Row> extends FioriResponsiveColumn<Row> {
    /** can't be hidden in Table Settings — defaults to `priority === 'always'` (the row's identity / its actions) */
    required?: boolean;
    /** hidden until the user turns it on in Table Settings */
    defaultHidden?: boolean;
    /** name shown in Table Settings when `header` isn't plain text */
    settingsLabel?: string;
    /**
     * the cell in the grid table (AnalyticalTable), whose rows have one fixed height — a compact
     * version of a multi-line `render`; defaults to `render`
     */
    renderGrid?: (row: Row) => ReactNode;
    /**
     * a filter in the grid table's column header menu (ColumnHeaderFilter); the page applies it —
     * the table filters nothing itself. The responsive table has no header menu.
     */
    filter?: SmartTableColumnFilter;
}

export type { SmartTableColumnFilter, ExportFormat as SmartTableExportFormat };

/** the header menu's filter: the column definition carries the SmartTable column's `filter` */
function GridHeaderFilter({ column }: { column: object }) {
    const { smartFilter, headerLabel } = column as unknown as { smartFilter?: SmartTableColumnFilter; headerLabel?: string };
    return smartFilter ? <ColumnHeaderFilter filter={smartFilter} label={headerLabel ?? ''} /> : null;
}

/** the table's Export button (SmartTable: Export / Export As…) */
export interface SmartTableExport {
    /** make the file — gets the chosen format and the visible column keys in order */
    onExport: (format: ExportFormat, columnKeys: string[]) => void;
    /** formats "Export As…" offers; the first one is what "Export" makes. @default ['xlsx'] */
    formats?: ExportFormat[];
    /** replaces the built-in "Export As…" dialog (a page with more export options) */
    onExportAs?: () => void;
    tooltip?: string;
}

/**
 * Export settings for the SmartTable inside — lets a page shell (MasterListPage) give its table
 * the export without every page passing it on. The table's own `export` prop wins.
 */
export const SmartTableExportContext = createContext<SmartTableExport | null>(null);

export interface SmartTableProps<Row> {
    /** remembers column settings + table type per browser under `pim:smart-table:<tableId>` */
    tableId: string;
    /** table title, e.g. "Brands" — the row count is appended */
    title: ReactNode;
    /** total rows over every page (paginator `total`); defaults to `rows.length` */
    count?: number;
    columns: SmartTableColumn<Row>[];
    rows: Row[];
    getRowKey: (row: Row) => string | number;
    onRowClick?: (row: Row) => void;
    /** shown with an illustration when there are no rows (EmptyIllustration) */
    emptyMessage?: ReactNode;
    /** the empty state's illustration — @default emptyIllustrationFor(emptyMessage) */
    emptyIllustration?: EmptyIllustrationName;
    selectedKeys?: Array<string | number>;
    onSelectionChange?: (keys: string[]) => void;
    /** SmartTable criticality → coloured bar at the row start */
    rowHighlight?: (row: Row) => SmartTableCriticality;
    /** busy state; without it the table shows busy while an Inertia visit is running */
    loading?: boolean;
    /** pager etc., rendered at the end of the table toolbar */
    toolbarEnd?: ReactNode;
    /** extra toolbar buttons rendered before the table-type toggle */
    actions?: ReactNode;
    /** above the toolbar (e.g. KPI tiles) */
    header?: ReactNode;
    /** footer line; defaults to "แสดง x จาก y รายการ" */
    footer?: ReactNode | false;
    /** Export / Export As… in the toolbar (all rows of the current filter, not just this page) */
    export?: SmartTableExport;
    /** filters changed but not applied: the rows are covered with a "press Go" note */
    stale?: boolean;
    onGo?: () => void;
    /** grid row height in px; @default 48 */
    rowHeight?: number;
    /**
     * filling the screen in the grid, the rows grow a little (up to a quarter) so they reach the
     * card's bottom, instead of leaving the part of a row that doesn't fit empty. @default false
     */
    stretchRows?: boolean;
    /**
     * the card fills the screen below its top and the rows scroll inside it (so the
     * horizontal scrollbar is always in view and the DynamicPage header doesn't snap
     * while scrolling). Turn off for a table that sits among other content. @default true
     */
    fill?: boolean;
    /** smallest card height when filling the screen; @default 420 */
    minHeight?: number;
    /**
     * table type before the user picks one — 'responsive' for rows holding editors
     * (pickers, chips) that don't fit a fixed grid row. @default grid (responsive on phones)
     */
    defaultType?: SmartTableType;
    /** the gear opens this instead of the built-in Table Settings (a page with its own column chooser) */
    onSettings?: () => void;
    /** "Column Widths: static / flexible / mixed" buttons in the footer (sap.ui.table ColumnResizing). @default true */
    widthModes?: boolean;
    /** rows fade in one after another whenever a new set of rows arrives (load, search, sort, paging). @default false */
    animateRows?: boolean;
}

const HIGHLIGHT_CLASS: Record<SmartTableCriticality, string | undefined> = {
    Negative: styles.rowNegative,
    Critical: styles.rowCritical,
    Positive: styles.rowPositive,
    Information: styles.rowInformation,
    None: undefined,
};

/** room kept under the grid rows for a horizontal scrollbar */
const GRID_SCROLLBAR_RESERVE = 16;
/** an empty grid (not `fill`) is this many rows tall, so its illustration has room */
// AnalyticalTable's frozen-columns plugin: a plugin maker named like a hook, not one — called once in a useMemo
const stickyColumnsPlugin = AnalyticalTableHooks.useStickyColumns;

const EMPTY_GRID_ROWS = 6;

// the grid's empty state while a reload runs: blank, so "no data" doesn't flash under the busy indicator
const GridNoDataWhileBusy = ({ className }: { className: string }) => <div className={className} role="gridcell" />;

const number = (n: number) => n.toLocaleString('th-TH');

function readStorage<T>(key: string, fallback: T): T {
    try {
        const raw = window.localStorage.getItem(key);
        return raw === null ? fallback : (JSON.parse(raw) as T);
    } catch {
        return fallback;
    }
}

function writeStorage(key: string, value: unknown) {
    try {
        window.localStorage.setItem(key, JSON.stringify(value));
    } catch {
        // private mode / storage full — the choice lasts until reload
    }
}

/**
 * true while an Inertia visit is in flight (paging, sorting, searching …) — partial reloads
 * (`router.reload({ only: [...] })`, e.g. a page polling job progress) don't count
 */
function useInertiaNavigating(): boolean {
    const [navigating, setNavigating] = useState(false);
    useEffect(() => {
        const offStart = router.on('start', (event) => {
            // prefetches (hovering a menu entry) fire start/finish too, but load nothing into this page
            if (event.detail.visit.only.length === 0 && !event.detail.visit.prefetch) setNavigating(true);
        });
        // a visit cut off by a newer one (typing in search) finishes while the newer one is still loading
        const offFinish = router.on('finish', (event) => {
            if (!event.detail.visit.interrupted && !event.detail.visit.prefetch) setNavigating(false);
        });
        return () => {
            offStart();
            offFinish();
        };
    }, []);
    return navigating;
}

const columnLabel = <Row,>(c: SmartTableColumn<Row>) =>
    c.settingsLabel ?? c.popinText ?? (typeof c.header === 'string' && c.header ? c.header : c.key);
const isRequired = <Row,>(c: SmartTableColumn<Row>) => c.required ?? (c.priority ?? 'always') === 'always';

/**
 * SAP SmartTable (sap.ui.comp.smarttable) look-alike for list pages:
 *  - title + row count, pager, table type toggle (Grid = AnalyticalTable / Responsive = FioriResponsiveTable),
 *    Table Settings (show / hide / order columns), optional Excel export — in one toolbar
 *  - header-click sort through each column's `sort` (server side), column drag-reorder in the grid
 *  - criticality row highlight, multi-selection, row click
 *  - fills the screen and scrolls inside itself
 * Column settings and the table type are remembered per browser.
 */
export function SmartTable<Row>({
    tableId,
    title,
    count,
    columns,
    rows,
    getRowKey,
    onRowClick,
    emptyMessage,
    emptyIllustration,
    selectedKeys,
    onSelectionChange,
    rowHighlight,
    loading,
    toolbarEnd,
    actions,
    header,
    footer,
    export: exportProp,
    stale = false,
    onGo,
    rowHeight = 48,
    stretchRows = false,
    fill = true,
    minHeight = 420,
    defaultType,
    onSettings,
    widthModes = true,
    animateRows = false,
}: SmartTableProps<Row>) {
    const { t } = useTranslation('common');
    const columnsKey = `pim:smart-table:${tableId}:columns`;
    const typeKey = `pim:smart-table:${tableId}:type`;
    const allKeys = columns.map((c) => c.key);
    const allKeysSig = allKeys.join('|');

    const defaults: TableColumnPrefs = useMemo(
        () => ({ order: allKeysSig.split('|'), hidden: columns.filter((c) => c.defaultHidden && !isRequired(c)).map((c) => c.key) }),
        // columns are rebuilt every render; their keys are what matters
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [allKeysSig],
    );

    const [savedPrefs, setSavedPrefs] = useState<TableColumnPrefs | null>(() => readStorage<TableColumnPrefs | null>(columnsKey, null));
    // saved order with unknown keys dropped and new columns appended; required columns can't stay hidden
    const prefs: TableColumnPrefs = useMemo(() => {
        if (!savedPrefs || !Array.isArray(savedPrefs.order) || !Array.isArray(savedPrefs.hidden)) return defaults;
        const known = defaults.order;
        return {
            order: [...savedPrefs.order.filter((k) => known.includes(k)), ...known.filter((k) => !savedPrefs.order.includes(k))],
            hidden: savedPrefs.hidden.filter((k) => known.includes(k)),
            frozen: Array.isArray(savedPrefs.frozen) ? savedPrefs.frozen.filter((k) => known.includes(k)) : [],
        };
    }, [savedPrefs, defaults]);
    const savePrefs = (next: TableColumnPrefs) => {
        setSavedPrefs(next);
        writeStorage(columnsKey, next);
    };
    const [settingsOpen, setSettingsOpen] = useState(false);

    const [tableType, setTableType] = useState<SmartTableType>(() => {
        const saved = readStorage<string | null>(typeKey, null);
        if (saved === 'grid' || saved === 'responsive') return saved;
        // Fiori: no grid table on phones
        return window.innerWidth < 900 ? 'responsive' : (defaultType ?? 'grid');
    });
    const chooseTableType = (type: SmartTableType) => {
        setTableType(type);
        writeStorage(typeKey, type);
    };

    const byKey = useMemo(() => new Map(columns.map((c) => [c.key, c])), [columns]);
    // memoized (with gridColumns below): a page that memoizes its columns doesn't make the grid
    // lay out every column again on each re-render — it shows with grids of hundreds of columns
    const visibleColumns = useMemo(() => {
        const hidden = new Set(prefs.hidden);
        return prefs.order
            .map((k) => byKey.get(k))
            .filter(
                (c): c is SmartTableColumn<Row> =>
                    Boolean(c) && (isRequired(c as SmartTableColumn<Row>) || !hidden.has((c as SmartTableColumn<Row>).key)),
            );
    }, [prefs, byKey]);

    const navigating = useInertiaNavigating();
    const busy = useFioriBusy(loading ?? navigating, 150);

    // ---- fill the screen: card height = viewport − its top ----
    // Responsive mode: the card gets that height and the rows scroll inside it.
    // Grid mode: we count the rows that fit and give the table exactly that many (Fixed), so the
    // card ends at the last row — no empty strip, and no feedback loop with the table's own
    // row counting (which made the bottom flicker while the page header animated).
    const fillRef = useRef<HTMLDivElement>(null);
    const tableAreaRef = useRef<HTMLDivElement>(null);
    // dragging a column header to reorder it scrolls the grid sideways near its edges
    useDragAutoScroll(tableAreaRef, tableType === 'grid');
    const [fillHeight, setFillHeight] = useState<number | null>(null);
    const [gridRows, setGridRows] = useState(10);
    // stretchRows: the row height that fills the space the rows have (the header row keeps rowHeight)
    const [gridRowHeight, setGridRowHeight] = useState(rowHeight);
    const gridFill = fill && tableType === 'grid';
    const measure = useCallback(() => {
        const card = fillRef.current;
        if (!card || !fill) return;
        const height = Math.max(minHeight, Math.floor(window.innerHeight - card.getBoundingClientRect().top - 16));
        setFillHeight(height);
        const area = tableAreaRef.current;
        if (area) {
            // title bar, toolbar, footer and borders — everything in the card but the table
            const chrome = card.offsetHeight - area.offsetHeight;
            const space = height - chrome - rowHeight - GRID_SCROLLBAR_RESERVE;
            const rows = Math.max(3, Math.floor(space / rowHeight));
            setGridRows(rows);
            setGridRowHeight(stretchRows ? Math.max(rowHeight, Math.min(Math.floor(rowHeight * 1.25), Math.floor(space / rows))) : rowHeight);
        }
    }, [fill, minHeight, rowHeight, stretchRows]);
    useLayoutEffect(() => {
        if (!fill) return;
        measure();
        const later = () => window.setTimeout(measure, 350); // after the header collapse animation
        window.addEventListener('resize', measure);
        const page = fillRef.current?.closest('ui5-dynamic-page');
        const pageHeader = page?.querySelector('ui5-dynamic-page-header');
        // the page header opening/closing, and the card's own toolbar wrapping
        const observer = new ResizeObserver(measure);
        if (pageHeader) observer.observe(pageHeader);
        if (fillRef.current) observer.observe(fillRef.current);
        page?.addEventListener('title-toggle', later);
        page?.addEventListener('pin-button-toggle', later);
        return () => {
            window.removeEventListener('resize', measure);
            observer.disconnect();
            page?.removeEventListener('title-toggle', later);
            page?.removeEventListener('pin-button-toggle', later);
        };
    }, [fill, measure]);

    // ---- column widths (sap.ui.table ColumnResizing): drag a header edge, double-click to fit,
    // "Column Widths" static / flexible / mixed in the footer ----
    const columnWidths = useTableColumnWidths({
        tableId,
        gridActive: tableType === 'grid',
        resizableKeys: visibleColumns.filter((c) => c.key !== 'actions' && c.resizable !== false).map((c) => c.key),
        areaRef: tableAreaRef,
    });
    const { gridWidths } = columnWidths;

    // ---- grid table (AnalyticalTable) ----
    const [actionsWidth, setActionsWidth] = useState<number | null>(null);
    // ResizeObserver, not a one-off read: UI5 buttons render their shadow DOM asynchronously,
    // so at mount the cell can still be narrower than its finished buttons
    const measureActions = useCallback((el: HTMLSpanElement | null) => {
        if (!el) return;
        const update = () => {
            // + the cell's own horizontal padding (0.5rem each side) and a little slack
            const needed = Math.ceil(el.getBoundingClientRect().width) + 24;
            setActionsWidth((prev) => (prev !== null && prev >= needed ? prev : needed));
        };
        update();
        const observer = new ResizeObserver(update);
        observer.observe(el);
        return () => observer.disconnect();
    }, []);
    const sortedColumn = visibleColumns.find((c) => c.sort?.active);
    const sortBy = sortedColumn?.sort ? [{ id: sortedColumn.key, desc: sortedColumn.sort.direction === 'desc' }] : [];
    // the filters that apply: the header shows a filter icon on their columns
    const gridFilters = visibleColumns.filter((c) => c.filter?.value).map((c) => ({ id: c.key, value: c.filter?.value }));
    const anyFilter = visibleColumns.some((c) => c.filter);
    // Freeze columns (the header menu's Freeze / Unfreeze): kept with the other column settings, so a
    // column stays frozen on the next visit. The table owns the frozen set once shown — `sticky` only
    // seeds it — so the hook just records what the menu changes.
    const prefsRef = useRef(prefs);
    prefsRef.current = prefs;
    const saveFrozenRef = useRef<(frozen: string[]) => void>(() => {});
    saveFrozenRef.current = (frozen) => savePrefs({ ...prefsRef.current, frozen });
    // with the column widths' own hook (it saves a dragged width)
    const widthHooks = columnWidths.gridTableProps.tableHooks;
    const gridTableHooks = useMemo(
        () => [...widthHooks, stickyColumnsPlugin({ onStickyColumnsChange: (d) => saveFrozenRef.current(d.stickyColumns) })],
        [widthHooks],
    );
    const frozenSig = (prefs.frozen ?? []).join('|');
    const gridColumns: AnalyticalTableColumnDefinition[] = useMemo(
        () =>
            visibleColumns.map((c) => {
                // A row-action column without its own width is sized to its buttons: AnalyticalTable's
                // "Smart" width only measures text, so it sized the column to the header and clipped the
                // last button (Delete). Each cell reports its content width; the widest one wins.
                const autoFit = c.key === 'actions' && typeof c.width !== 'number';
                const userWidth = c.key === 'actions' ? undefined : gridWidths[c.key];
                const width = userWidth ?? (typeof c.width === 'number' ? c.width : autoFit && actionsWidth ? actionsWidth : undefined);
                return {
                    id: c.key,
                    accessor: () => null,
                    Header: typeof c.header === 'string' ? c.header : () => c.header,
                    headerLabel: columnLabel(c),
                    Cell: ({ row }: AnalyticalTableCellInstance) => (
                        // data-column-id-cell-text: the table's double-click auto-fit measures every visible row by it
                        <span className={styles.gridCell} data-column-id-cell-text={c.key}>
                            {autoFit ? (
                                <span ref={measureActions} style={{ display: 'inline-flex', width: 'max-content' }}>
                                    {c.render(row.original as Row)}
                                </span>
                            ) : (
                                (c.renderGrid ?? c.render)(row.original as Row)
                            )}
                        </span>
                    ),
                    // a user-set width may go below the column's own min width — down to the drag minimum
                    minWidth: userWidth !== undefined ? 48 : typeof c.minWidth === 'number' ? c.minWidth : width,
                    width,
                    hAlign: c.align === 'right' ? 'End' : c.align === 'center' ? 'Center' : 'Begin',
                    vAlign: 'Middle',
                    disableSortBy: !c.sort,
                    disableFilters: !c.filter,
                    Filter: c.filter ? GridHeaderFilter : undefined,
                    smartFilter: c.filter,
                    disableResizing: c.key === 'actions' || c.resizable === false,
                    // double-click the resizer: fit the column to its content
                    autoResizable: c.key !== 'actions' && c.resizable !== false,
                    disableDragAndDrop: c.key === 'actions',
                    sticky: frozenSig.split('|').includes(c.key) ? 'start' : undefined,
                    // the row's actions stay at the end
                    disableSticky: c.key === 'actions',
                };
            }),
        [visibleColumns, gridWidths, actionsWidth, measureActions, frozenSig],
    );
    // the grid's empty state: the same illustration as the Responsive Table's (EmptyIllustration)
    const gridNoData = useMemo(() => {
        const NoData = ({ className }: { className: string }) => (
            <div className={className} role="gridcell" style={{ display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
                <EmptyIllustration title={emptyMessage} name={emptyIllustration} />
            </div>
        );
        return NoData;
    }, [emptyMessage, emptyIllustration]);
    const rowKeys = new Set(rows.map((r) => String(getRowKey(r))));

    // AnalyticalTable keeps itself `visibility: hidden` until it has measured its own width, which on
    // a fresh page can take a moment — show a busy indicator over that blank area instead
    const [gridPainted, setGridPainted] = useState(false);
    useLayoutEffect(() => {
        const area = tableAreaRef.current;
        if (tableType !== 'grid' || !area) return;
        const check = () => {
            const root = area.querySelector<HTMLElement>('[data-component-name="AnalyticalTableContainerWithScrollbar"]')?.parentElement;
            const painted = Boolean(root) && root!.style.visibility !== 'hidden';
            setGridPainted(painted);
            return painted;
        };
        if (check()) return;
        const observer = new MutationObserver(() => {
            if (check()) observer.disconnect();
        });
        observer.observe(area, { subtree: true, childList: true, attributes: true, attributeFilter: ['style'] });
        return () => observer.disconnect();
    }, [tableType]);
    const gridFirstPaint = tableType === 'grid' && !gridPainted;

    // animateRows: replay the row entrance when a new set of rows has arrived. Two classes with the
    // same animation under different names, so switching between them restarts it — set in a layout
    // effect, so the new rows never paint before their animation starts. Removed again once it is
    // over: the grid recycles row elements while scrolling, and a fresh one would replay it.
    const rowsSignature = animateRows ? `${tableType}|${[...rowKeys].join(',')}` : '';
    const [rowsEnter, setRowsEnter] = useState<0 | 1 | 2>(0);
    // only for a set of rows not animated yet: a reload that brings back the same rows (polling,
    // a busy flip) updates them in place without replaying the entrance
    const animatedSignature = useRef<string | null>(null);
    useLayoutEffect(() => {
        if (!animateRows || busy || rowsSignature.endsWith('|') || animatedSignature.current === rowsSignature) return;
        animatedSignature.current = rowsSignature;
        setRowsEnter((phase) => (phase === 1 ? 2 : 1));
    }, [animateRows, rowsSignature, busy]);
    // its own effect: a busy flip mid-animation must not cancel the removal and leave the class on
    useEffect(() => {
        if (rowsEnter === 0) return;
        const timer = window.setTimeout(() => setRowsEnter(0), 1600);
        return () => window.clearTimeout(timer);
    }, [rowsEnter]);
    const rowsEnterClass = rowsEnter === 1 ? styles.rowsEnterA : rowsEnter === 2 ? styles.rowsEnterB : '';

    const shownCount = count ?? rows.length;
    // ---- Export / Export As… ----
    const contextExport = useContext(SmartTableExportContext);
    const exporter = exportProp ?? contextExport;
    const exportFormats = exporter?.formats?.length ? exporter.formats : (['xlsx'] as ExportFormat[]);
    const exportMenuId = `smart-table-export-${useId().replace(/[^a-zA-Z0-9-]/g, '')}`;
    const [exportMenuOpen, setExportMenuOpen] = useState(false);
    const [exportAsOpen, setExportAsOpen] = useState(false);
    const runExport = () => {
        setExportMenuOpen(false);
        exporter?.onExport(
            exportFormats[0],
            visibleColumns.map((c) => c.key),
        );
    };
    const openExportAs = () => {
        setExportMenuOpen(false);
        if (exporter?.onExportAs) exporter.onExportAs();
        else setExportAsOpen(true);
    };

    const footerNode = footer === false ? null : (footer ?? <Label>{`แสดง ${number(rows.length)} จาก ${number(shownCount)} รายการ`}</Label>);

    return (
        <div
            ref={fillRef}
            className={animateRows ? `${styles.card} ${styles.cardEnter}` : styles.card}
            style={fill && fillHeight && !gridFill ? { height: fillHeight } : undefined}
        >
            {header}

            <div className={styles.toolbar}>
                <Title level="H3" size="H5">
                    {title} ({number(shownCount)})
                </Title>
                <span className={styles.toolbarEnd}>
                    {toolbarEnd}
                    {actions}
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
                        onClick={() => (onSettings ? onSettings() : setSettingsOpen(true))}
                    />
                    {exporter && (
                        <>
                            <SplitButton
                                id={exportMenuId}
                                design="Transparent"
                                icon="excel-attachment"
                                // SplitButton has no tooltip property — the native title shows it
                                title={exporter.tooltip ?? `ส่งออก — ทุกแถวตามตัวกรอง (${number(shownCount)} รายการ)`}
                                accessibleName="ส่งออก"
                                disabled={shownCount === 0 || stale}
                                onClick={runExport}
                                onArrowClick={() => setExportMenuOpen((o) => !o)}
                            />
                            <Menu opener={exportMenuId} open={exportMenuOpen} onClose={() => setExportMenuOpen(false)}>
                                <MenuItem text="ส่งออก" onClick={runExport} />
                                <MenuItem text="ส่งออกเป็น…" onClick={openExportAs} />
                            </Menu>
                        </>
                    )}
                </span>
            </div>

            <div ref={tableAreaRef} className={`${styles.tableArea} ${rowsEnterClass}`} aria-busy={busy}>
                {stale && !busy && (
                    <div className={styles.staleOverlay}>
                        <div className={styles.staleMessage}>
                            <Text>ตัวกรองเปลี่ยนแล้ว — กด Go เพื่ออัปเดตตาราง</Text>
                            {onGo && (
                                <Button design="Emphasized" onClick={onGo}>
                                    Go
                                </Button>
                            )}
                        </div>
                    </div>
                )}
                {/* one busy look for both table types: the grid before its first paint, and any reload */}
                {(gridFirstPaint || busy) && (
                    <div className={`${styles.tableBusy} ${gridFirstPaint ? '' : styles.tableBusyDim}`} role="status">
                        <FioriBusyIndicator size="M" text={t('loadingData')} />
                    </div>
                )}
                {tableType === 'grid' ? (
                    <AnalyticalTable
                        data={rows as Record<string, unknown>[]}
                        columns={gridColumns}
                        columnOrder={visibleColumns.map((c) => c.key)}
                        {...columnWidths.gridTableProps}
                        tableHooks={gridTableHooks}
                        onColumnsReorder={(e) => {
                            const moved = e.detail.columnsNewOrder.map((c) => String(c.id)).filter((k) => allKeys.includes(k));
                            savePrefs({ ...prefs, order: [...moved, ...prefs.order.filter((k) => !moved.includes(k))] });
                        }}
                        visibleRowCountMode="Fixed"
                        visibleRows={fill ? gridRows : rows.length === 0 ? EMPTY_GRID_ROWS : Math.min(rows.length, 15)}
                        // a short page (e.g. 10 per page on a tall screen) would otherwise shrink the
                        // table to its rows and leave a blank strip under the card — pad with empty
                        // rows down to the bottom of the screen (AutoWithEmptyRows look)
                        minRows={fill ? gridRows : undefined}
                        rowHeight={gridFill ? gridRowHeight : rowHeight}
                        headerRowHeight={rowHeight}
                        scaleWidthMode={widthModes ? columnWidths.gridTableProps.scaleWidthMode : 'Smart'}
                        sortable
                        filterable={anyFilter}
                        groupable={false}
                        selectionMode={onSelectionChange ? 'Multiple' : 'None'}
                        selectionBehavior="RowSelector"
                        selectedRowIds={onSelectionChange ? Object.fromEntries((selectedKeys ?? []).map((k) => [String(k), true])) : undefined}
                        onRowSelect={
                            onSelectionChange
                                ? (e) => {
                                      // keep ticks of rows on other pages; this page's rows follow the table
                                      const kept = (selectedKeys ?? []).map(String).filter((k) => !rowKeys.has(k));
                                      const here = Object.entries(e.detail.selectedRowIds)
                                          .filter(([k, on]) => on && rowKeys.has(k))
                                          .map(([k]) => k);
                                      onSelectionChange([...kept, ...here]);
                                  }
                                : undefined
                        }
                        onRowClick={onRowClick ? (e) => onRowClick(e.detail.row.original as Row) : undefined}
                        onSort={(e) => {
                            const sort = byKey.get(String(e.detail.column.id))?.sort;
                            if (sort?.onSortDirection) sort.onSortDirection(e.detail.sortDirection as 'asc' | 'desc' | 'clear');
                            else sort?.onSort();
                        }}
                        reactTableOptions={{
                            getRowId: (row: Row) => String(getRowKey(row)),
                            manualSortBy: true,
                            // the page filters (the server) — the table only shows which columns are
                            manualFilters: true,
                            autoResetFilters: false,
                            autoResetSelectedRows: false,
                            autoResetSortBy: false,
                            // the server sorts — the header shows what the page says it sorted by
                            useControlledState: (state: Record<string, unknown>) => ({ ...state, sortBy, filters: gridFilters }),
                        }}
                        withRowHighlight={Boolean(rowHighlight)}
                        highlightField={rowHighlight ? (row) => rowHighlight(row as Row) : undefined}
                        noDataText={typeof emptyMessage === 'string' ? emptyMessage : 'ไม่มีข้อมูล'}
                        NoDataComponent={busy ? GridNoDataWhileBusy : gridNoData}
                    />
                ) : (
                    <div className={fill ? styles.responsiveScroll : undefined}>
                        <FioriResponsiveTable
                            key={columnWidths.responsiveTableProps.key}
                            variant="plain"
                            stickyHeader={fill}
                            columns={visibleColumns}
                            rows={rows}
                            getRowKey={getRowKey}
                            onRowClick={onRowClick}
                            selectedKeys={selectedKeys}
                            onSelectionChange={onSelectionChange}
                            rowClassName={rowHighlight ? (row) => HIGHLIGHT_CLASS[rowHighlight(row)] : undefined}
                            emptyMessage={emptyMessage}
                            emptyIllustration={emptyIllustration}
                            columnWidthsKey={columnWidths.responsiveTableProps.columnWidthsKey}
                            widthMode={widthModes ? columnWidths.widthMode : undefined}
                        />
                    </div>
                )}
            </div>

            {(footerNode || widthModes) && (
                <div className={styles.footer}>
                    {footerNode ?? <span />}
                    {widthModes && <ColumnWidthModeButtons value={columnWidths.widthMode} onChange={columnWidths.chooseWidthMode} />}
                </div>
            )}

            {exporter && (
                <ExportAsDialog
                    open={exportAsOpen}
                    formats={exportFormats}
                    onClose={() => setExportAsOpen(false)}
                    onExport={(format) =>
                        exporter.onExport(
                            format,
                            visibleColumns.map((c) => c.key),
                        )
                    }
                />
            )}

            <TableSettingsDialog
                open={settingsOpen}
                columns={columns.map((c) => ({ key: c.key, label: columnLabel(c), required: isRequired(c) }))}
                prefs={prefs}
                defaults={defaults}
                onClose={() => setSettingsOpen(false)}
                // the dialog sets order / shown columns: the frozen ones stay
                onSave={(next) => savePrefs({ ...next, frozen: prefs.frozen })}
                onResetWidths={columnWidths.resetWidths}
            />
        </div>
    );
}
