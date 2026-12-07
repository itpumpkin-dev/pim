import type { DateRangeValue, FilterValue, GridColumn } from '@/components/grid-filter-drawer';
import { DateRangePicker, FilterBarSearchIcon, FilterGroupItem, Input, Option, Select } from '@ui5/webcomponents-react';
import { useEffect, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { SmartFilterBar } from './smart-filter-bar';

const RANGE_DELIMITER = ' - ';

/** drop empty values (what the server expects — same as GridFilterDrawer's save) */
export function cleanGridFilters(values: Record<string, FilterValue>): Record<string, FilterValue> {
    const cleaned: Record<string, FilterValue> = {};
    Object.entries(values).forEach(([key, val]) => {
        if (typeof val === 'string') {
            if (val !== '') cleaned[key] = val;
        } else if (val && (val.from || val.to)) {
            cleaned[key] = val;
        }
    });
    return cleaned;
}

const signature = (values: Record<string, FilterValue>) =>
    JSON.stringify(
        Object.entries(cleanGridFilters(values))
            .sort(([a], [b]) => a.localeCompare(b))
            .map(([k, v]) => [k, typeof v === 'string' ? v : [v.from ?? '', v.to ?? '']]),
    );

/**
 * List Report FilterBar built from a grid's `gridConfig.columns` — every column flagged
 * `filterable` gets a filter field (boolean → Yes/No select, date/datetime → date range,
 * anything else → text), shown right in the page header instead of a filter dialog.
 * The search field applies live (the page debounces it); the other filters apply on Go
 * (or Enter in a text filter). `extra` adds the page's own FilterGroupItems.
 */
export function GridFilterBar({
    columns,
    value,
    onApply,
    search,
    onSearchChange,
    searchPlaceholder,
    extra,
    extraActiveCount = 0,
    t,
    id,
}: {
    /** saved views key; defaults to the page path */
    id?: string;
    columns: Record<string, GridColumn>;
    /** applied filters (from the server) */
    value: Record<string, FilterValue>;
    onApply: (filters: Record<string, FilterValue>) => void;
    search?: string;
    onSearchChange?: (value: string) => void;
    searchPlaceholder?: string;
    extra?: ReactNode;
    extraActiveCount?: number;
    /** translates the column labels (the page's namespace) */
    t: (key: string) => string;
}) {
    const { t: tGrid } = useTranslation('grid');
    const [draft, setDraft] = useState<Record<string, FilterValue>>(value);
    const valueSig = JSON.stringify(value);
    // a new server response → the bar follows what was applied
    useEffect(() => setDraft(value), [valueSig]); // eslint-disable-line react-hooks/exhaustive-deps

    const setField = (key: string, val: FilterValue) => setDraft((prev) => ({ ...prev, [key]: val }));
    const go = () => {
        if (signature(draft) !== signature(value)) onApply(cleanGridFilters(draft));
    };
    const filterable = Object.entries(columns).filter(([, column]) => column.filterable);
    const activeCount = Object.keys(cleanGridFilters(value)).length + extraActiveCount;

    return (
        <SmartFilterBar<{ search: string; filters: Record<string, FilterValue> }>
            id={id ?? window.location.pathname}
            value={{ search: search ?? '', filters: cleanGridFilters(draft) }}
            standardValue={{ search: '', filters: {} }}
            onApplyVariant={(v) => {
                setDraft(v.filters);
                onSearchChange?.(v.search);
                if (signature(v.filters) !== signature(value)) onApply(cleanGridFilters(v.filters));
            }}
            activeCount={activeCount}
            onGo={go}
            onClear={() => {
                // Clear empties the search field too — it's part of the filter bar
                // (the page's debounced search effect then reloads with it)
                setDraft({});
                if (search) onSearchChange?.('');
                if (Object.keys(cleanGridFilters(value)).length) onApply({});
            }}
            search={
                onSearchChange ? (
                    <Input
                        value={search ?? ''}
                        placeholder={searchPlaceholder}
                        accessibleName={searchPlaceholder}
                        showClearIcon
                        icon={<FilterBarSearchIcon onClick={go} />}
                        onInput={(e) => onSearchChange(e.target.value)}
                        onKeyDown={(e) => {
                            if (e.key === 'Enter') go();
                        }}
                    />
                ) : undefined
            }
        >
            {filterable.map(([key, column]) => {
                const label = t(column.label);
                if (column.type === 'boolean') {
                    const current = typeof draft[key] === 'string' ? (draft[key] as string) : '';
                    return (
                        <FilterGroupItem key={key} filterKey={key} label={label} active={current !== ''}>
                            <Select accessibleName={label} value={current} onChange={(e) => setField(key, e.detail.selectedOption.value ?? '')}>
                                <Option value="">{tGrid('filterDrawerSelect')}</Option>
                                <Option value="1">{tGrid('yes')}</Option>
                                <Option value="0">{tGrid('no')}</Option>
                            </Select>
                        </FilterGroupItem>
                    );
                }
                if (column.type === 'datetime' || column.type === 'date') {
                    const current = (typeof draft[key] === 'object' ? draft[key] : {}) as DateRangeValue;
                    const text = current.from || current.to ? `${current.from ?? current.to}${RANGE_DELIMITER}${current.to ?? current.from}` : '';
                    return (
                        <FilterGroupItem key={key} filterKey={key} label={label} active={text !== ''}>
                            <DateRangePicker
                                accessibleName={label}
                                valueFormat="yyyy-MM-dd"
                                displayFormat="yyyy-MM-dd"
                                delimiter={RANGE_DELIMITER.trim()}
                                value={text}
                                onChange={(e) => {
                                    const raw = e.detail.value.trim();
                                    if (!raw) return setField(key, {});
                                    const [from, to] = raw.split(RANGE_DELIMITER.trim()).map((s) => s.trim());
                                    setField(key, { from: from || undefined, to: to || from || undefined });
                                }}
                            />
                        </FilterGroupItem>
                    );
                }
                const current = typeof draft[key] === 'string' ? (draft[key] as string) : '';
                return (
                    <FilterGroupItem key={key} filterKey={key} label={label} active={current !== ''}>
                        <Input
                            accessibleName={label}
                            value={current}
                            showClearIcon
                            onInput={(e) => setField(key, e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter') go();
                            }}
                        />
                    </FilterGroupItem>
                );
            })}
            {extra}
        </SmartFilterBar>
    );
}
