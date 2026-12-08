import { useCallback, useEffect, useRef, useState, type PointerEvent as ReactPointerEvent } from 'react';

import styles from './table-column-resize.module.css';

/**
 * Column resizing for the UI5 Web Components `Table` — what sap.ui.table's
 * "ColumnResizing" sample does (`resizable` + `autoResizable` columns):
 *  - drag the grip on a header cell's end edge to set that column's width
 *  - double-click the grip to fit the column to its widest content
 *
 * The UI5 Table builds its grid from each `TableHeaderCell`'s `width`, so a
 * resized column is just a header cell with a fixed px width. Put a
 * `<ColumnResizer>` inside the header cell and feed `widths[key]` back into
 * that cell's `width`; `useColumnWidths(storageKey)` keeps the widths (per
 * browser, when given a key).
 */

const STORAGE_PREFIX = 'pim:table-widths:';
const MIN_WIDTH = 48;
/** auto-fit never makes a column wider than this — a long description would push every other column into the pop-in */
const AUTO_FIT_MAX = 640;

type Widths = Record<string, string>;

function readWidths(storageKey: string | undefined): Widths {
    if (!storageKey) return {};
    try {
        const raw = window.localStorage.getItem(STORAGE_PREFIX + storageKey);
        const parsed = raw ? (JSON.parse(raw) as unknown) : null;
        return parsed && typeof parsed === 'object' ? (parsed as Widths) : {};
    } catch {
        return {};
    }
}

function writeWidths(storageKey: string | undefined, widths: Widths) {
    if (!storageKey) return;
    try {
        if (Object.keys(widths).length === 0) window.localStorage.removeItem(STORAGE_PREFIX + storageKey);
        else window.localStorage.setItem(STORAGE_PREFIX + storageKey, JSON.stringify(widths));
    } catch {
        // private mode / storage full — the widths last until reload
    }
}

/** forget the widths saved under `storageKey` (a mounted table keeps its own until it remounts) */
export function clearColumnWidths(storageKey: string) {
    writeWidths(storageKey, {});
}

/** user-set column widths (CSS px strings), remembered under `pim:table-widths:<storageKey>` when a key is given */
export function useColumnWidths(storageKey?: string) {
    const [widths, setWidths] = useState<Widths>(() => readWidths(storageKey));
    useEffect(() => setWidths(readWidths(storageKey)), [storageKey]);

    const setWidth = useCallback(
        (key: string, width: string, persist = true) =>
            setWidths((prev) => {
                const next = prev[key] === width ? prev : { ...prev, [key]: width };
                // the last drag step already set this width — the drop still has to save it
                if (persist) writeWidths(storageKey, next);
                return next;
            }),
        [storageKey],
    );
    const resetWidths = useCallback(() => {
        writeWidths(storageKey, {});
        setWidths({});
    }, [storageKey]);
    const replaceWidths = useCallback(
        (next: Widths) => {
            writeWidths(storageKey, next);
            setWidths(next);
        },
        [storageKey],
    );

    return { widths, setWidth, resetWidths, replaceWidths };
}

/**
 * The "Column Widths" modes of sap.ui.table's ColumnResizing sample:
 *  - static: every column fixed to its content width — the table doesn't stretch them to fill
 *  - flexible: every column shares the table width (and follows it when the window resizes)
 *  - mixed: the first column fills the room left over, the others are fixed to their content
 */
export type ColumnWidthMode = 'static' | 'flexible' | 'mixed';

export const COLUMN_WIDTH_MODES: ColumnWidthMode[] = ['static', 'flexible', 'mixed'];

export const isColumnWidthMode = (value: unknown): value is ColumnWidthMode =>
    typeof value === 'string' && (COLUMN_WIDTH_MODES as string[]).includes(value);

/** content widths a mode fixes columns to stay within these bounds */
export const clampContentWidth = (width: number) => Math.round(Math.min(400, Math.max(64, width)));

/** the key in a width map that records which mode its widths were laid out for */
export const WIDTH_MODE_KEY = '__mode';

const px = (n: number) => `${Math.round(n)}px`;

/**
 * Content width of every header cell of a UI5 `Table` (in DOM order; 0 for a popped-in column):
 * all grid tracks become `max-content` for a moment and each header cell's width is read back.
 */
export function measureTableContentWidths(table: HTMLElement): number[] {
    const grid = table.shadowRoot?.querySelector<HTMLElement>('#table');
    const cells = Array.from(table.querySelectorAll<HTMLElement>(':scope > ui5-table-header-row > ui5-table-header-cell'));
    if (!grid) return cells.map(() => 0);
    const original = grid.style.gridTemplateColumns;
    const tracks = getComputedStyle(grid).gridTemplateColumns.split(' ');
    grid.style.gridTemplateColumns = tracks.map(() => 'max-content').join(' ');
    const widths = cells.map((cell) => Math.ceil(cell.getBoundingClientRect().width));
    grid.style.gridTemplateColumns = original;
    return widths;
}

/** width of the text/content inside `el`, even when it is cut off with an ellipsis */
function contentWidth(el: Element | null): number {
    if (!el) return 0;
    const range = document.createRange();
    range.selectNodeContents(el);
    return range.getBoundingClientRect().width;
}

/**
 * Content width of each column of an AnalyticalTable rendered inside `root`: the widest rendered
 * cell (its first child — SmartTable's cell wrapper) or the header text plus room for the sort icon.
 */
export function measureGridContentWidths(root: HTMLElement, keys: string[]): Record<string, number> {
    const result: Record<string, number> = {};
    for (const key of keys) {
        const id = CSS.escape(key);
        let widest = contentWidth(root.querySelector(`[role="columnheader"][data-column-id="${id}"] span`)) + 20;
        root.querySelectorAll(`[data-column-id-cell="${id}"]`).forEach((cell) => {
            const inner = cell.firstElementChild as HTMLElement | null;
            if (inner) widest = Math.max(widest, inner.scrollWidth);
        });
        // cell padding (0.5rem each side) + border
        result[key] = Math.ceil(widest + 18);
    }
    return result;
}

/**
 * Widest content of the column `cell` heads: momentarily turns that column's grid track into
 * `max-content` (the rows are subgrids of the table's grid, so every row counts) and reads the
 * header cell's width back. The table's next render restores its own template.
 */
function measureAutoFit(cell: HTMLElement): number | null {
    const grid = cell.closest('ui5-table')?.shadowRoot?.querySelector<HTMLElement>('#table');
    if (!grid) return null;
    const tracks = getComputedStyle(grid).gridTemplateColumns.split(' ');
    const gridLeft = grid.getBoundingClientRect().left - grid.scrollLeft;
    const cellLeft = cell.getBoundingClientRect().left - gridLeft;
    let start = 0;
    const index = tracks.findIndex((track) => {
        const hit = Math.abs(start - cellLeft) < 2;
        start += parseFloat(track) || 0;
        return hit;
    });
    if (index < 0) return null;

    const original = grid.style.gridTemplateColumns;
    grid.style.gridTemplateColumns = tracks.map((track, i) => (i === index ? 'max-content' : track)).join(' ');
    const width = cell.getBoundingClientRect().width;
    grid.style.gridTemplateColumns = original;
    return width;
}

export function ColumnResizer({
    onResize,
    minWidth = MIN_WIDTH,
    label = 'ปรับความกว้างคอลัมน์ (ลาก / ดับเบิลคลิกเพื่อพอดีเนื้อหา)',
}: {
    /** new width as a CSS px string; `done` is false while dragging and true once the drag (or auto-fit) ends */
    onResize: (width: string, done: boolean) => void;
    minWidth?: number;
    label?: string;
}) {
    const ref = useRef<HTMLSpanElement>(null);
    const drag = useRef<{ startX: number; startWidth: number; width: number } | null>(null);
    const [active, setActive] = useState(false);

    // the grip sits on the header cell's padding edge: the cell must be its containing block,
    // and UI5 clips a cell's overflow at its content box — clip at the padding box instead
    useEffect(() => {
        const cell = ref.current?.parentElement;
        if (!cell) return;
        cell.style.position = 'relative';
        cell.style.overflowClipMargin = 'padding-box';
    }, []);

    const cellOf = () => ref.current?.closest<HTMLElement>('ui5-table-header-cell') ?? ref.current?.parentElement ?? null;

    // a drag cut short by unmount (e.g. the table switched type) mustn't leave the page in resize mode
    useEffect(() => () => document.body.classList.remove('pim-col-resizing'), []);

    const onPointerDown = (event: ReactPointerEvent<HTMLSpanElement>) => {
        if (event.button !== 0) return;
        const cell = cellOf();
        if (!cell) return;
        event.preventDefault();
        event.stopPropagation();
        const startWidth = cell.getBoundingClientRect().width;
        drag.current = { startX: event.clientX, startWidth, width: startWidth };
        event.currentTarget.setPointerCapture(event.pointerId);
        document.body.classList.add('pim-col-resizing');
        setActive(true);
    };
    const onPointerMove = (event: ReactPointerEvent<HTMLSpanElement>) => {
        const d = drag.current;
        if (!d) return;
        const rtl = getComputedStyle(event.currentTarget).direction === 'rtl';
        const delta = (event.clientX - d.startX) * (rtl ? -1 : 1);
        d.width = Math.max(minWidth, d.startWidth + delta);
        onResize(px(d.width), false);
    };
    const endDrag = (event: ReactPointerEvent<HTMLSpanElement>) => {
        const d = drag.current;
        if (!d) return;
        drag.current = null;
        if (event.currentTarget.hasPointerCapture(event.pointerId)) event.currentTarget.releasePointerCapture(event.pointerId);
        document.body.classList.remove('pim-col-resizing');
        setActive(false);
        if (Math.abs(d.width - d.startWidth) >= 1) onResize(px(d.width), true);
    };
    const onDoubleClick = () => {
        const cell = cellOf();
        const width = cell && measureAutoFit(cell);
        if (width) onResize(px(Math.min(AUTO_FIT_MAX, Math.max(minWidth, Math.ceil(width) + 2))), true);
    };

    return (
        <span
            ref={ref}
            role="separator"
            aria-orientation="vertical"
            aria-label={label}
            title={label}
            className={[styles.resizer, active ? styles.active : ''].filter(Boolean).join(' ')}
            onPointerDown={onPointerDown}
            onPointerMove={onPointerMove}
            onPointerUp={endDrag}
            onPointerCancel={endDrag}
            onDoubleClick={onDoubleClick}
            // keep the header's own click (sort) and keyboard handling out of it
            onClick={(event) => event.stopPropagation()}
            onKeyDown={(event) => event.stopPropagation()}
        />
    );
}
