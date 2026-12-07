import { FilterBar, VariantItem, VariantManagement, type FilterGroupItemPropTypes, type InputPropTypes } from '@ui5/webcomponents-react';
import { Children, cloneElement, Fragment, isValidElement, useEffect, useRef, useState, type ReactElement, type ReactNode } from 'react';
import styles from './list-report.module.css';

const STANDARD = 'มาตรฐาน';

interface SavedVariant<T> {
    name: string;
    isDefault: boolean;
    value: T;
    /** filterKeys hidden from the bar (Adapt Filters) */
    hidden: string[];
}

function load<T>(key: string): SavedVariant<T>[] {
    try {
        const parsed = JSON.parse(window.localStorage.getItem(key) ?? '[]');
        return Array.isArray(parsed) ? parsed.filter((v) => v && typeof v.name === 'string' && 'value' in v) : [];
    } catch {
        return [];
    }
}

function store(key: string, variants: unknown) {
    try {
        window.localStorage.setItem(key, JSON.stringify(variants));
    } catch {
        // private mode / storage full — views just aren't kept
    }
}

const signature = (v: unknown) =>
    JSON.stringify(v, (_k, val) => (val && typeof val === 'object' && !Array.isArray(val) ? Object.fromEntries(Object.entries(val).sort()) : val));

export interface SmartFilterBarProps<T> {
    /** saved views are kept per browser under `pim:smart-filter:<id>` */
    id: string;
    /** the values the bar shows now (search + filters) — what "Save view" stores */
    value: T;
    /** value of the built-in "มาตรฐาน" view (usually: everything empty) */
    standardValue: T;
    /** put a saved view's values back into the bar (and apply them) */
    onApplyVariant: (value: T) => void;
    /** the search field (Input) — shown first in the bar */
    search?: ReactElement<InputPropTypes>;
    /** how many filters (besides search) hold a value — shown on the "ตัวกรอง" button */
    activeCount?: number;
    onGo?: () => void;
    onClear?: () => void;
    /** FilterGroupItem elements */
    children?: ReactNode;
    /**
     * saved views ("มาตรฐาน" + views kept in this browser, the default one opening by itself) —
     * off for now: the picker confused users. @default false
     */
    views?: boolean;
}

/**
 * SAP SmartFilterBar (sap.ui.comp.smartfilterbar — sample "FiscalDates") on top of the UI5 FilterBar:
 * its own toolbar with the saved-view picker (VariantManagement, "มาตรฐาน" + views saved in this
 * browser) at the start and Hide/Show Filter Bar, "ตัวกรอง (n)" (Adapt Filters: choose which filters
 * show) and Go at the end; the filter fields below. Pair it with SmartTable in a ListReportPage.
 */
export function SmartFilterBar<T>({
    id,
    value,
    standardValue,
    onApplyVariant,
    search,
    activeCount,
    onGo,
    onClear,
    children,
    views = false,
}: SmartFilterBarProps<T>) {
    const storageKey = `pim:smart-filter:${id}`;
    const [variants, setVariants] = useState<SavedVariant<T>[]>(() => load<T>(storageKey));
    const [current, setCurrent] = useState<string>(STANDARD);
    const [hidden, setHidden] = useState<string[]>([]);

    const variantOf = (name: string): SavedVariant<T> =>
        variants.find((v) => v.name === name) ?? { name: STANDARD, isDefault: !variants.some((v) => v.isDefault), value: standardValue, hidden: [] };
    const currentVariant = variantOf(current);
    const dirty = signature(value) !== signature(currentVariant.value) || [...hidden].sort().join() !== [...currentVariant.hidden].sort().join();

    const save = (next: SavedVariant<T>[]) => {
        setVariants(next);
        store(storageKey, next);
    };
    const apply = (v: SavedVariant<T>) => {
        setCurrent(v.name);
        setHidden(v.hidden);
        if (signature(v.value) !== signature(value)) onApplyVariant(v.value);
    };

    // first visit without a query string → open the default view ("Apply automatically")
    const started = useRef(false);
    useEffect(() => {
        if (started.current || !views) return;
        started.current = true;
        const def = variants.find((v) => v.isDefault);
        if (!def) return;
        if (window.location.search === '' || window.location.search === '?') apply(def);
        else setCurrent(def.name);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const filterKeys: string[] = [];
    const items = Children.map(children, (child) => {
        if (!isValidElement<FilterGroupItemPropTypes>(child)) return child;
        const fragmentChildren = child.type === Fragment ? (child.props as { children?: ReactNode }).children : null;
        if (fragmentChildren) {
            // a <>…</> of FilterGroupItems
            return Children.map(fragmentChildren, (c) => {
                if (!isValidElement<FilterGroupItemPropTypes>(c) || !c.props.filterKey) return c;
                filterKeys.push(String(c.props.filterKey));
                return cloneElement(c, { hiddenInFilterBar: hidden.includes(String(c.props.filterKey)) });
            });
        }
        if (!child.props.filterKey) return child;
        filterKeys.push(String(child.props.filterKey));
        return cloneElement(child, { hiddenInFilterBar: hidden.includes(String(child.props.filterKey)) });
    });

    const header = (
        <VariantManagement
            titleText="มุมมอง"
            closeOnItemSelect
            dirtyState={dirty}
            hideShare
            hideCreatedBy
            onSelect={(e) => apply(variantOf(e.detail.selectedVariant.children))}
            onSave={() => current !== STANDARD && save(variants.map((v) => (v.name === current ? { ...v, value, hidden } : v)))}
            onSaveAs={(e) => {
                const name = e.detail.children.trim();
                const isDefault = Boolean(e.detail.isDefault);
                const others = variants.filter((v) => v.name !== name).map((v) => (isDefault ? { ...v, isDefault: false } : v));
                save([...others, { name, isDefault, value, hidden }]);
                setCurrent(name);
            }}
            onSaveManageViews={(e) => {
                const { deletedVariants, updatedVariants, variants: after } = e.detail;
                const deleted = new Set(deletedVariants.map((v) => v.children));
                const renamed = new Map(updatedVariants.map((u) => [u.prevVariant?.children ?? u.children, u.children]));
                const defaultName = after.find((v) => v.isDefault)?.children;
                save(
                    variants
                        .filter((v) => !deleted.has(v.name))
                        .map((v) => {
                            const name = renamed.get(v.name) ?? v.name;
                            return { ...v, name, isDefault: defaultName !== undefined ? name === defaultName : v.isDefault };
                        }),
                );
                if (deleted.has(current)) apply(variantOf(STANDARD));
                else if (renamed.has(current)) setCurrent(renamed.get(current) ?? current);
            }}
        >
            <VariantItem readOnly hideDelete labelReadOnly isDefault={!variants.some((v) => v.isDefault)} selected={current === STANDARD}>
                {STANDARD}
            </VariantItem>
            {variants.map((v) => (
                <VariantItem key={v.name} isDefault={v.isDefault} selected={current === v.name}>
                    {v.name}
                </VariantItem>
            ))}
        </VariantManagement>
    );

    return (
        <FilterBar
            className={styles.smartFilterBar}
            header={views ? header : undefined}
            search={search}
            showGoOnFB={Boolean(onGo)}
            showClearOnFB={Boolean(onClear)}
            showRestoreOnFB={views && dirty}
            showResetButton
            hideFilterConfiguration={filterKeys.length === 0}
            activeFiltersCount={activeCount || undefined}
            filterContainerWidth="14rem"
            onGo={onGo}
            onClear={onClear}
            onRestore={() => {
                setHidden(currentVariant.hidden);
                onApplyVariant(currentVariant.value);
            }}
            onFiltersDialogSave={(e) => setHidden(filterKeys.filter((k) => !e.detail.selectedFilterKeys.includes(k)))}
        >
            {items}
        </FilterBar>
    );
}
