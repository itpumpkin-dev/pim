import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/collapse-all.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/expand-all.js';
import '@ui5/webcomponents-icons/dist/less.js';
import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/vertical-grip.js';
import {
    AnalyticalTable,
    type AnalyticalTableCellInstance,
    type AnalyticalTableColumnDefinition,
    type AnalyticalTableInstance,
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
    Tag,
    Text,
    Title,
} from '@ui5/webcomponents-react';
import { useEffect, useMemo, useRef, useState } from 'react';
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

/** one row of the family tree (sap.ui.table.TreeTable) */
interface TreeRow {
    id: string;
    kind: 'productGroup' | 'family' | 'group' | 'attribute' | 'loading';
    label: string;
    code?: string;
    /** the column keys under this row (an attribute: its own) */
    keys: string[];
    subRows?: TreeRow[];
}

const KIND_COLOR: Record<Exclude<TreeRow['kind'], 'loading'>, '1' | '5' | '6' | '8'> = { productGroup: '6', family: '5', group: '1', attribute: '8' };

const FAMILY_PAGE = 50;
/** families per groups request */
const FAMILY_BATCH = 300;
/** the tree starts fully open while no more families than this show */
const OPEN_FAMILIES = 3;

// the large dialog (Customize Field): nearly the whole window, so long family/group lists fit
const LARGE_WIDTH = 'min(1600px, calc(100vw - 2rem))';
const LARGE_HEIGHT = 'min(94vh, 1200px)';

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
    const listHeight = (extra: number) => (large ? `calc(${LARGE_HEIGHT} - ${extra}rem)` : undefined);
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
        loadFamilies(ids);
    };
    const pickProductGroups = (ids: number[]) => {
        setProductGroupIds(ids);
        const all = productGroups && productGroups !== 'loading' ? productGroups : [];
        loadFamilies([...new Set(all.filter((g) => ids.includes(g.id)).flatMap((g) => g.familyIds))]);
    };
    const switchMode = (next: 'attribute' | 'family' | 'productGroup') => {
        setMode(next);
        if (next === 'productGroup' && productGroups === null && loadProductGroups) {
            setProductGroups('loading');
            loadProductGroups()
                .then((loaded) => setProductGroups(loaded))
                .catch(() => setProductGroups([]));
        }
    };

    useEffect(() => {
        if (open) {
            setLocalSelected(selected);
            setSearch('');
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open]);

    const labelByKey = useMemo(() => new Map(columns.map((c) => [c.key, c.label])), [columns]);

    const availableColumns = columns.filter((c) => !localSelected.includes(c.key) && c.label.toLowerCase().includes(search.toLowerCase()));
    const selectedColumns = localSelected.map((key) => ({ key, label: labelByKey.get(key) ?? key }));

    const addColumn = (key: string) => setLocalSelected((prev) => [...prev, key]);
    // keys unknown to `columns` (e.g. an attribute deleted since) are skipped
    const addColumns = (keys: string[]) =>
        setLocalSelected((prev) => [...prev, ...keys.filter((k, i) => labelByKey.has(k) && !prev.includes(k) && keys.indexOf(k) === i)]);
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
    const pickedGroups = useMemo(
        () =>
            productGroups && productGroups !== 'loading'
                ? productGroupIds.map((id) => productGroups.find((g) => g.id === id)).filter((g) => !!g)
                : [],
        [productGroups, productGroupIds],
    );
    // the families the current tab shows, for "add everything" and how open the tree starts
    const shownFamilyIds = mode === 'family' ? familyIds : [...new Set(pickedGroups.flatMap((g) => g.familyIds))];
    const allKeys = keysOf(shownFamilyIds);
    const stillLoading = shownFamilyIds.some((id) => groupsByFamily[id] === 'loading');

    // sap.ui.table.TreeTable: product group › family › attribute group › attribute. Built without the
    // picked columns (hundreds of product groups make a big tree): the cells read those themselves.
    const tree = useMemo<TreeRow[]>(() => {
        if (mode === 'attribute') return [];
        const term = search.trim().toLowerCase();
        const known = (key: string) => labelByKey.has(key) && (!term || (labelByKey.get(key) ?? '').toLowerCase().includes(term));
        const familyRow = (familyId: number, prefix: string): TreeRow | null => {
            const family = familyById.get(familyId);
            const id = `${prefix}/f${familyId}`;
            const label = family ? family.name || family.code : String(familyId);
            const groups = groupsByFamily[familyId];
            if (!groups || groups === 'loading') {
                return {
                    id,
                    kind: 'family',
                    label,
                    code: family?.code,
                    keys: [],
                    subRows: [{ id: `${id}/loading`, kind: 'loading', label: '', keys: [] }],
                };
            }
            const groupRows = groups
                .map((g): TreeRow => {
                    const keys = g.columnKeys.filter(known);
                    return {
                        id: `${id}/g${g.key}`,
                        kind: 'group',
                        label: g.label || t('manageColumnsNoGroup'),
                        code: g.key,
                        keys,
                        subRows: keys.map((key) => ({
                            id: `${id}/g${g.key}/a${key}`,
                            kind: 'attribute',
                            label: labelByKey.get(key) ?? key,
                            keys: [key],
                        })),
                    };
                })
                .filter((g) => !term || g.keys.length > 0);
            if (term && groupRows.length === 0) return null;
            return { id, kind: 'family', label, code: family?.code, keys: groupRows.flatMap((g) => g.keys), subRows: groupRows };
        };
        if (mode === 'family') return familyIds.map((id) => familyRow(id, 'f')).filter((r): r is TreeRow => !!r);
        return pickedGroups
            .map((group): TreeRow | null => {
                const families = group.familyIds.map((id) => familyRow(id, `pg${group.id}`)).filter((r): r is TreeRow => !!r);
                if (term && families.length === 0) return null;
                return {
                    id: `pg${group.id}`,
                    kind: 'productGroup',
                    label: group.name || group.code,
                    code: group.code,
                    keys: [...new Set(families.flatMap((f) => f.keys))],
                    subRows: families,
                };
            })
            .filter((r): r is TreeRow => !!r);
    }, [mode, search, labelByKey, familyById, groupsByFamily, familyIds, pickedGroups, t]);

    const treeRef = useRef<AnalyticalTableInstance>(null);
    // few families on screen, or a search: open the whole tree; otherwise it starts folded
    const shownFamilyCount = mode === 'family' ? familyIds.length : pickedGroups.reduce((n, g) => n + g.familyIds.length, 0);
    const openAll = !stillLoading && (shownFamilyCount <= OPEN_FAMILIES || search.trim() !== '');
    useEffect(() => {
        if (openAll) treeRef.current?.toggleAllRowsExpanded?.(true);
    }, [openAll, tree]);

    const selectedSet = useMemo(() => new Set(localSelected), [localSelected]);
    const treeColumns = useMemo<AnalyticalTableColumnDefinition[]>(
        () => [
            {
                id: 'label',
                Header: t('manageColumnsTreeName'),
                accessor: 'label',
                Cell: ({ row }: AnalyticalTableCellInstance) => {
                    const r = row.original as TreeRow;
                    if (r.kind === 'loading') return <BusyIndicator active delay={0} size="S" />;
                    return (
                        <span style={{ display: 'flex', flexDirection: 'column', minWidth: 0 }}>
                            <Text maxLines={1} style={{ fontWeight: r.kind === 'productGroup' ? 700 : r.kind === 'attribute' ? 400 : 600 }}>
                                {r.label}
                            </Text>
                            {r.kind !== 'attribute' && r.code && (
                                <Text maxLines={1} style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)' }}>
                                    {r.code}
                                </Text>
                            )}
                        </span>
                    );
                },
            },
            {
                id: 'level',
                Header: t('manageColumnsTreeLevel'),
                accessor: 'kind',
                width: 130,
                Cell: ({ row }: AnalyticalTableCellInstance) => {
                    const kind = (row.original as TreeRow).kind;
                    return kind === 'loading' ? null : <Tag colorScheme={KIND_COLOR[kind]}>{t(`manageColumnsTreeKind_${kind}`)}</Tag>;
                },
            },
            {
                id: 'added',
                Header: t('manageColumnsTreeAdded'),
                accessor: 'id',
                width: 120,
                hAlign: 'Center',
                Cell: ({ row }: AnalyticalTableCellInstance) => {
                    const r = row.original as TreeRow;
                    if (r.kind === 'loading') return null;
                    const added = r.keys.filter((k) => selectedSet.has(k)).length;
                    if (r.kind === 'attribute') {
                        return added ? <Tag design="Positive">{t('manageColumnsTreeAddedTag')}</Tag> : <Text>—</Text>;
                    }
                    const design = r.keys.length > 0 && added === r.keys.length ? 'Positive' : added > 0 ? 'Critical' : 'Neutral';
                    return <Tag design={design}>{`${added} / ${r.keys.length}`}</Tag>;
                },
            },
            {
                id: 'action',
                Header: '',
                accessor: 'code',
                width: 150,
                Cell: ({ row }: AnalyticalTableCellInstance) => {
                    const r = row.original as TreeRow;
                    if (r.kind === 'loading') return null;
                    if (r.kind === 'attribute') {
                        const key = r.keys[0];
                        return selectedSet.has(key) ? (
                            <Button design="Transparent" icon="less" onClick={() => removeColumn(key)}>
                                {t('manageColumnsTreeRemove')}
                            </Button>
                        ) : (
                            <Button design="Transparent" icon="add" onClick={() => addColumn(key)}>
                                {t('manageColumnsTreeAdd')}
                            </Button>
                        );
                    }
                    return (
                        <Button design="Transparent" icon="add" disabled={r.keys.every((k) => selectedSet.has(k))} onClick={() => addColumns(r.keys)}>
                            {t('manageColumnsTreeAddAll')}
                        </Button>
                    );
                },
            },
        ],
        // addColumn / addColumns / removeColumn only set state
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [selectedSet, t],
    );

    return (
        <Dialog
            open={open}
            onClose={onClose}
            style={large ? { width: LARGE_WIDTH, height: LARGE_HEIGHT } : { width: 'min(600px, calc(100vw - 2rem))' }}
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
                    {mode === 'attribute' ? (
                        <div
                            className={styles.list}
                            style={{ maxHeight: listHeight(13.5) ?? 340, overflowX: 'hidden' }}
                            onDragOver={(e) => e.preventDefault()}
                            onDrop={() => {
                                if (dragKey) removeColumn(dragKey);
                                setDragKey(null);
                            }}
                        >
                            {availableColumns.map((col) => renderItem(col, () => addColumn(col.key)))}
                            {availableColumns.length === 0 && <span className={styles.empty}>—</span>}
                        </div>
                    ) : shownFamilyIds.length === 0 ? (
                        <span className={styles.empty}>
                            {t(mode === 'family' ? 'manageColumnsPickFamilyFirst' : 'manageColumnsPickProductGroupFirst')}
                        </span>
                    ) : (
                        <>
                            <div className={styles.selectionBar}>
                                <span>
                                    {stillLoading
                                        ? t('manageColumnsLoadingFamilies')
                                        : t('manageColumnsSelectionSummary', { families: shownFamilyIds.length, columns: notAdded(allKeys).length })}
                                </span>
                                <span style={{ display: 'inline-flex', gap: '0.25rem' }}>
                                    <Button
                                        design="Transparent"
                                        icon="expand-all"
                                        tooltip={t('manageColumnsExpandAll')}
                                        accessibleName={t('manageColumnsExpandAll')}
                                        onClick={() => treeRef.current?.toggleAllRowsExpanded?.(true)}
                                    />
                                    <Button
                                        design="Transparent"
                                        icon="collapse-all"
                                        tooltip={t('manageColumnsCollapseAll')}
                                        accessibleName={t('manageColumnsCollapseAll')}
                                        onClick={() => treeRef.current?.toggleAllRowsExpanded?.(false)}
                                    />
                                    <Button
                                        design="Emphasized"
                                        icon="add"
                                        disabled={stillLoading || notAdded(allKeys).length === 0}
                                        onClick={() => addColumns(allKeys)}
                                    >
                                        {t('manageColumnsAddEverything')}
                                    </Button>
                                </span>
                            </div>
                            <div style={{ height: listHeight(36) ?? 340 }}>
                                <AnalyticalTable
                                    tableInstance={treeRef}
                                    data={tree as unknown as Record<string, unknown>[]}
                                    columns={treeColumns}
                                    isTreeTable
                                    visibleRowCountMode="Auto"
                                    rowHeight={44}
                                    scaleWidthMode="Default"
                                    sortable={false}
                                    filterable={false}
                                    groupable={false}
                                    selectionMode="None"
                                    noDataText={t('noResultsFound')}
                                    reactTableOptions={{ getRowId: (row: TreeRow) => row.id, autoResetExpanded: false }}
                                />
                            </div>
                        </>
                    )}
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
    fill = false,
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
    /** the list takes the height its parent leaves (a resizable dialog) instead of a fixed one */
    fill?: boolean;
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
        <div className={fill ? `${styles.familyPicker} ${styles.familyPickerFill}` : styles.familyPicker}>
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
            <div className={fill ? `${styles.familyList} ${styles.familyListFill}` : styles.familyList}>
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
