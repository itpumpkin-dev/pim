import { FioriResponsiveTable, type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { useFioriBusy } from '@/lib/fiori-style';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/excel-attachment.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import {
    AnalyticalTable,
    Button,
    Label,
    SegmentedButton,
    SegmentedButtonItem,
    Text,
    Title,
    type AnalyticalTableCellInstance,
    type AnalyticalTableColumnDefinition,
} from '@ui5/webcomponents-react';
import { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, type ReactNode } from 'react';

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
    /** Excel export of what's shown — gets the visible column keys in order */
    onExport?: (columnKeys: string[]) => void;
    exportTooltip?: string;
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
}

const HIGHLIGHT_CLASS: Record<SmartTableCriticality, string | undefined> = {
    Negative: styles.rowNegative,
    Critical: styles.rowCritical,
    Positive: styles.rowPositive,
    Information: styles.rowInformation,
    None: undefined,
};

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
    onExport,
    exportTooltip,
    stale = false,
    onGo,
    rowHeight = 48,
    fill = true,
    minHeight = 420,
    defaultType,
    onSettings,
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

    const navigating = useInertiaNavigating();
    const busy = useFioriBusy(loading ?? navigating, 150);

    // ---- fill the screen: card height = viewport − its top ----
    const fillRef = useRef<HTMLDivElement>(null);
    const tableAreaRef = useRef<HTMLDivElement>(null);
    const [fillHeight, setFillHeight] = useState<number | null>(null);
    // grid mode shows whole rows only — the part of the card below the last row that can't
    // hold another one is taken off the card (else an empty strip sits above the footer)
    const [slack, setSlack] = useState(0);
    const measure = useCallback(() => {
        const el = fillRef.current;
        if (!el || !fill) return;
        setFillHeight(Math.max(minHeight, Math.floor(window.innerHeight - el.getBoundingClientRect().top - 16)));
        setSlack(0);
    }, [fill, minHeight]);
    useLayoutEffect(() => {
        if (!fill) return;
        measure();
        const later = () => window.setTimeout(measure, 350); // after the header collapse animation
        window.addEventListener('resize', measure);
        const page = fillRef.current?.closest('ui5-dynamic-page');
        const pageHeader = page?.querySelector('ui5-dynamic-page-header');
        const observer = pageHeader ? new ResizeObserver(measure) : null;
        if (pageHeader && observer) observer.observe(pageHeader);
        page?.addEventListener('title-toggle', later);
        page?.addEventListener('pin-button-toggle', later);
        return () => {
            window.removeEventListener('resize', measure);
            observer?.disconnect();
            page?.removeEventListener('title-toggle', later);
            page?.removeEventListener('pin-button-toggle', later);
        };
    }, [fill, measure]);

    const gridFill = fill && tableType === 'grid';
    useLayoutEffect(() => {
        setSlack(0);
        const area = tableAreaRef.current;
        if (!gridFill || !area) return;
        const content = () => area.querySelector<HTMLElement>('[data-component-name="AnalyticalTableContainerWithScrollbar"]');
        // the table recounts its rows 60 ms after a resize — measure once it has settled
        let timer = 0;
        const fit = () => {
            window.clearTimeout(timer);
            timer = window.setTimeout(() => {
                const el = content();
                if (!el) return;
                const gap = Math.floor(area.getBoundingClientRect().bottom - el.getBoundingClientRect().bottom);
                if (gap > 1) setSlack((prev) => prev + gap);
            }, 150);
        };
        const observer = new ResizeObserver(fit);
        observer.observe(area);
        const el = content();
        if (el) observer.observe(el);
        return () => {
            window.clearTimeout(timer);
            observer.disconnect();
        };
    }, [gridFill, rows.length, fillHeight]);

    // ---- grid table (AnalyticalTable) ----
    const sortedColumn = visibleColumns.find((c) => c.sort?.active);
    const sortBy = sortedColumn?.sort ? [{ id: sortedColumn.key, desc: sortedColumn.sort.direction === 'desc' }] : [];
    const gridColumns: AnalyticalTableColumnDefinition[] = visibleColumns.map((c) => ({
        id: c.key,
        accessor: () => null,
        Header: typeof c.header === 'string' ? c.header : () => c.header,
        headerLabel: columnLabel(c),
        Cell: ({ row }: AnalyticalTableCellInstance) => <span className={styles.gridCell}>{c.render(row.original as Row)}</span>,
        minWidth: typeof c.minWidth === 'number' ? c.minWidth : undefined,
        width: typeof c.width === 'number' ? c.width : undefined,
        hAlign: c.align === 'right' ? 'End' : c.align === 'center' ? 'Center' : 'Begin',
        vAlign: 'Middle',
        disableSortBy: !c.sort,
        disableResizing: c.key === 'actions',
        disableDragAndDrop: c.key === 'actions',
    }));
    const rowKeys = new Set(rows.map((r) => String(getRowKey(r))));

    const shownCount = count ?? rows.length;
    const footerNode = footer === false ? null : (footer ?? <Label>{`แสดง ${number(rows.length)} จาก ${number(shownCount)} รายการ`}</Label>);

    return (
        <div ref={fillRef} className={styles.card} style={fill && fillHeight ? { height: fillHeight - (gridFill ? slack : 0) } : undefined}>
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
                    {onExport && (
                        <Button
                            design="Transparent"
                            icon="excel-attachment"
                            tooltip={exportTooltip ?? `ส่งออก Excel — ทุกแถวตามตัวกรอง (${number(shownCount)} รายการ) เฉพาะคอลัมน์ที่แสดง`}
                            accessibleName="ส่งออก Excel"
                            disabled={shownCount === 0 || stale}
                            onClick={() => onExport(visibleColumns.map((c) => c.key))}
                        />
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
                        onColumnsReorder={(e) => {
                            const moved = e.detail.columnsNewOrder.map((c) => String(c.id)).filter((k) => allKeys.includes(k));
                            savePrefs({ ...prefs, order: [...moved, ...prefs.order.filter((k) => !moved.includes(k))] });
                        }}
                        visibleRowCountMode={fill ? 'Auto' : 'Fixed'}
                        visibleRows={fill ? undefined : Math.max(1, Math.min(rows.length, 15))}
                        style={fill ? { height: '100%' } : undefined}
                        rowHeight={rowHeight}
                        scaleWidthMode="Smart"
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
                        />
                    </div>
                )}
            </div>

            {footerNode && <div className={styles.footer}>{footerNode}</div>}

            <TableSettingsDialog
                open={settingsOpen}
                columns={columns.map((c) => ({ key: c.key, label: columnLabel(c), required: isRequired(c) }))}
                prefs={prefs}
                defaults={defaults}
                onClose={() => setSettingsOpen(false)}
                onSave={savePrefs}
            />
        </div>
    );
}
