import type { FormDataConvertible } from '@inertiajs/core';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

import type { FioriColumnSort } from '@/components/fiori-responsive-table';

import type { SmartTableColumnFilter } from './column-header-filter';

/** what the page's controller sends back as `filters` (TableQuery::props() + its own search) */
export interface ServerTableFilters {
    search?: string;
    sort?: string;
    dir?: string;
    /** the column header filters that apply: key => value (PHP sends [] when none) */
    f?: Record<string, string> | unknown[];
}

type Params = Record<string, FormDataConvertible>;

/** drops empty values so the URL keeps only what applies */
function clean(params: Params): Params {
    const out: Params = {};
    for (const [key, value] of Object.entries(params)) {
        if (value === undefined || value === null || value === '') continue;
        if (typeof value === 'object' && !Array.isArray(value) && Object.keys(value as object).length === 0) continue;
        out[key] = value;
    }
    return out;
}

/**
 * A server-paginated SmartTable page's search, column header sort and filters (TableQuery on the
 * server): every change reloads the page's rows through `url` with search, sort, dir, f[key] and
 * the page's own `extra` params (its FilterBar filters, per_page…), back on page 1.
 *
 *     const table = useServerTable('/catalog/brands', filters);
 *     { key: 'code', header: …, sort: table.sortFor('code'), filter: table.filterFor('code', 'text') }
 */
export function useServerTable(
    url: string,
    filters: ServerTableFilters,
    extra: Params = {},
    /**
     * onBusy: told when a reload starts (true) and ends (false), e.g. for the table's loading state;
     * only: reload just these props (a partial reload)
     */
    options: { onBusy?: (busy: boolean) => void; only?: string[] } = {},
) {
    const columnFilters: Record<string, string> = filters.f && !Array.isArray(filters.f) ? filters.f : {};
    const sort = filters.sort || undefined;
    const dir: 'asc' | 'desc' = filters.dir === 'desc' ? 'desc' : 'asc';
    const [search, setSearch] = useState(filters.search ?? '');

    // the latest state for the callbacks (columns may be memoized by the page)
    const state = useRef({ search, sort, dir, columnFilters, extra, onBusy: options.onBusy, only: options.only });
    state.current = { search, sort, dir, columnFilters, extra, onBusy: options.onBusy, only: options.only };

    const load = (params: Params = {}, options: { replace?: boolean } = {}) => {
        const s = state.current;
        // a page that keeps its own search box passes `search` in extra: that one goes
        router.get(url, clean({ search: s.search, ...s.extra, sort: s.sort, dir: s.sort ? s.dir : undefined, f: s.columnFilters, ...params }), {
            preserveState: true,
            preserveScroll: true,
            replace: options.replace ?? false,
            ...(s.only ? { only: s.only } : {}),
            onStart: () => s.onBusy?.(true),
            onFinish: () => s.onBusy?.(false),
        });
    };
    const loadRef = useRef(load);
    loadRef.current = load;

    // typing in the search box: reload once it stops for a moment
    const firstRender = useRef(true);
    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timeout = setTimeout(() => loadRef.current({ page: undefined }, { replace: true }), 300);
        return () => clearTimeout(timeout);
    }, [search]);

    const sortFor = (key: string): FioriColumnSort => ({
        active: sort === key,
        direction: dir,
        onSort: () => loadRef.current({ sort: key, dir: sort === key && dir === 'asc' ? 'desc' : 'asc', page: undefined }),
        onSortDirection: (direction) =>
            loadRef.current(
                direction === 'clear' ? { sort: undefined, dir: undefined, page: undefined } : { sort: key, dir: direction, page: undefined },
            ),
    });

    const filterFor = (key: string, type: SmartTableColumnFilter['type'], options?: SmartTableColumnFilter['options']): SmartTableColumnFilter => ({
        type,
        value: columnFilters[key] ?? null,
        options,
        onChange: (value) => {
            // nothing changed (e.g. back to "contains" with an empty box): no reload
            if ((value ?? null) === (columnFilters[key] ?? null)) return;
            const next = { ...state.current.columnFilters };
            if (value) next[key] = value;
            else delete next[key];
            loadRef.current({ f: next, page: undefined });
        },
    });

    return {
        search,
        setSearch,
        sortFor,
        filterFor,
        /** the column filters and sort that apply, e.g. for an export link of the same rows */
        params: { f: columnFilters, sort, dir: sort ? dir : undefined },
        /** how many column filters apply */
        filterCount: Object.keys(columnFilters).length,
        goToPage: (page: number) => loadRef.current({ page }),
        /** reload with other params (e.g. a FilterBar filter changed), back on page 1 */
        reload: (params: Params = {}) => loadRef.current({ page: undefined, ...params }),
        clearFilters: () => loadRef.current({ f: undefined, page: undefined }),
    };
}
