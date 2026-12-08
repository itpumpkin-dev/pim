import '@ui5/webcomponents-icons/dist/business-objects-mobile.js';
import '@ui5/webcomponents-icons/dist/color-fill.js';
import '@ui5/webcomponents-icons/dist/overlay.js';
import { Label, SegmentedButton, SegmentedButtonItem, type AnalyticalTableInstance, type ReactTableHooks } from '@ui5/webcomponents-react';
import { useEffect, useMemo, useRef, useState, type RefObject } from 'react';

import { clampContentWidth, clearColumnWidths, isColumnWidthMode, measureGridContentWidths, type ColumnWidthMode } from '../table-column-resize';
import styles from './list-report.module.css';

/**
 * Column widths for a SmartTable-style card that switches between a grid table (AnalyticalTable)
 * and a responsive table (FioriResponsiveTable) — sap.ui.table's "ColumnResizing" sample:
 *  - grid: react-table keeps dragged / auto-fit widths; they are saved when a drag ends and
 *    handed back as column widths on the next visit
 *  - responsive: FioriResponsiveTable saves its own (under `pim:table-widths:smart-table:<id>`)
 *  - the "Column Widths" mode (static / flexible / mixed) lays both out again when it changes
 *
 * Everything is remembered per browser under `pim:smart-table:<tableId>:…`.
 */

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
        // private mode / storage full — lasts until reload
    }
}

export function useTableColumnWidths({
    tableId,
    gridActive,
    resizableKeys,
    areaRef,
}: {
    tableId: string;
    /** the grid table is the one on screen (its mode layout waits until it is) */
    gridActive: boolean;
    /** visible grid columns a mode may size, in display order (not the actions column) */
    resizableKeys: string[];
    /** element the grid table is rendered in — its cells are measured for static / mixed */
    areaRef: RefObject<HTMLElement | null>;
}) {
    const prefix = `pim:smart-table:${tableId}`;
    const gridWidthsKey = `${prefix}:widths`;
    const widthModeKey = `${prefix}:widthMode`;
    // the mode the saved grid widths were laid out for — a different chosen mode lays them out again
    const gridModeKey = `${prefix}:widths-mode`;
    const responsiveWidthsKey = `smart-table:${tableId}`;

    const [gridWidths, setGridWidths] = useState<Record<string, number>>(() => readStorage<Record<string, number>>(gridWidthsKey, {}));
    const [widthsVersion, setWidthsVersion] = useState(0);
    const [widthMode, setWidthMode] = useState<ColumnWidthMode>(() => {
        const saved = readStorage<unknown>(widthModeKey, null);
        return isColumnWidthMode(saved) ? saved : 'flexible';
    });
    const chooseWidthMode = (mode: ColumnWidthMode) => {
        setWidthMode(mode);
        writeStorage(widthModeKey, mode);
    };
    // nothing recorded = flexible (the default) — so a first visit keeps the widths already dragged
    const [gridAppliedMode, setGridAppliedMode] = useState<string | null>(() => readStorage<string | null>(gridModeKey, 'flexible'));

    const tableInstanceRef = useRef<AnalyticalTableInstance>(null);
    const saveGridWidthsRef = useRef<(widths: Record<string, number>) => void>(() => {});
    saveGridWidthsRef.current = (widths) => {
        const next = { ...gridWidths, ...widths };
        if (JSON.stringify(next) === JSON.stringify(gridWidths)) return;
        setGridWidths(next);
        writeStorage(gridWidthsKey, next);
    };
    const tableHooks = useMemo(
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

    // lay the grid columns out for the chosen mode (once per mode change)
    const resizableKeysRef = useRef(resizableKeys);
    resizableKeysRef.current = resizableKeys;
    useEffect(() => {
        if (!gridActive || gridAppliedMode === widthMode) return;
        const timer = window.setTimeout(() => {
            const next: Record<string, number> = {};
            const area = areaRef.current;
            if (widthMode !== 'flexible' && area) {
                const keys = resizableKeysRef.current;
                const content = measureGridContentWidths(area, keys);
                // mixed: the first column has no width, so the table gives it the room left over
                keys.forEach((key, index) => {
                    if (!(widthMode === 'mixed' && index === 0) && content[key]) next[key] = clampContentWidth(content[key]);
                });
            }
            tableInstanceRef.current?.resetResizing?.();
            setGridWidths(next);
            writeStorage(gridWidthsKey, next);
            setGridAppliedMode(widthMode);
            writeStorage(gridModeKey, widthMode);
        }, 150);
        return () => window.clearTimeout(timer);
    }, [gridActive, widthMode, gridAppliedMode, gridWidthsKey, gridModeKey, areaRef]);

    /** back to the chosen mode's own layout — every dragged width goes, in both table types */
    const resetWidths = () => {
        setGridWidths({});
        writeStorage(gridWidthsKey, {});
        setGridAppliedMode(null); // lays the chosen mode out again
        writeStorage(gridModeKey, null);
        tableInstanceRef.current?.resetResizing?.();
        clearColumnWidths(responsiveWidthsKey);
        setWidthsVersion((v) => v + 1); // remount the responsive table so it drops its widths too
    };

    return {
        widthMode,
        chooseWidthMode,
        /** saved grid width of a column (px), if any */
        gridWidths,
        resetWidths,
        /** spread onto the AnalyticalTable */
        gridTableProps: {
            tableHooks,
            tableInstance: tableInstanceRef,
            // keep the widths the user dragged when the card resizes (sidebar, window)
            retainColumnWidth: true,
            // flexible: share the width by content; static / mixed: fixed columns, the rest
            // (mixed: the first column) takes the room left
            scaleWidthMode: widthMode === 'flexible' ? ('Smart' as const) : ('Default' as const),
        },
        /** spread onto the FioriResponsiveTable (`key` remounts it on reset) */
        responsiveTableProps: { key: widthsVersion, columnWidthsKey: responsiveWidthsKey, widthMode },
    };
}

const WIDTH_MODE_BUTTONS: { mode: ColumnWidthMode; icon: string; tooltip: string }[] = [
    { mode: 'static', icon: 'color-fill', tooltip: 'คงที่ (Static) — ทุกคอลัมน์กว้างตามเนื้อหา ไม่ยืดให้เต็มตาราง' },
    { mode: 'flexible', icon: 'overlay', tooltip: 'ยืดหยุ่น (Flexible) — ทุกคอลัมน์แบ่งความกว้างตาราง ยืด/หดตามหน้าจอ' },
    { mode: 'mixed', icon: 'business-objects-mobile', tooltip: 'ผสม (Mixed) — คอลัมน์แรกยืดเต็มที่ว่าง คอลัมน์อื่นกว้างตามเนื้อหา' },
];

/** "Column Widths:" static / flexible / mixed — the footer control of sap.ui.table's ColumnResizing sample */
export function ColumnWidthModeButtons({ value, onChange }: { value: ColumnWidthMode; onChange: (mode: ColumnWidthMode) => void }) {
    return (
        <span className={styles.widthModes}>
            <Label>ความกว้างคอลัมน์:</Label>
            <SegmentedButton
                accessibleName="ความกว้างคอลัมน์"
                onSelectionChange={(e) => {
                    const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                    if (isColumnWidthMode(v)) onChange(v);
                }}
            >
                {WIDTH_MODE_BUTTONS.map((b) => (
                    <SegmentedButtonItem key={b.mode} data-value={b.mode} icon={b.icon} tooltip={b.tooltip} selected={value === b.mode} />
                ))}
            </SegmentedButton>
        </span>
    );
}
