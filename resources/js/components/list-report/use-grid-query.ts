import type { FioriColumnSort } from '@/components/fiori-responsive-table';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import type { SmartTableColumnFilter } from './column-header-filter';

type QueryValue = string | number | Record<string, unknown> | undefined | null;

/** a GridManager YAML column (gridConfig.columns[key]) */
interface GridConfigColumn {
    type?: string;
    sortable?: boolean;
    /** the header filter: false = none, else the widget (default: from `type`, sortable columns only) */
    header_filter?: SmartTableColumnFilter['type'] | false;
}

/** the header filter widget of a GridManager column, null: none (GridManager::headerColumns() on the server) */
export function gridHeaderFilterType(column: GridConfigColumn | undefined): SmartTableColumnFilter['type'] | null {
    if (!column || column.header_filter === false) return null;
    if (column.header_filter) return column.header_filter;
    if (!column.sortable) return null;
    switch (column.type) {
        case 'boolean':
            return 'boolean';
        case 'date':
        case 'datetime':
            return 'date';
        case 'select':
            return 'option';
        default:
            return 'text';
    }
}

/**
 * Server-side list state for a GridManager-backed index page (`?search=&sort=&dir=&page=&per_page=`):
 * debounced live search, paging, rows per page, header-click sort (asc → desc → off) and the column
 * header filters (`f[key]=value`, GridManager applies them to the YAML's columns).
 * `extra` is sent with every request (e.g. the GridFilterBar's `filters`).
 */
export function useGridQuery({
    url,
    filters,
    perPage,
    extra = {},
    sortable = () => true,
    onBusy,
}: {
    url: string;
    filters: { search?: string | null; sort?: string | null; dir?: string | null; f?: Record<string, string> | unknown[] | null };
    /** rows per page the server used (gridData.per_page) */
    perPage?: number;
    extra?: Record<string, QueryValue>;
    /** whether a column key may be sorted (e.g. gridConfig.columns[key].sortable) */
    sortable?: (key: string) => boolean;
    /** a request starts (true) / ends (false), e.g. for the table's busy state */
    onBusy?: (busy: boolean) => void;
}) {
    const [search, setSearch] = useState(filters.search ?? '');
    const sort = filters.sort || null;
    const dir: 'asc' | 'desc' = filters.dir === 'desc' ? 'desc' : 'asc';
    const columnFilters: Record<string, string> = filters.f && !Array.isArray(filters.f) ? filters.f : {};

    const visit = (over: Record<string, QueryValue> = {}, replace = false) => {
        const params: Record<string, QueryValue> = {
            search: search.trim() || undefined,
            sort: sort ?? undefined,
            dir: sort ? dir : undefined,
            per_page: perPage,
            f: Object.keys(columnFilters).length ? columnFilters : undefined,
            ...extra,
            ...over,
        };
        Object.keys(params).forEach((k) => (params[k] === undefined || params[k] === null || params[k] === '') && delete params[k]);
        router.get(url, params as Record<string, string>, {
            preserveState: true,
            preserveScroll: true,
            replace,
            onStart: () => onBusy?.(true),
            onFinish: () => onBusy?.(false),
        });
    };

    // live search, debounced — back to page 1
    const first = useRef(true);
    useEffect(() => {
        if (first.current) {
            first.current = false;
            return;
        }
        const timer = setTimeout(() => visit({ page: undefined }, true), 300);
        return () => clearTimeout(timer);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const sortFor = (key: string): FioriColumnSort | undefined =>
        sortable(key)
            ? {
                  active: sort === key,
                  direction: sort === key ? dir : 'asc',
                  onSort: () =>
                      sort !== key
                          ? visit({ sort: key, dir: 'asc' })
                          : dir === 'asc'
                            ? visit({ sort: key, dir: 'desc' })
                            : visit({ sort: undefined, dir: undefined }),
                  onSortDirection: (direction) => visit(direction === 'clear' ? { sort: undefined, dir: undefined } : { sort: key, dir: direction }),
              }
            : undefined;

    const filterFor = (
        key: string,
        type: SmartTableColumnFilter['type'] | null,
        options?: SmartTableColumnFilter['options'],
    ): SmartTableColumnFilter | undefined =>
        type
            ? {
                  type,
                  value: columnFilters[key] ?? null,
                  options,
                  onChange: (value) => {
                      if ((value ?? null) === (columnFilters[key] ?? null)) return;
                      const next = { ...columnFilters };
                      if (value) next[key] = value;
                      else delete next[key];
                      visit({ f: Object.keys(next).length ? next : undefined, page: undefined });
                  },
              }
            : undefined;

    return {
        search,
        setSearch,
        visit,
        goToPage: (page: number) => visit({ page }),
        setPerPage: (value: number) => visit({ per_page: value, page: undefined }),
        sortFor,
        filterFor,
        /** how many column filters apply */
        filterCount: Object.keys(columnFilters).length,
        /** the column filters and sort that apply, e.g. for an export link of the same rows */
        params: { f: Object.keys(columnFilters).length ? columnFilters : undefined, sort: sort ?? undefined, dir: sort ? dir : undefined },
    };
}
