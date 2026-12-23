import { ComboBox, ComboBoxItem, DatePicker, Input, Option, Select } from '@ui5/webcomponents-react';
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

/** a filter value: the column has no value / has one (WorkGridColumnQuery::EMPTY / FILLED) */
export const FILTER_EMPTY = '__empty__';
export const FILTER_FILLED = '__filled__';

/**
 * A SmartTable column's header filter (the grid table's column header popover): the page keeps
 * the value (usually in the URL, the server filtering every row) and gets the new one on change.
 *  - text: "contains"; option: one of `options`; boolean: yes / no; presence: only empty / not empty;
 *  - date: "from..to" (Y-m-d, either end may be left out);
 *  - every type but date also takes FILTER_EMPTY / FILTER_FILLED.
 */
export interface SmartTableColumnFilter {
    type: 'text' | 'option' | 'boolean' | 'presence' | 'date';
    /** the filter that applies, null: none */
    value: string | null;
    options?: { value: string; label: string }[];
    /** option: fetch `options` as the filter opens (the page caches them) */
    loadOptions?: () => Promise<{ value: string; label: string }[]>;
    /** option: also "(empty)" / "(not empty)"; @default true */
    presence?: boolean;
    onChange: (value: string | null) => void;
}

const ANY = '__any__';

/**
 * The header popover is a List: a click or a key in a field inside its item would press the item,
 * which closes the popover (and Space / arrows would move the focus). Stops them at the field, the
 * fields' own handlers having run; Enter still goes through, applying and closing.
 */
function useContained() {
    const ref = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const el = ref.current;
        if (!el) return;
        const stop = (e: Event) => e.stopPropagation();
        const stopKeys = (e: KeyboardEvent) => {
            if (e.key !== 'Enter' && e.key !== 'Escape') e.stopPropagation();
        };
        el.addEventListener('click', stop);
        el.addEventListener('keydown', stopKeys);
        el.addEventListener('keyup', stopKeys);
        return () => {
            el.removeEventListener('click', stop);
            el.removeEventListener('keydown', stopKeys);
            el.removeEventListener('keyup', stopKeys);
        };
    }, []);
    return ref;
}

export function ColumnHeaderFilter({ filter, label }: { filter: SmartTableColumnFilter; label: string }) {
    const { t } = useTranslation('common');
    const ref = useContained();
    const { type, value, onChange } = filter;
    // option: the options fetched as the filter opens, when the page sends none
    const fetches = type === 'option' && !filter.options && !!filter.loadOptions;
    const [fetched, setFetched] = useState<{ value: string; label: string }[] | null>(null);
    const [fetchFailed, setFetchFailed] = useState(false);
    const loadOptions = filter.loadOptions;
    useEffect(() => {
        if (!fetches || !loadOptions) return;
        let live = true;
        loadOptions().then(
            (options) => live && setFetched(options),
            () => live && setFetchFailed(true),
        );
        return () => {
            live = false;
        };
    }, [fetches, loadOptions]);
    const presence = value === FILTER_EMPTY || value === FILTER_FILLED ? value : null;
    const [mode, setMode] = useState<string>(presence ?? ANY);
    const [text, setText] = useState(presence ? '' : (value ?? ''));
    const box = { display: 'flex', flexDirection: 'column', gap: '0.375rem', width: '15rem', padding: '0.25rem 0' } as const;
    const presenceOptions = [
        <Option key={FILTER_EMPTY} value={FILTER_EMPTY}>
            {t('columnFilter.empty')}
        </Option>,
        <Option key={FILTER_FILLED} value={FILTER_FILLED}>
            {t('columnFilter.filled')}
        </Option>,
    ];

    if (type === 'date') {
        const [from = '', to = ''] = (value ?? '').split('..');
        const set = (nextFrom: string, nextTo: string) => onChange(nextFrom || nextTo ? `${nextFrom}..${nextTo}` : null);
        return (
            <div ref={ref} style={box}>
                <DatePicker
                    accessibleName={`${label} ${t('columnFilter.from')}`}
                    placeholder={t('columnFilter.from')}
                    valueFormat="yyyy-MM-dd"
                    displayFormat="yyyy-MM-dd"
                    value={from}
                    onChange={(e) => set(e.detail.valid ? e.detail.value : '', to)}
                />
                <DatePicker
                    accessibleName={`${label} ${t('columnFilter.to')}`}
                    placeholder={t('columnFilter.to')}
                    valueFormat="yyyy-MM-dd"
                    displayFormat="yyyy-MM-dd"
                    value={to}
                    onChange={(e) => set(from, e.detail.valid ? e.detail.value : '')}
                />
            </div>
        );
    }

    if (type === 'text') {
        return (
            <div ref={ref} style={box}>
                <Select
                    accessibleName={label}
                    value={mode}
                    onChange={(e) => {
                        const next = e.detail.selectedOption.value ?? ANY;
                        setMode(next);
                        if (next !== ANY) onChange(next);
                        else onChange(text.trim() || null);
                    }}
                >
                    <Option value={ANY}>{t('columnFilter.contains')}</Option>
                    {presenceOptions}
                </Select>
                {mode === ANY && (
                    <Input
                        accessibleName={label}
                        placeholder={t('columnFilter.containsPlaceholder')}
                        value={text}
                        showClearIcon
                        onInput={(e) => setText(e.target.value ?? '')}
                        // Enter or leaving the field applies it
                        onChange={(e) => onChange((e.target.value ?? '').trim() || null)}
                    />
                )}
            </div>
        );
    }

    if (type === 'option') {
        const options = filter.options ?? fetched ?? [];
        const all = [
            ...(filter.presence === false
                ? []
                : [
                      { value: FILTER_EMPTY, label: t('columnFilter.empty') },
                      { value: FILTER_FILLED, label: t('columnFilter.filled') },
                  ]),
            ...options,
        ];
        const current = all.find((o) => o.value === value);
        return (
            <div ref={ref} style={box}>
                <ComboBox
                    accessibleName={label}
                    placeholder={fetchFailed ? t('columnFilter.loadFailed') : t('columnFilter.pick')}
                    loading={fetches && !fetched && !fetchFailed}
                    value={current?.label ?? ''}
                    showClearIcon
                    filter="Contains"
                    onSelectionChange={(e) => {
                        const picked = (e.detail.item as HTMLElement | null)?.dataset.value;
                        if (picked) onChange(picked);
                    }}
                    onChange={(e) => {
                        // cleared (or typed something that isn't an option)
                        if (!(e.target.value ?? '').trim()) onChange(null);
                    }}
                >
                    {all.map((o) => (
                        <ComboBoxItem key={o.value} text={o.label} data-value={o.value} />
                    ))}
                </ComboBox>
            </div>
        );
    }

    // boolean / presence: a short list
    return (
        <div ref={ref} style={box}>
            <Select
                accessibleName={label}
                value={value ?? ANY}
                onChange={(e) => {
                    const next = e.detail.selectedOption.value ?? ANY;
                    onChange(next === ANY ? null : next);
                }}
            >
                <Option value={ANY}>{t('columnFilter.any')}</Option>
                {type === 'boolean' && [
                    <Option key="1" value="1">
                        {t('columnFilter.yes')}
                    </Option>,
                    <Option key="0" value="0">
                        {t('columnFilter.no')}
                    </Option>,
                ]}
                {presenceOptions}
            </Select>
        </div>
    );
}
