import { useMemo, useState } from 'react';

import type { FioriColumnSort } from '@/components/fiori-responsive-table';

import { FILTER_EMPTY, FILTER_FILLED, type SmartTableColumnFilter } from './column-header-filter';

type FilterType = SmartTableColumnFilter['type'];

/** how a column's cell reads for the filter and the sort (default: row[key]) */
export interface ClientTableColumn<Row> {
    type: FilterType;
    value?: (row: Row) => unknown;
    options?: SmartTableColumnFilter['options'];
}

const isBlank = (value: unknown) =>
    value === null || value === undefined || (typeof value === 'string' && value.trim() === '') || (Array.isArray(value) && value.length === 0);

const text = (value: unknown): string => {
    if (typeof value === 'boolean') return value ? '1' : '0';
    if (Array.isArray(value)) return value.map((v) => (v === null || typeof v === 'object' ? '' : String(v))).join(' ');
    return String(value);
};

/** the local day (yyyy-mm-dd) of a date / timestamp, null when it does not read as one */
const localDay = (value: unknown): string | null => {
    const date = new Date(String(value));
    if (Number.isNaN(date.getTime())) return null;
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`;
};

/** one cell against one filter value: the rules of TableQuery's collection mode (filterRows) */
export function cellMatches(type: FilterType, cell: unknown, value: string): boolean {
    if (type !== 'date') {
        if (value === FILTER_EMPTY) return isBlank(cell);
        if (value === FILTER_FILLED) return !isBlank(cell);
    }
    switch (type) {
        case 'text':
            return !isBlank(cell) && text(cell).toLocaleLowerCase().includes(value.toLocaleLowerCase());
        case 'option':
            // a list cell: one of its values is it
            return !isBlank(cell) && (Array.isArray(cell) ? cell.some((v) => String(v) === value) : text(cell) === value);
        case 'boolean':
            return (value === '0' || value === '1') && cell !== null && cell !== undefined && Boolean(cell) === (value === '1');
        case 'date': {
            const [from = '', to = ''] = value.split('..');
            if (!from && !to) return true;
            if (isBlank(cell)) return false;
            const day = localDay(cell);
            return day !== null && (!from || day >= from) && (!to || day <= to);
        }
        default:
            return true;
    }
}

/** empty values last either way, numbers as numbers, text in natural order */
export function compareCells(x: unknown, y: unknown, dir: 'asc' | 'desc'): number {
    const xBlank = isBlank(x);
    const yBlank = isBlank(y);
    if (xBlank || yBlank) return Number(xBlank) - Number(yBlank);
    const sign = dir === 'desc' ? -1 : 1;
    const numeric = (v: unknown) =>
        typeof v === 'number' || typeof v === 'boolean' || (typeof v === 'string' && v.trim() !== '' && !Number.isNaN(Number(v)));
    if (numeric(x) && numeric(y)) return sign * (Number(x) - Number(y));
    return sign * text(x).localeCompare(text(y), undefined, { numeric: true, sensitivity: 'base' });
}

/**
 * Column header sort and filters for a SmartTable whose rows are all in the browser (not paged on the
 * server — for those, useServerTable): the same filter types and rules as the server side.
 *
 *     const table = useClientTable(rows, { code: { type: 'text' }, active: { type: 'boolean', value: (r) => r.is_active } });
 *     { key: 'code', header: …, sort: table.sortFor('code'), filter: table.filterFor('code') }
 *     <SmartTable rows={table.rows} … />
 */
export function useClientTable<Row>(
    rows: Row[],
    columns: Record<string, ClientTableColumn<Row>>,
    /** onChange: a filter or the sort changed (e.g. a paged table goes back to page 1) */
    settings: { onChange?: () => void } = {},
) {
    const [sort, setSort] = useState<{ key: string; dir: 'asc' | 'desc' } | null>(null);
    const [filters, setFilters] = useState<Record<string, string>>({});

    const cellOf = (row: Row, key: string) => {
        const column = columns[key];
        return column?.value ? column.value(row) : (row as Record<string, unknown>)[key];
    };

    const shown = useMemo(() => {
        const active = Object.entries(filters).filter(([key]) => columns[key]);
        let out =
            active.length === 0
                ? rows
                : rows.filter((row) => active.every(([key, value]) => cellMatches(columns[key].type, cellOf(row, key), value)));
        if (sort && columns[sort.key]) {
            out = [...out].sort((a, b) => compareCells(cellOf(a, sort.key), cellOf(b, sort.key), sort.dir));
        }
        return out;
        // columns is usually an inline object: its value functions read the row only
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [rows, filters, sort]);

    const sortFor = (key: string): FioriColumnSort => ({
        active: sort?.key === key,
        direction: sort?.key === key ? sort.dir : 'asc',
        onSort: () => {
            setSort(sort?.key === key && sort.dir === 'asc' ? { key, dir: 'desc' } : { key, dir: 'asc' });
            settings.onChange?.();
        },
        onSortDirection: (direction) => {
            setSort(direction === 'clear' ? null : { key, dir: direction });
            settings.onChange?.();
        },
    });

    const filterFor = (key: string, options?: SmartTableColumnFilter['options']): SmartTableColumnFilter => ({
        type: columns[key]?.type ?? 'text',
        value: filters[key] ?? null,
        options: options ?? columns[key]?.options,
        onChange: (value) => {
            setFilters((current) => {
                const next = { ...current };
                if (value) next[key] = value;
                else delete next[key];
                return next;
            });
            settings.onChange?.();
        },
    });

    return {
        /** the rows the filters keep, in the sort's order */
        rows: shown,
        sortFor,
        filterFor,
        /** how many column filters apply */
        filterCount: Object.keys(filters).length,
        clearFilters: () => setFilters({}),
    };
}
