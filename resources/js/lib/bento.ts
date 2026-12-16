/**
 * Generic bento-grid packing: places weighted w×h cells into the fewest rows possible
 * for a given column count, then reports the exact rectangles still empty so callers
 * can fill them. Column/row units are grid cells, not pixels.
 */

export type BentoSize = { w: number; h: number };
export type BentoItem<T> = BentoSize & { weight: number; data: T };
export type PlacedBentoItem<T> = BentoItem<T> & { x: number; y: number };
export type BentoGap = BentoSize & { x: number; y: number };

type Grid = boolean[][];

function occupy(grid: Grid, cols: number, x: number, y: number, w: number, h: number) {
    for (let r = y; r < y + h; r++) {
        if (!grid[r]) grid[r] = new Array(cols).fill(false);
        for (let c = x; c < x + w; c++) grid[r][c] = true;
    }
}

export function packBento<T>(items: BentoItem<T>[], cols: number): { placed: PlacedBentoItem<T>[]; grid: Grid } {
    const grid: Grid = [];
    const placed: PlacedBentoItem<T>[] = [];

    const isFree = (x: number, y: number, w: number, h: number) => {
        if (x + w > cols) return false;
        for (let r = y; r < y + h; r++) {
            for (let c = x; c < x + w; c++) {
                if (grid[r]?.[c]) return false;
            }
        }
        return true;
    };

    const sorted = [...items].sort((a, b) => (b.weight !== a.weight ? b.weight - a.weight : b.w * b.h - a.w * a.h));

    for (const item of sorted) {
        let placedItem = false;
        for (let y = 0; y < 400 && !placedItem; y++) {
            for (let x = 0; x <= cols - item.w && !placedItem; x++) {
                if (isFree(x, y, item.w, item.h)) {
                    occupy(grid, cols, x, y, item.w, item.h);
                    placed.push({ ...item, x, y });
                    placedItem = true;
                }
            }
        }
    }
    return { placed, grid };
}

/**
 * Grows placed tiles into the holes the packing left (up to row maxY), so the grid fills with real
 * tiles instead of blank fillers. For each hole (a maximal free rectangle) a tile on its left /
 * right whose rows lie within the hole's rows widens into it, or a tile above / below whose
 * columns lie within the hole's columns gets taller — the neighbour with the longest shared edge
 * wins. Holes no neighbour fits stay free (findBentoGaps reports them). Returns new items and the
 * grid they occupy; the input is not changed.
 */
export function absorbBentoGaps<T>(placed: PlacedBentoItem<T>[], cols: number, maxY: number): { placed: PlacedBentoItem<T>[]; grid: Grid } {
    const items = placed.map((p) => ({ ...p }));
    const buildGrid = () => {
        const g: Grid = [];
        for (let r = 0; r < maxY; r++) g[r] = new Array(cols).fill(false);
        items.forEach((p) => occupy(g, cols, p.x, p.y, p.w, p.h));
        return g;
    };

    const grow = (x: number, y: number, w: number, h: number): boolean => {
        const rowsInside = (p: PlacedBentoItem<T>) => p.y >= y && p.y + p.h <= y + h;
        const colsInside = (p: PlacedBentoItem<T>) => p.x >= x && p.x + p.w <= x + w;
        const options: { edge: number; apply: () => void }[] = [];
        for (const p of items) {
            if (p.x + p.w === x && rowsInside(p)) options.push({ edge: p.h, apply: () => (p.w += w) });
            if (p.x === x + w && rowsInside(p)) options.push({ edge: p.h, apply: () => ((p.x = x), (p.w += w)) });
            if (p.y + p.h === y && colsInside(p)) options.push({ edge: p.w, apply: () => (p.h += h) });
            if (p.y === y + h && colsInside(p)) options.push({ edge: p.w, apply: () => ((p.y = y), (p.h += h)) });
        }
        if (options.length === 0) return false;
        options.sort((a, b) => b.edge - a.edge)[0].apply();
        return true;
    };

    // one growth per pass (each changes the holes); every growth fills free cells, so this ends
    for (let pass = 0; pass < 200; pass++) {
        const grid = buildGrid();
        let grown = false;
        for (let y = 0; y < maxY && !grown; y++) {
            for (let x = 0; x < cols && !grown; x++) {
                if (grid[y][x]) continue;
                let w = 0;
                while (x + w < cols && !grid[y][x + w]) w++;
                let h = 0;
                while (y + h < maxY && grid[y + h].slice(x, x + w).every((cell) => !cell)) h++;
                if (grow(x, y, w, h)) grown = true;
                else occupy(grid, cols, x, y, w, h); // no taker: skip this hole in this pass
            }
        }
        if (!grown) break;
    }
    return { placed: items, grid: buildGrid() };
}

/** breaks a w×h rectangle into ≤3×3 blocks, largest-first, so gap fillers stay a sane size */
function splitRect(w: number, h: number): BentoSize[][] {
    const rows: BentoSize[][] = [];
    let remH = h;
    while (remH > 0) {
        const rowH = remH >= 3 ? (remH === 4 ? 2 : Math.min(3, remH)) : remH;
        const row: BentoSize[] = [];
        let remW = w;
        while (remW > 0) {
            const colW = remW >= 3 ? (remW === 4 ? 2 : Math.min(3, remW)) : remW;
            row.push({ w: colW, h: rowH });
            remW -= colW;
        }
        rows.push(row);
        remH -= rowH;
    }
    return rows;
}

/** finds every empty rectangle up to row maxY and reports it as one or more filler blocks */
export function findBentoGaps(grid: Grid, cols: number, maxY: number): BentoGap[] {
    const gaps: BentoGap[] = [];

    const findRect = (x: number, y: number) => {
        let maxW = 0;
        while (x + maxW < cols && !grid[y]?.[x + maxW]) maxW++;
        let h = 0;
        while (y + h < maxY) {
            let rowOk = true;
            for (let dx = 0; dx < maxW; dx++) {
                if (grid[y + h]?.[x + dx]) {
                    rowOk = false;
                    break;
                }
            }
            if (!rowOk) break;
            h++;
        }
        return { w: maxW, h };
    };

    for (let y = 0; y < maxY; y++) {
        for (let x = 0; x < cols; x++) {
            if (grid[y]?.[x]) continue;
            const { w, h } = findRect(x, y);
            if (w === 0 || h === 0) continue;

            let cy = 0;
            for (const row of splitRect(w, h)) {
                let cx = 0;
                for (const block of row) {
                    gaps.push({ x: x + cx, y: y + cy, w: block.w, h: block.h });
                    occupy(grid, cols, x + cx, y + cy, block.w, block.h);
                    cx += block.w;
                }
                cy += row[0].h;
            }
        }
    }
    return gaps;
}

export function computeBentoLayout(width: number): { cols: number; rowH: number } {
    if (width >= 1100) return { cols: 12, rowH: 90 };
    if (width >= 850) return { cols: 10, rowH: 84 };
    if (width >= 650) return { cols: 8, rowH: 78 };
    if (width >= 480) return { cols: 6, rowH: 74 };
    if (width >= 360) return { cols: 4, rowH: 70 };
    return { cols: 2, rowH: 90 };
}

/** clamps each item's width to the current column count, adjusting height so it doesn't shrink to nothing */
export function scaleBentoItems<T>(
    items: BentoItem<T>[],
    targetCols: number,
    heightAtNarrow?: (item: BentoItem<T>) => number | undefined,
): BentoItem<T>[] {
    return items.map((item) => {
        let { w, h } = item;
        if (w > targetCols) {
            const scale = targetCols / w;
            w = targetCols;
            h = Math.max(h, Math.ceil((item.h / scale) * 0.7));
        }
        if (targetCols <= 4 && w >= 3) {
            w = Math.min(w, targetCols);
        }
        if (targetCols === 2) {
            w = item.w >= 3 ? 2 : Math.min(item.w, 2);
            h = heightAtNarrow?.(item) ?? h;
        }
        return { ...item, w, h };
    });
}

export function gridArea(x: number, y: number, w: number, h: number) {
    return { gridColumn: `${x + 1} / span ${w}`, gridRow: `${y + 1} / span ${h}` };
}

/**
 * Two-tone colouring for flat tiles: tiles that share an edge get different
 * tones wherever possible (greedy, in placement order), so a gap-less grid
 * still reads as separate tiles. Returns 0 / 1 per rect, same order.
 */
export function assignBentoTones(rects: { x: number; y: number; w: number; h: number }[]): (0 | 1)[] {
    const overlaps = (a0: number, a1: number, b0: number, b1: number) => a0 < b1 && b0 < a1;
    const touches = (a: (typeof rects)[number], b: (typeof rects)[number]) =>
        ((a.x + a.w === b.x || b.x + b.w === a.x) && overlaps(a.y, a.y + a.h, b.y, b.y + b.h)) ||
        ((a.y + a.h === b.y || b.y + b.h === a.y) && overlaps(a.x, a.x + a.w, b.x, b.x + b.w));

    const tones: (0 | 1)[] = [];
    rects.forEach((rect, i) => {
        const clash = [0, 0];
        for (let j = 0; j < i; j++) {
            if (touches(rect, rects[j])) clash[tones[j]] += 1;
        }
        tones.push(clash[0] === clash[1] ? ((i % 2) as 0 | 1) : clash[0] < clash[1] ? 0 : 1);
    });
    return tones;
}
