import type { FioriColumnSort } from '@/components/fiori-responsive-table';
import { router } from '@inertiajs/react';
import { useEffect, useRef, useState } from 'react';

type QueryValue = string | number | Record<string, unknown> | undefined | null;

/**
 * Server-side list state for a GridManager-backed index page (`?search=&sort=&dir=&page=&per_page=`):
 * debounced live search, paging, rows per page and header-click sort (asc → desc → off).
 * `extra` is sent with every request (e.g. the GridFilterBar's `filters`).
 */
export function useGridQuery({
    url,
    filters,
    perPage,
    extra = {},
    sortable = () => true,
}: {
    url: string;
    filters: { search?: string | null; sort?: string | null; dir?: string | null };
    /** rows per page the server used (gridData.per_page) */
    perPage?: number;
    extra?: Record<string, QueryValue>;
    /** whether a column key may be sorted (e.g. gridConfig.columns[key].sortable) */
    sortable?: (key: string) => boolean;
}) {
    const [search, setSearch] = useState(filters.search ?? '');
    const sort = filters.sort || null;
    const dir: 'asc' | 'desc' = filters.dir === 'desc' ? 'desc' : 'asc';

    const visit = (over: Record<string, QueryValue> = {}, replace = false) => {
        const params: Record<string, QueryValue> = {
            search: search.trim() || undefined,
            sort: sort ?? undefined,
            dir: sort ? dir : undefined,
            per_page: perPage,
            ...extra,
            ...over,
        };
        Object.keys(params).forEach((k) => (params[k] === undefined || params[k] === null || params[k] === '') && delete params[k]);
        router.get(url, params as Record<string, string>, { preserveState: true, preserveScroll: true, replace });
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
              }
            : undefined;

    return {
        search,
        setSearch,
        visit,
        goToPage: (page: number) => visit({ page }),
        setPerPage: (value: number) => visit({ per_page: value, page: undefined }),
        sortFor,
    };
}
