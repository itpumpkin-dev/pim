import { FilterBarSearchIcon, Input } from '@ui5/webcomponents-react';
import type { ReactNode } from 'react';

import { SmartFilterBar } from './smart-filter-bar';

type VariantValue = Record<string, unknown>;

export interface SearchFilterBarProps {
    /** saved views key; defaults to the page path */
    id?: string;
    search?: string;
    onSearchChange?: (value: string) => void;
    searchPlaceholder?: string;
    /** FilterGroupItem elements — the page's other filters */
    filters?: ReactNode;
    /** how many filters (besides search) hold a value — shown on the "ตัวกรอง" button */
    activeCount?: number;
    /** "Go" — apply now (search is applied live anyway); hidden when not given */
    onGo?: () => void;
    /** "Clear" — empty every filter; hidden when not given */
    onClear?: () => void;
    /**
     * what a saved view stores besides `search` (the page's own filters) and how to put it back;
     * without these a view only keeps the search text
     */
    variantValue?: VariantValue;
    variantStandard?: VariantValue;
    onApplyVariant?: (value: VariantValue) => void;
    /** @deprecated the row count now sits in the SmartTable title */
    resultsLabel?: ReactNode;
}

/**
 * The SmartFilterBar of a list page: saved views + a search field (applied live, the page
 * debounces it) plus optional FilterGroupItem filters, Go and Clear.
 */
export function SearchFilterBar({
    id,
    search,
    onSearchChange,
    searchPlaceholder,
    filters,
    activeCount,
    onGo,
    onClear,
    variantValue,
    variantStandard,
    onApplyVariant,
}: SearchFilterBarProps) {
    return (
        <SmartFilterBar<VariantValue>
            id={id ?? window.location.pathname}
            value={{ ...variantValue, search: search ?? '' }}
            standardValue={{ ...variantStandard, search: '' }}
            onApplyVariant={(v) => {
                const { search: s, ...rest } = v;
                onSearchChange?.(typeof s === 'string' ? s : '');
                onApplyVariant?.(rest);
            }}
            activeCount={activeCount}
            onGo={onGo}
            onClear={onClear}
            search={
                onSearchChange ? (
                    <Input
                        value={search ?? ''}
                        placeholder={searchPlaceholder}
                        accessibleName={searchPlaceholder}
                        showClearIcon
                        icon={onGo ? <FilterBarSearchIcon onClick={onGo} /> : undefined}
                        onInput={(e) => onSearchChange(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') onGo?.();
                        }}
                    />
                ) : undefined
            }
        >
            {filters}
        </SmartFilterBar>
    );
}
