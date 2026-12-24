import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable, type ClientTableColumn } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import { useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

const PER_PAGE = 50;

/**
 * One of the product import's tips pages (/import-export/imports/reference/*): a read-only list
 * of the codes a product file is filled with, searched and paged in the browser (the lists are a
 * few thousand rows at most, sent whole).
 */
export function ImportReferenceTable<Row>({
    tableId,
    title,
    description,
    rows,
    columns,
    searchText,
    headerFilters = {},
    getRowKey,
    filters,
    emptyMessage,
}: {
    tableId: string;
    title: string;
    description: ReactNode;
    rows: Row[];
    columns: (pageRows: Row[]) => SmartTableColumn<Row>[];
    /** the text a row is found by */
    searchText: (row: Row) => string;
    /** the columns with a header sort and filter, by column key (the filter runs before the paging) */
    headerFilters?: Record<string, ClientTableColumn<Row>>;
    getRowKey: (row: Row) => string | number;
    /** more filters, beside the search box */
    filters?: ReactNode;
    emptyMessage: string;
}) {
    const { t } = useTranslation('import_export');
    const { t: tNav } = useTranslation('nav');
    const [search, setSearch] = useState('');
    const [page, setPage] = useState(1);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('importExport'), href: '#' },
        { title: t('importsTitle'), href: '/import-export/imports' },
        { title, href: '#' },
    ];

    const filtered = useMemo(() => {
        const words = search.trim().toLowerCase().split(/\s+/).filter(Boolean);
        if (words.length === 0) return rows;
        return rows.filter((row) => {
            const text = searchText(row).toLowerCase();
            return words.every((word) => text.includes(word));
        });
        // searchText is a plain mapping of the row, the same on every render
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [rows, search]);
    const table = useClientTable(filtered, headerFilters, { onChange: () => setPage(1) });
    const lastPage = Math.max(1, Math.ceil(table.rows.length / PER_PAGE));
    const current = Math.min(page, lastPage);
    const pageRows = table.rows.slice((current - 1) * PER_PAGE, current * PER_PAGE);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={title} />
            <ListReportPage
                title={title}
                description={description}
                filterBar={
                    <SearchFilterBar
                        search={search}
                        onSearchChange={(value) => {
                            setSearch(value);
                            setPage(1);
                        }}
                        searchPlaceholder={t('referenceSearch')}
                        filters={filters}
                    />
                }
            >
                <SmartTable
                    tableId={tableId}
                    title={title}
                    count={table.rows.length}
                    columns={columns(pageRows).map((column) =>
                        headerFilters[column.key] ? { ...column, sort: table.sortFor(column.key), filter: table.filterFor(column.key) } : column,
                    )}
                    rows={pageRows}
                    getRowKey={getRowKey}
                    emptyMessage={emptyMessage}
                    toolbarEnd={<ListPager currentPage={current} lastPage={lastPage} onPageChange={setPage} />}
                />
            </ListReportPage>
        </AppLayout>
    );
}

/** A name with its code under it, the code being what goes in the file. */
export function NameWithCode({ name, code }: { name: string; code: string }) {
    return (
        <span style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem' }}>
            <span>{name}</span>
            <span style={{ fontFamily: 'var(--sapFontFamily_Monospace, monospace)', fontSize: '0.8125rem', color: 'var(--sapContent_LabelColor)' }}>
                {code}
            </span>
        </span>
    );
}

export const monoStyle = { fontFamily: 'var(--sapFontFamily_Monospace, monospace)' } as const;
