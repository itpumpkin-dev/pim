import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import { Bar, Button, CheckBox, Dialog, Icon, Input, Title } from '@ui5/webcomponents-react';
import { useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { type CategoryNode } from './category-cascade-select';
import cascade from './category-cascade-select.module.css';
import styles from './product-group-multi-picker.module.css';

interface Leaf {
    node: CategoryNode;
    path: CategoryNode[];
}

/** Every leaf (กลุ่มสินค้า — a node with no children) under `nodes`, with its root → leaf path. */
function collectLeaves(nodes: CategoryNode[], parents: CategoryNode[] = []): Leaf[] {
    return nodes.flatMap((node) => {
        const path = [...parents, node];
        return node.children.length === 0 ? [{ node, path }] : collectLeaves(node.children, path);
    });
}

/** Ids of every Product Group (leaf category) in `tree`. */
export function allLeafIds(tree: CategoryNode[]): number[] {
    return collectLeaves(tree).map((l) => l.node.id);
}

function leafIdsUnder(node: CategoryNode): number[] {
    return node.children.length === 0 ? [node.id] : node.children.flatMap(leafIdsUnder);
}

/**
 * Multi-select Product Group (leaf category) picker for the import wizard —
 * same column drill-down + search dialog as CategoryCascadeSelect, but the
 * last column has a checkbox per กลุ่มสินค้า plus "select all" for the
 * browsed หมวดหมู่ย่อย, and the parent columns show how many groups are
 * ticked beneath them (with a checkbox that ticks everything under that
 * หมวดหมู่ / หมวดหมู่ย่อย). A "select all Product Groups" checkbox above the
 * columns ticks every leaf in the tree. `value`/`onChange` carry the ticked
 * leaf ids.
 */
export function ProductGroupMultiPicker({
    tree,
    value,
    onChange,
    title,
    placeholder,
}: {
    tree: CategoryNode[];
    value: number[];
    onChange: (leafIds: number[]) => void;
    title: string;
    placeholder: string;
}) {
    const { t } = useTranslation('import_export');
    const { t: tCatalog } = useTranslation('catalog');
    const [open, setOpen] = useState(false);
    const [pending, setPending] = useState<Set<number>>(new Set());
    const [browse, setBrowse] = useState<CategoryNode[]>([]);
    const [search, setSearch] = useState('');

    const leaves = useMemo(() => collectLeaves(tree), [tree]);
    const leafById = useMemo(() => new Map(leaves.map((l) => [l.node.id, l])), [leaves]);
    const selectedLeaves = value.map((id) => leafById.get(id)).filter((l): l is Leaf => l !== undefined);

    const searchResults = useMemo(() => {
        const q = search.trim().toLowerCase();
        if (q === '') return [];
        return leaves.filter(({ path }) => path.some((n) => n.name.toLowerCase().includes(q)));
    }, [leaves, search]);

    const openPicker = () => {
        setPending(new Set(value));
        // start browsing where the first ticked group lives
        setBrowse(selectedLeaves[0]?.path.slice(0, -1) ?? []);
        setSearch('');
        setOpen(true);
    };

    const toggle = (ids: number[], on: boolean) =>
        setPending((prev) => {
            const next = new Set(prev);
            ids.forEach((id) => (on ? next.add(id) : next.delete(id)));
            return next;
        });

    const countUnder = (node: CategoryNode) => leafIdsUnder(node).filter((id) => pending.has(id)).length;

    const everyLeafId = useMemo(() => leaves.map((l) => l.node.id), [leaves]);
    const allPending = everyLeafId.length > 0 && pending.size === everyLeafId.length;
    const allSelected = everyLeafId.length > 0 && value.length === everyLeafId.length;

    const confirm = () => {
        onChange(leaves.map((l) => l.node.id).filter((id) => pending.has(id)));
        setOpen(false);
    };

    const triggerText = (() => {
        if (selectedLeaves.length === 0) return null;
        const names = selectedLeaves.map((l) => l.node.name);
        const shown = names.slice(0, 3).join(', ');
        return names.length > 3 ? `${shown} +${names.length - 3}` : shown;
    })();

    const navColumn = (nodes: CategoryNode[], level: number) => (
        <div className={cascade.column}>
            {nodes.map((node) => {
                const isOpen = browse[level]?.id === node.id;
                const count = countUnder(node);
                const total = leafIdsUnder(node).length;
                return (
                    <div
                        key={node.id}
                        className={isOpen ? `${cascade.option} ${cascade.optionSelected} ${styles.navRow}` : `${cascade.option} ${styles.navRow}`}
                    >
                        <CheckBox
                            checked={total > 0 && count === total}
                            indeterminate={count > 0 && count < total}
                            onChange={(e) => toggle(leafIdsUnder(node), e.target.checked)}
                            accessibleName={node.name}
                        />
                        <button
                            type="button"
                            className={styles.navButton}
                            onClick={() => setBrowse((prev) => [...prev.slice(0, level), node])}
                            aria-pressed={isOpen}
                        >
                            <span>{node.name}</span>
                            <span className={styles.navMeta}>
                                {count > 0 && <span className={styles.count}>{count}</span>}
                                <Icon name="slim-arrow-right" className={cascade.optionChevron} />
                            </span>
                        </button>
                    </div>
                );
            })}
        </div>
    );

    const leafRow = (leaf: CategoryNode, pathText?: string) => (
        <label key={leaf.id} className={`${cascade.option} ${styles.leafRow}`}>
            <CheckBox checked={pending.has(leaf.id)} onChange={(e) => toggle([leaf.id], e.target.checked)} accessibleName={leaf.name} />
            <span className={styles.leafText}>
                <span>{leaf.name}</span>
                {pathText && <span className={`${cascade.muted} ${cascade.small}`}>{pathText}</span>}
            </span>
        </label>
    );

    const leafColumn = (parent: CategoryNode) => {
        const ids = parent.children.map((n) => n.id);
        const allOn = ids.length > 0 && ids.every((id) => pending.has(id));
        const someOn = ids.some((id) => pending.has(id));
        return (
            <div className={cascade.column}>
                <label className={`${cascade.option} ${styles.leafRow} ${styles.selectAll}`}>
                    <CheckBox
                        checked={allOn}
                        indeterminate={someOn && !allOn}
                        onChange={(e) => toggle(ids, e.target.checked)}
                        accessibleName={t('selectAllGroups')}
                    />
                    <span>{t('selectAllGroups')}</span>
                </label>
                {parent.children.map((leaf) => leafRow(leaf))}
            </div>
        );
    };

    // Columns: roots, then each browsed node's children; a node whose children
    // are all leaves renders them as the checkbox column.
    const columns: ReactNode[] = [navColumn(tree, 0)];
    browse.forEach((node, i) => {
        if (node.children.length === 0) return;
        const childrenAreLeaves = node.children.every((c) => c.children.length === 0);
        columns.push(childrenAreLeaves ? leafColumn(node) : navColumn(node.children, i + 1));
    });

    return (
        <div className={cascade.stack}>
            <button type="button" className={cascade.trigger} onClick={openPicker}>
                <span className={triggerText ? undefined : cascade.triggerEmpty}>
                    {allSelected
                        ? t('allGroupsSelected', { count: selectedLeaves.length })
                        : triggerText
                          ? `${t('groupsSelectedCount', { count: selectedLeaves.length })}: ${triggerText}`
                          : placeholder}
                </span>
                <Icon name="slim-arrow-right" className={cascade.chevron} />
            </button>

            <Dialog
                open={open}
                className={cascade.dialog}
                onClose={() => setOpen(false)}
                header={
                    <div className={cascade.dialogHeader}>
                        <Title level="H5" size="H5" wrappingType="Normal">
                            {title}
                        </Title>
                        <Button
                            design="Transparent"
                            icon="decline"
                            tooltip={tCatalog('cancel')}
                            accessibleName={tCatalog('cancel')}
                            onClick={() => setOpen(false)}
                        />
                    </div>
                }
                footer={
                    <Bar
                        design="Footer"
                        startContent={
                            <span className={cascade.footerNote}>
                                {t('groupsSelectedCount', { count: pending.size })}
                                {pending.size > 0 && (
                                    <Button design="Transparent" onClick={() => setPending(new Set())} style={{ marginInlineStart: '0.5rem' }}>
                                        {t('clearSelection')}
                                    </Button>
                                )}
                            </span>
                        }
                        endContent={
                            <>
                                <Button design="Emphasized" onClick={confirm} disabled={pending.size === 0}>
                                    {tCatalog('confirm')}
                                </Button>
                                <Button design="Transparent" onClick={() => setOpen(false)}>
                                    {tCatalog('cancel')}
                                </Button>
                            </>
                        }
                    />
                }
            >
                <div className={cascade.dialogBody}>
                    <div className={cascade.searchBox}>
                        <Input
                            style={{ width: '100%' }}
                            placeholder={tCatalog('categorySearchPlaceholder')}
                            value={search}
                            showClearIcon
                            icon={<Icon name="search" />}
                            onInput={(e) => setSearch(e.target.value)}
                        />
                        <label className={styles.selectEverything}>
                            <CheckBox
                                checked={allPending}
                                indeterminate={pending.size > 0 && !allPending}
                                onChange={(e) => setPending(e.target.checked ? new Set(everyLeafId) : new Set())}
                                accessibleName={t('selectAllProductGroups', { count: everyLeafId.length })}
                            />
                            <span>{t('selectAllProductGroups', { count: everyLeafId.length })}</span>
                        </label>
                    </div>

                    {search.trim() !== '' ? (
                        <div className={cascade.searchResults}>
                            {searchResults.length === 0 ? (
                                <div className={cascade.muted} style={{ padding: '1rem' }}>
                                    {tCatalog('noCategoryMatching', { query: search })}
                                </div>
                            ) : (
                                searchResults.map(({ node, path }) =>
                                    leafRow(
                                        node,
                                        path
                                            .slice(0, -1)
                                            .map((n) => n.name)
                                            .join(' > '),
                                    ),
                                )
                            )}
                        </div>
                    ) : (
                        <div className={cascade.columns}>
                            {columns.map((col, i) => (
                                <div key={i} style={{ display: 'contents' }}>
                                    {col}
                                </div>
                            ))}
                        </div>
                    )}
                </div>
            </Dialog>
        </div>
    );
}
