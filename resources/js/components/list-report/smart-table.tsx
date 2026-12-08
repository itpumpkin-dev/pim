import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { useFioriBusy } from '@/lib/fiori-style';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/business-objects-mobile.js';
import '@ui5/webcomponents-icons/dist/color-fill.js';
import '@ui5/webcomponents-icons/dist/overlay.js';
import '@ui5/webcomponents-icons/dist/excel-attachment.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import {
    AnalyticalTable,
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
    type AnalyticalTableInstance,
    type ReactTableHooks,
} from '@ui5/webcomponents-react';
import { createContext, useCallback, useContext, useEffect, useId, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';

import {
    clampContentWidth,
    clearColumnWidths,
    isColumnWidthMode,
    measureGridContentWidths,
    type ColumnWidthMode,
} from '../table-column-resize';
import { ExportAsDialog, type ExportFormat } from './export-as-dialog';
import styles from './list-report.module.css';
import { TableSettingsDialog, type TableColumnPrefs } from './table-settings-dialog';

export type SmartTableCriticality = 'Negative' | 'Critical' | 'Positive' | 'Information' | 'None';
export type SmartTableType = 'grid' | 'responsive';

export interface SmartTableColumn<Row> extends FioriResponsiveColumn<Row> {
    /** can't be hidden in Table Settings — defaults to `priority === 'always'` (the row's identity / its actions) */
    required?: boolean;
    /** hidden until the user turns it on in Table Settings */
    defaultHidden?: boolean;
    /** name shown in Table Settings when `header` isn't plain text */
    settingsLabel?: string;
}

export type { ExportFormat as SmartTableExportFormat };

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
    emptyMessage?: ReactNode;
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
}

const WIDTH_MODE_BUTTONS: { mode: ColumnWidthMode; icon: string; tooltip: string }[] = [
    { mode: 'static', icon: 'color-fill', tooltip: 'คงที่ (Static) — ทุกคอลัมน์กว้างตามเนื้อหา ไม่ยืดให้เต็มตาราง' },
    { mode: 'flexible', icon: 'overlay', tooltip: 'ยืดหยุ่น (Flexible) — ทุกคอลัมน์แบ่งความกว้างตาราง ยืด/หดตามหน้าจอ' },
    { mode: 'mixed', icon: 'business-objects-mobile', tooltip: 'ผสม (Mixed) — คอลัมน์แรกยืดเต็มที่ว่าง คอลัมน์อื่นกว้างตามเนื้อหา' },
];

const HIGHLIGHT_CLASS: Record<SmartTableCriticality, string | undefined> = {
    Negative: styles.rowNegative,
    Critical: styles.rowCritical,
    Positive: styles.rowPositive,
    Information: styles.rowInformation,
    None: undefined,
};

/** room kept under the grid rows for a horizontal scrollbar */
const GRID_SCROLLBAR_RESERVE = 16;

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
            if (event.detail.visit.only.length === 0) setNavigating(true);
        });
        const offFinish = router.on('finish', () => setNavigating(false));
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
    fill = true,
    minHeight = 420,
    defaultType,
    onSettings,
    widthModes = true,
}: SmartTableProps<Row>) {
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

    const byKey = new Map(columns.map((c) => [c.key, c]));
    const visibleColumns = prefs.order
        .map((k) => byKey.get(k))
        .filter(
            (c): c is SmartTableColumn<Row> =>
                Boolean(c) && (isRequired(c as SmartTableColumn<Row>) || !prefs.hidden.includes((c as SmartTableColumn<Row>).key)),
        );

    // ---- column widths (sap.ui.table ColumnResizing): drag a header edge, double-click to fit ----
    // grid: react-table keeps the widths; we save them when a drag / auto-fit ends and hand them
    // back as column widths on the next visit. responsive: FioriResponsiveTable saves its own.
    const gridWidthsKey = `pim:smart-table:${tableId}:widths`;
    const [gridWidths, setGridWidths] = useState<Record<string, number>>(() => readStorage<Record<string, number>>(gridWidthsKey, {}));
    const [widthsVersion, setWidthsVersion] = useState(0);
    const widthModeKey = `pim:smart-table:${tableId}:widthMode`;
    const [widthMode, setWidthMode] = useState<ColumnWidthMode>(() => {
        const saved = readStorage<unknown>(widthModeKey, null);
        return isColumnWidthMode(saved) ? saved : 'flexible';
    });
    const chooseWidthMode = (mode: ColumnWidthMode) => {
        setWidthMode(mode);
        writeStorage(widthModeKey, mode);
    };
    // the mode the saved grid widths were laid out for — a different chosen mode lays them out again
    const gridModeKey = `pim:smart-table:${tableId}:widths-mode`;
    // nothing recorded = flexible (the default) — so a first visit keeps the widths already dragged
    const [gridAppliedMode, setGridAppliedMode] = useState<string | null>(() => readStorage<string | null>(gridModeKey, 'flexible'));
    const gridInstanceRef = useRef<AnalyticalTableInstance>(null);
    const saveGridWidthsRef = useRef<(widths: Record<string, number>) => void>(() => {});
    saveGridWidthsRef.current = (widths) => {
        const next = { ...gridWidths, ...widths };
        if (JSON.stringify(next) === JSON.stringify(gridWidths)) return;
        setGridWidths(next);
        writeStorage(gridWidthsKey, next);
    };
    const gridTableHooks = useMemo(
        () => [
            (hooks: ReactTableHooks) => {
                hooks.useInstance.push((instance: AnalyticalTableInstance) => {
                    const resizing = instance.state.columnResizing as
                        | { columnWidths?: Record<string, number>; isResizingColumn?: string | null }
                        | undefined;
                    const columnWidths = resizing?.columnWidths;
                    const busyResizing = Boolean(resizing?.isResizingColumn);
                    // a plugin hook — runs on every table render, always in the same order
                    // eslint-disable-next-line react-hooks/rules-of-hooks
                    useEffect(() => {
                        if (!busyResizing && columnWidths && Object.keys(columnWidths).length > 0) {
                            saveGridWidthsRef.current(
                                Object.fromEntries(Object.entries(columnWidths).map(([key, width]) => [key, Math.round(width)])),
                            );
                        }
                    }, [busyResizing, columnWidths]);
                });
            },
        ],
        [],
    );
    const resetColumnWidths = () => {
        setGridWidths({});
        writeStorage(gridWidthsKey, {});
        setGridAppliedMode(null); // lays the chosen mode out again
        writeStorage(gridModeKey, null);
        gridInstanceRef.current?.resetResizing?.();
        clearColumnWidths(`smart-table:${tableId}`);
        setWidthsVersion((v) => v + 1); // remount the responsive table so it drops its widths too
    };

    const navigating = useInertiaNavigating();
    const busy = useFioriBusy(loading ?? navigating, 150);

    // ---- fill the screen: card height = viewport − its top ----
    // Responsive mode: the card gets that height and the rows scroll inside it.
    // Grid mode: we count the rows that fit and give the table exactly that many (Fixed), so the
    // card ends at the last row — no empty strip, and no feedback loop with the table's own
    // row counting (which made the bottom flicker while the page header animated).
    const fillRef = useRef<HTMLDivElement>(null);
    const tableAreaRef = useRef<HTMLDivElement>(null);
    const [fillHeight, setFillHeight] = useState<number | null>(null);
    const [gridRows, setGridRows] = useState(10);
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
            setGridRows(Math.max(3, Math.floor((height - chrome - rowHeight - GRID_SCROLLBAR_RESERVE) / rowHeight)));
        }
    }, [fill, minHeight, rowHeight]);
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
    const gridColumns: AnalyticalTableColumnDefinition[] = visibleColumns.map((c) => {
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
                        c.render(row.original as Row)
                    )}
                </span>
            ),
            // a user-set width may go below the column's own min width — down to the drag minimum
            minWidth: userWidth !== undefined ? 48 : typeof c.minWidth === 'number' ? c.minWidth : width,
            width,
            hAlign: c.align === 'right' ? 'End' : c.align === 'center' ? 'Center' : 'Begin',
            vAlign: 'Middle',
            disableSortBy: !c.sort,
            disableResizing: c.key === 'actions' || c.resizable === false,
            // double-click the resizer: fit the column to its content
            autoResizable: c.key !== 'actions' && c.resizable !== false,
            disableDragAndDrop: c.key === 'actions',
        };
    });
    const rowKeys = new Set(rows.map((r) => String(getRowKey(r))));

    // lay the grid columns out for the chosen "Column Widths" mode (once per mode change)
    const resizableGridKeys = visibleColumns.filter((c) => c.key !== 'actions' && c.resizable !== false).map((c) => c.key);
    const resizableGridKeysRef = useRef(resizableGridKeys);
    resizableGridKeysRef.current = resizableGridKeys;
    useEffect(() => {
        if (tableType !== 'grid' || gridAppliedMode === widthMode) return;
        const timer = window.setTimeout(() => {
            const next: Record<string, number> = {};
            const area = tableAreaRef.current;
            if (widthMode !== 'flexible' && area) {
                const keys = resizableGridKeysRef.current;
                const content = measureGridContentWidths(area, keys);
                // mixed: the first column has no width, so the table gives it the room left over
                keys.forEach((key, index) => {
                    if (!(widthMode === 'mixed' && index === 0) && content[key]) next[key] = clampContentWidth(content[key]);
                });
            }
            gridInstanceRef.current?.resetResizing?.();
            setGridWidths(next);
            writeStorage(gridWidthsKey, next);
            setGridAppliedMode(widthMode);
            writeStorage(gridModeKey, widthMode);
        }, 150);
        return () => window.clearTimeout(timer);
    }, [tableType, widthMode, gridAppliedMode, gridWidthsKey, gridModeKey]);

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
        <div ref={fillRef} className={styles.card} style={fill && fillHeight && !gridFill ? { height: fillHeight } : undefined}>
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

            <div ref={tableAreaRef} className={styles.tableArea} aria-busy={busy}>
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
                {tableType === 'grid' ? (
                    <AnalyticalTable
                        data={rows as Record<string, unknown>[]}
                        columns={gridColumns}
                        columnOrder={visibleColumns.map((c) => c.key)}
                        tableHooks={gridTableHooks}
                        tableInstance={gridInstanceRef}
                        // keep the widths the user dragged when the card resizes (sidebar, window)
                        retainColumnWidth
                        onColumnsReorder={(e) => {
                            const moved = e.detail.columnsNewOrder.map((c) => String(c.id)).filter((k) => allKeys.includes(k));
                            savePrefs({ ...prefs, order: [...moved, ...prefs.order.filter((k) => !moved.includes(k))] });
                        }}
                        visibleRowCountMode="Fixed"
                        visibleRows={fill ? gridRows : Math.max(1, Math.min(rows.length, 15))}
                        // a short page (e.g. 10 per page on a tall screen) would otherwise shrink the
                        // table to its rows and leave a blank strip under the card — pad with empty
                        // rows down to the bottom of the screen (AutoWithEmptyRows look)
                        minRows={fill ? gridRows : undefined}
                        rowHeight={rowHeight}
                        // flexible: share the width by content; static / mixed: fixed columns, the rest
                        // (mixed: the first column) takes the room left
                        scaleWidthMode={widthModes && widthMode !== 'flexible' ? 'Default' : 'Smart'}
                        sortable
                        filterable={false}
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
                        onSort={(e) => byKey.get(String(e.detail.column.id))?.sort?.onSort()}
                        reactTableOptions={{
                            getRowId: (row: Row) => String(getRowKey(row)),
                            manualSortBy: true,
                            autoResetSelectedRows: false,
                            autoResetSortBy: false,
                            // the server sorts — the header shows what the page says it sorted by
                            useControlledState: (state: Record<string, unknown>) => ({ ...state, sortBy }),
                        }}
                        withRowHighlight={Boolean(rowHighlight)}
                        highlightField={rowHighlight ? (row) => rowHighlight(row as Row) : undefined}
                        loading={busy}
                        noDataText={typeof emptyMessage === 'string' ? emptyMessage : 'ไม่มีข้อมูล'}
                    />
                ) : (
                    <div className={fill ? styles.responsiveScroll : undefined}>
                        <FioriResponsiveTable
                            key={widthsVersion}
                            variant="plain"
                            stickyHeader={fill}
                            columns={visibleColumns}
                            rows={rows}
                            getRowKey={getRowKey}
                            onRowClick={onRowClick}
                            selectedKeys={selectedKeys}
                            onSelectionChange={onSelectionChange}
                            rowClassName={rowHighlight ? (row) => HIGHLIGHT_CLASS[rowHighlight(row)] : undefined}
                            loading={busy}
                            loadingDelay={0}
                            emptyMessage={emptyMessage}
                            columnWidthsKey={`smart-table:${tableId}`}
                            widthMode={widthModes ? widthMode : undefined}
                        />
                    </div>
                )}
            </div>

            {(footerNode || widthModes) && (
                <div className={styles.footer}>
                    {footerNode ?? <span />}
                    {widthModes && (
                        <span className={styles.widthModes}>
                            <Label>ความกว้างคอลัมน์:</Label>
                            <SegmentedButton
                                accessibleName="ความกว้างคอลัมน์"
                                onSelectionChange={(e) => {
                                    const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                                    if (isColumnWidthMode(v)) chooseWidthMode(v);
                                }}
                            >
                                {WIDTH_MODE_BUTTONS.map((b) => (
                                    <SegmentedButtonItem
                                        key={b.mode}
                                        data-value={b.mode}
                                        icon={b.icon}
                                        tooltip={b.tooltip}
                                        selected={widthMode === b.mode}
                                    />
                                ))}
                            </SegmentedButton>
                        </span>
                    )}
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
                onSave={savePrefs}
                onResetWidths={resetColumnWidths}
            />
        </div>
    );
}
