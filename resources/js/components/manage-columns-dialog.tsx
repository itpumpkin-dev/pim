import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/vertical-grip.js';
import {
    Bar,
    BusyIndicator,
    Button,
    CheckBox,
    Dialog,
    Icon,
    Input,
    List,
    ListItemStandard,
    SegmentedButton,
    SegmentedButtonItem,
    Title,
} from '@ui5/webcomponents-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './manage-columns-dialog.module.css';

export interface ManageColumnOption {
    key: string;
    label: string;
}

/** an attribute family to pick columns by (see `families`) */
export interface ManageColumnFamily {
    id: number;
    code: string;
    name: string;
}

/** one attribute group of a family, with the column keys it holds */
export interface ManageColumnGroup {
    key: string;
    label: string;
    columnKeys: string[];
}

/** a product group and the attribute families bound to it (family bindings) */
export interface ManageColumnProductGroup {
    id: number;
    code: string;
    name: string;
    familyIds: number[];
}

export interface PickerItem {
    id: number;
    text: string;
    description?: string;
}

interface ManageColumnsDialogProps {
    open: boolean;
    onClose: () => void;
    columns: ManageColumnOption[];
    selected: string[];
    onApply: (selected: string[]) => void;
    /** `large`: a wide, tall dialog for long lists (hundreds of attributes) */
    size?: 'default' | 'large';
    /** offer picking by attribute family too: the families, and how to load a family's groups */
    families?: ManageColumnFamily[];
    /** the groups of several families at once (Select All can tick hundreds) */
    loadFamilyGroups?: (familyIds: number[]) => Promise<Record<number, ManageColumnGroup[]>>;
    /** offer picking by product group too: its bound families, all of them (needs `families`) */
    loadProductGroups?: () => Promise<ManageColumnProductGroup[]>;
}

const FAMILY_PAGE = 50;
/** families per groups request */
const FAMILY_BATCH = 300;
/** family / product group blocks shown before "show more" */
const BLOCK_PAGE = 30;
/** groups start open while no more families than this show */
const OPEN_FAMILIES = 3;

export function ManageColumnsDialog({
    open,
    onClose,
    columns,
    selected,
    onApply,
    size = 'default',
    families,
    loadFamilyGroups,
    loadProductGroups,
}: ManageColumnsDialogProps) {
    const large = size === 'large';
    // the lists fill a large dialog: the viewport less the header, titles, search box and footer
    const listHeight = (extra: number) => (large ? `calc(min(85vh, 900px) - ${extra}rem)` : undefined);
    const { t } = useTranslation('catalog');
    const [search, setSearch] = useState('');
    const [localSelected, setLocalSelected] = useState<string[]>(selected);
    const [dragKey, setDragKey] = useState<string | null>(null);
    const byFamily = !!families && !!loadFamilyGroups;
    const byProductGroup = byFamily && !!loadProductGroups;
    const [mode, setMode] = useState<'attribute' | 'family' | 'productGroup'>('attribute');
    // by family (sap.m List "Selection & Search"): several families ticked, their groups loaded once each
    const [familyIds, setFamilyIds] = useState<number[]>([]);
    const [groupsByFamily, setGroupsByFamily] = useState<Record<number, ManageColumnGroup[] | 'loading'>>({});
    // groups start open while few families show, folded past that; a click flips one
    const [toggled, setToggled] = useState<Set<string>>(new Set());
    // with Select All, hundreds of blocks: shown a page at a time
    const [blockLimit, setBlockLimit] = useState(BLOCK_PAGE);
    // by product group: the groups (loaded on first use), the ticked ones
    const [productGroups, setProductGroups] = useState<ManageColumnProductGroup[] | 'loading' | null>(null);
    const [productGroupIds, setProductGroupIds] = useState<number[]>([]);

    const familyById = useMemo(() => new Map((families ?? []).map((f) => [f.id, f])), [families]);
    const familyItems = useMemo<PickerItem[]>(
        () => (families ?? []).map((f) => ({ id: f.id, text: f.name || f.code, description: f.name && f.name !== f.code ? f.code : undefined })),
        [families],
    );
    const productGroupItems = useMemo<PickerItem[]>(
        () =>
            (productGroups && productGroups !== 'loading' ? productGroups : []).map((g) => ({
                id: g.id,
                text: g.name || g.code,
                description: t('manageColumnsProductGroupDesc', { code: g.code, count: g.familyIds.length }),
            })),
        [productGroups, t],
    );

    /** loads the groups of families not loaded yet */
    const loadFamilies = (ids: number[]) => {
        const missing = ids.filter((id) => !groupsByFamily[id]);
        if (missing.length === 0 || !loadFamilyGroups) return;
        setGroupsByFamily((prev) => ({ ...prev, ...Object.fromEntries(missing.map((id) => [id, 'loading' as const])) }));
        for (let i = 0; i < missing.length; i += FAMILY_BATCH) {
            const batch = missing.slice(i, i + FAMILY_BATCH);
            loadFamilyGroups(batch)
                .then((loaded) => setGroupsByFamily((prev) => ({ ...prev, ...Object.fromEntries(batch.map((id) => [id, loaded[id] ?? []])) })))
                .catch(() => setGroupsByFamily((prev) => ({ ...prev, ...Object.fromEntries(batch.map((id) => [id, []])) })));
        }
    };
    const pickFamilies = (ids: number[]) => {
        setFamilyIds(ids);
        setBlockLimit(BLOCK_PAGE);
        loadFamilies(ids);
    };
    const pickProductGroups = (ids: number[]) => {
        setProductGroupIds(ids);
        setBlockLimit(BLOCK_PAGE);
        const all = productGroups && productGroups !== 'loading' ? productGroups : [];
        loadFamilies([...new Set(all.filter((g) => ids.includes(g.id)).flatMap((g) => g.familyIds))]);
    };
    const switchMode = (next: 'attribute' | 'family' | 'productGroup') => {
        setMode(next);
        setBlockLimit(BLOCK_PAGE);
        if (next === 'productGroup' && productGroups === null && loadProductGroups) {
            setProductGroups('loading');
            loadProductGroups()
                .then((loaded) => setProductGroups(loaded))
                .catch(() => setProductGroups([]));
        }
    };
    const toggleGroup = (key: string) =>
        setToggled((prev) => {
            const next = new Set(prev);
            if (next.has(key)) next.delete(key);
            else next.add(key);
            return next;
        });

    useEffect(() => {
        if (open) {
            setLocalSelected(selected);
            setSearch('');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const labelByKey = new Map(columns.map((c) => [c.key, c.label]));

    const availableColumns = columns.filter((c) => !localSelected.includes(c.key) && c.label.toLowerCase().includes(search.toLowerCase()));
    const selectedColumns = localSelected.map((key) => ({ key, label: labelByKey.get(key) ?? key }));

    const addColumn = (key: string) => setLocalSelected((prev) => [...prev, key]);
    // keys unknown to `columns` (e.g. an attribute deleted since) are skipped
    const addColumns = (keys: string[]) =>
        setLocalSelected((prev) => [...prev, ...keys.filter((k, i) => labelByKey.has(k) && !prev.includes(k) && keys.indexOf(k) === i)]);
    const matches = (key: string) => (labelByKey.get(key) ?? '').toLowerCase().includes(search.toLowerCase());
    const notAdded = (keys: string[]) => keys.filter((k) => labelByKey.has(k) && !localSelected.includes(k));
    const removeColumn = (key: string) => setLocalSelected((prev) => prev.filter((k) => k !== key));

    const reorder = (target: string) => {
        if (!dragKey || dragKey === target) return;
        setLocalSelected((prev) => {
            const next = prev.filter((k) => k !== dragKey);
            const targetIndex = next.indexOf(target);
            next.splice(targetIndex, 0, dragKey);
            return next;
        });
    };

    const handleApply = () => {
        onApply(localSelected);
        onClose();
    };

    const renderItem = (col: ManageColumnOption, onClick: () => void, extra?: { onDrop: () => void }) => (
        <div
            key={col.key}
            role="button"
            tabIndex={0}
            draggable
            className={styles.item}
            onDragStart={() => setDragKey(col.key)}
            onDragEnd={() => setDragKey(null)}
            onDragOver={extra ? (e) => e.preventDefault() : undefined}
            onDrop={
                extra
                    ? (e) => {
                          e.stopPropagation();
                          extra.onDrop();
                      }
                    : undefined
            }
            onClick={onClick}
            onKeyDown={(e) => {
                if (e.key === 'Enter' || e.key === ' ') {
                    e.preventDefault();
                    onClick();
                }
            }}
        >
            <Icon name="vertical-grip" className={styles.grip} />
            <span>{col.label}</span>
        </div>
    );

    const keysOf = (ids: number[]) =>
        ids.flatMap((id) => {
            const loaded = groupsByFamily[id];
            return loaded && loaded !== 'loading' ? loaded.flatMap((g) => g.columnKeys) : [];
        });
    const pickedGroups =
        productGroups && productGroups !== 'loading' ? productGroupIds.map((id) => productGroups.find((g) => g.id === id)).filter((g) => !!g) : [];
    // the families the current tab shows, for "add everything" and how open the groups start
    const shownFamilyIds = mode === 'family' ? familyIds : [...new Set(pickedGroups.flatMap((g) => g.familyIds))];
    const allKeys = keysOf(shownFamilyIds);
    const stillLoading = shownFamilyIds.some((id) => groupsByFamily[id] === 'loading');
    const openByDefault = (mode === 'family' ? familyIds.length : pickedGroups.reduce((n, g) => n + g.familyIds.length, 0)) <= OPEN_FAMILIES;
    const blockCount = mode === 'family' ? familyIds.length : pickedGroups.length;

    /** a family's block: its name, add-all, then its groups (each foldable, with add-group) */
    const renderFamily = (familyId: number, prefix: string) => {
        const family = familyById.get(familyId);
        const groups = groupsByFamily[familyId];
        const familyKeys = groups && groups !== 'loading' ? groups.flatMap((g) => g.columnKeys) : [];
        return (
            <div key={`${prefix}:${familyId}`} className={styles.family}>
                <div className={styles.familyBar}>
                    <span className={styles.familyName}>{family ? family.name || family.code : familyId}</span>
                    {groups && groups !== 'loading' && (
                        <span className={styles.groupCount}>
                            {t('manageColumnsFamilySummary', { groups: groups.length, columns: familyKeys.length })}
                        </span>
                    )}
                    <Button design="Transparent" icon="add" disabled={notAdded(familyKeys).length === 0} onClick={() => addColumns(familyKeys)}>
                        {t('manageColumnsAddFamily')}
                    </Button>
                </div>
                {groups === 'loading' || !groups ? (
                    <BusyIndicator active delay={0} style={{ display: 'block', margin: '0.5rem auto' }} />
                ) : groups.length === 0 ? (
                    <span className={styles.empty}>{t('manageColumnsFamilyEmpty')}</span>
                ) : (
                    groups.map((group) => {
                        const groupKey = `${prefix}:${familyId}:${group.key}`;
                        const known = group.columnKeys.filter((k) => labelByKey.has(k));
                        const left = notAdded(group.columnKeys);
                        const expanded = openByDefault !== toggled.has(groupKey);
                        return (
                            <div key={groupKey} className={styles.group}>
                                <div className={styles.groupHead}>
                                    <button
                                        type="button"
                                        className={styles.groupToggle}
                                        aria-expanded={expanded}
                                        onClick={() => toggleGroup(groupKey)}
                                    >
                                        <Icon name={expanded ? 'navigation-down-arrow' : 'navigation-right-arrow'} className={styles.grip} />
                                        <span className={styles.groupLabel}>{group.label || t('manageColumnsNoGroup')}</span>
                                        <span className={styles.groupCount}>{`${known.length - left.length}/${known.length}`}</span>
                                    </button>
                                    <Button design="Transparent" icon="add" disabled={left.length === 0} onClick={() => addColumns(group.columnKeys)}>
                                        {t('manageColumnsAddGroup')}
                                    </Button>
                                </div>
                                {expanded &&
                                    left.filter(matches).map((key) => renderItem({ key, label: labelByKey.get(key) ?? key }, () => addColumn(key)))}
                            </div>
                        );
                    })
                )}
            </div>
        );
    };

    return (
        <Dialog
            open={open}
            onClose={onClose}
            style={large ? { width: 'min(1100px, calc(100vw - 2rem))', height: 'min(85vh, 900px)' } : { width: 'min(600px, calc(100vw - 2rem))' }}
            header={
                <Bar
                    startContent={
                        <Title level="H5" size="H5">
                            {t('manageColumns')}
                        </Title>
                    }
                    endContent={<Button design="Transparent" icon="decline" accessibleName="Close" onClick={onClose} />}
                />
            }
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <Button design="Emphasized" onClick={handleApply}>
                            {t('apply')}
                        </Button>
                    }
                />
            }
        >
            <div className={styles.columns}>
                {/* Available */}
                <div className={`${styles.pane} ${styles.paneAvailable}`}>
                    <Title level="H6" size="H6" className={styles.paneTitle}>
                        {t('availableColumns')}
                    </Title>
                    {byFamily && (
                        <SegmentedButton
                            accessibleName={t('manageColumnsPickBy')}
                            style={{ marginBottom: '0.5rem' }}
                            onSelectionChange={(e) => {
                                const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                                if (v === 'attribute' || v === 'family' || v === 'productGroup') switchMode(v);
                            }}
                        >
                            <SegmentedButtonItem data-value="attribute" selected={mode === 'attribute'}>
                                {t('manageColumnsByAttribute')}
                            </SegmentedButtonItem>
                            <SegmentedButtonItem data-value="family" selected={mode === 'family'}>
                                {t('manageColumnsByFamily')}
                            </SegmentedButtonItem>
                            {byProductGroup && (
                                <SegmentedButtonItem data-value="productGroup" selected={mode === 'productGroup'}>
                                    {t('manageColumnsByProductGroup')}
                                </SegmentedButtonItem>
                            )}
                        </SegmentedButton>
                    )}
                    {byFamily && mode === 'family' && (
                        <SearchablePicker
                            items={familyItems}
                            selectedIds={familyIds}
                            onPick={pickFamilies}
                            searchPlaceholder={t('manageColumnsSearchFamily')}
                            selectedText={(count) => t('manageColumnsFamiliesSelected', { count })}
                            moreText={(count) => t('manageColumnsMoreFamilies', { count })}
                            noDataText={t('manageColumnsNoFamily')}
                            clearText={t('manageColumnsClearFamilies')}
                            selectAllText={(count) => t('manageColumnsSelectAll', { count })}
                        />
                    )}
                    {byProductGroup &&
                        mode === 'productGroup' &&
                        (productGroups === 'loading' || productGroups === null ? (
                            <BusyIndicator active delay={0} style={{ display: 'block', margin: '1rem auto' }} />
                        ) : (
                            <SearchablePicker
                                items={productGroupItems}
                                selectedIds={productGroupIds}
                                onPick={pickProductGroups}
                                searchPlaceholder={t('manageColumnsSearchProductGroup')}
                                selectedText={(count) => t('manageColumnsProductGroupsSelected', { count })}
                                moreText={(count) => t('manageColumnsMoreFamilies', { count })}
                                noDataText={t('manageColumnsNoProductGroup')}
                                clearText={t('manageColumnsClearFamilies')}
                                selectAllText={(count) => t('manageColumnsSelectAll', { count })}
                            />
                        ))}
                    <Input
                        value={search}
                        onInput={(e) => setSearch(e.target.value)}
                        placeholder={t('searchColumns')}
                        icon={<Icon name="search" />}
                        style={{ width: '100%', marginBottom: '0.5rem' }}
                    />
                    <div
                        className={styles.list}
                        style={{ maxHeight: listHeight(mode === 'attribute' ? 13.5 : 34) ?? 340, overflowX: 'hidden' }}
                        onDragOver={(e) => e.preventDefault()}
                        onDrop={() => {
                            if (dragKey) removeColumn(dragKey);
                            setDragKey(null);
                        }}
                    >
                        {mode === 'attribute' && (
                            <>
                                {availableColumns.map((col) => renderItem(col, () => addColumn(col.key)))}
                                {availableColumns.length === 0 && <span className={styles.empty}>—</span>}
                            </>
                        )}
                        {mode !== 'attribute' && shownFamilyIds.length > 0 && (
                            <div className={styles.selectionBar}>
                                <span>
                                    {stillLoading
                                        ? t('manageColumnsLoadingFamilies')
                                        : t('manageColumnsSelectionSummary', { families: shownFamilyIds.length, columns: notAdded(allKeys).length })}
                                </span>
                                <Button
                                    design="Emphasized"
                                    icon="add"
                                    disabled={stillLoading || notAdded(allKeys).length === 0}
                                    onClick={() => addColumns(allKeys)}
                                >
                                    {t('manageColumnsAddEverything')}
                                </Button>
                            </div>
                        )}
                        {mode === 'family' &&
                            (familyIds.length === 0 ? (
                                <span className={styles.empty}>{t('manageColumnsPickFamilyFirst')}</span>
                            ) : (
                                familyIds.slice(0, blockLimit).map((familyId) => renderFamily(familyId, 'f'))
                            ))}
                        {mode === 'productGroup' &&
                            (productGroupIds.length === 0 ? (
                                <span className={styles.empty}>{t('manageColumnsPickProductGroupFirst')}</span>
                            ) : (
                                pickedGroups.slice(0, blockLimit).map((group) => {
                                    const keys = keysOf(group.familyIds);
                                    return (
                                        <div key={group.id} className={styles.productGroup}>
                                            <div className={styles.productGroupBar}>
                                                <span className={styles.familyName}>{group.name || group.code}</span>
                                                <span className={styles.groupCount}>
                                                    {group.familyIds.length === 0
                                                        ? t('manageColumnsProductGroupNoFamily')
                                                        : group.familyIds
                                                              .map((id) => familyById.get(id)?.name || familyById.get(id)?.code || id)
                                                              .join(', ')}
                                                </span>
                                                <Button
                                                    design="Transparent"
                                                    icon="add"
                                                    disabled={notAdded(keys).length === 0}
                                                    onClick={() => addColumns(keys)}
                                                >
                                                    {t('manageColumnsAddAllFamilies')}
                                                </Button>
                                            </div>
                                            {group.familyIds.map((familyId) => renderFamily(familyId, `pg${group.id}`))}
                                        </div>
                                    );
                                })
                            ))}
                        {mode !== 'attribute' && blockCount > blockLimit && (
                            <Button design="Transparent" style={{ width: '100%' }} onClick={() => setBlockLimit((n) => n + BLOCK_PAGE)}>
                                {t('manageColumnsShowMoreBlocks', { count: blockCount - blockLimit })}
                            </Button>
                        )}
                    </div>
                </div>

                {/* Selected */}
                <div className={styles.pane}>
                    <div className={styles.paneTitleRow}>
                        <Title level="H6" size="H6">
                            {`${t('selectedColumns')} (${selectedColumns.length})`}
                        </Title>
                        <Button design="Transparent" disabled={selectedColumns.length === 0} onClick={() => setLocalSelected([])}>
                            {t('manageColumnsRemoveAll')}
                        </Button>
                    </div>
                    <div className={styles.list} style={{ maxHeight: listHeight(11) ?? 380, marginTop: '1.5rem', overflowX: 'hidden' }}>
                        {selectedColumns.map((col) =>
                            renderItem(col, () => removeColumn(col.key), {
                                onDrop: () => {
                                    reorder(col.key);
                                    setDragKey(null);
                                },
                            }),
                        )}
                    </div>
                </div>
            </div>
        </Dialog>
    );
}

/** sap.m List "Selection & Search": a search box over a multi-select list, shown 50 at a time */
export function SearchablePicker({
    items,
    selectedIds,
    onPick,
    searchPlaceholder,
    selectedText,
    moreText,
    noDataText,
    clearText,
    selectAllText,
}: {
    items: PickerItem[];
    selectedIds: number[];
    onPick: (ids: number[]) => void;
    searchPlaceholder: string;
    selectedText: (count: number) => string;
    moreText: (count: number) => string;
    noDataText: string;
    clearText: string;
    selectAllText: (count: number) => string;
}) {
    const [search, setSearch] = useState('');
    const [limit, setLimit] = useState(FAMILY_PAGE);
    const shown = useMemo(() => {
        const term = search.trim().toLowerCase();
        return term ? items.filter((i) => `${i.text} ${i.description ?? ''}`.toLowerCase().includes(term)) : items;
    }, [items, search]);
    const visible = shown.slice(0, limit);
    const picked = useMemo(() => new Set(selectedIds), [selectedIds]);
    const allShownPicked = shown.length > 0 && shown.every((i) => picked.has(i.id));

    return (
        <div className={styles.familyPicker}>
            <Input
                type="Search"
                value={search}
                onInput={(e) => {
                    setSearch(e.target.value ?? '');
                    setLimit(FAMILY_PAGE);
                }}
                placeholder={searchPlaceholder}
                icon={<Icon name="search" />}
                style={{ width: '100%' }}
            />
            <div className={styles.familyInfo}>
                <CheckBox
                    text={selectAllText(shown.length)}
                    checked={allShownPicked}
                    indeterminate={!allShownPicked && shown.some((i) => picked.has(i.id))}
                    disabled={shown.length === 0}
                    onChange={(e) => {
                        // every item the search leaves (not only the page on screen)
                        const shownIds = new Set(shown.map((i) => i.id));
                        onPick(
                            e.target.checked
                                ? [...selectedIds, ...shown.map((i) => i.id).filter((id) => !picked.has(id))]
                                : selectedIds.filter((id) => !shownIds.has(id)),
                        );
                    }}
                />
                {selectedIds.length > 0 && (
                    <>
                        <span>{selectedText(selectedIds.length)}</span>
                        <Button design="Transparent" onClick={() => onPick([])}>
                            {clearText}
                        </Button>
                    </>
                )}
            </div>
            <div className={styles.familyList}>
                <List
                    selectionMode="Multiple"
                    growing={shown.length > limit ? 'Button' : 'None'}
                    growingButtonText={moreText(shown.length - limit)}
                    onLoadMore={() => setLimit((n) => n + FAMILY_PAGE)}
                    noDataText={noDataText}
                    onSelectionChange={(e) => {
                        // ticks of items hidden by the search stay as they were
                        const shownIds = new Set(visible.map((i) => i.id));
                        const ticked = e.detail.selectedItems
                            .map((item) => Number((item as HTMLElement).dataset.id))
                            .filter((id) => !Number.isNaN(id));
                        onPick([...selectedIds.filter((id) => !shownIds.has(id)), ...ticked]);
                    }}
                >
                    {visible.map((i) => (
                        <ListItemStandard key={i.id} data-id={i.id} text={i.text} description={i.description} selected={picked.has(i.id)} />
                    ))}
                </List>
            </div>
        </div>
    );
}
