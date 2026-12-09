import { EmptyIllustration } from '@/components/empty-illustration';
import '@ui5/webcomponents-icons/dist/collapse-all.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/expand-all.js';
import '@ui5/webcomponents-icons/dist/folder-blank.js';
import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-left-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-up-arrow.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/sys-add.js';
import '@ui5/webcomponents-icons/dist/sys-minus.js';
import {
    Button,
    Icon,
    Input,
    Table,
    TableCell,
    TableHeaderCell,
    TableHeaderRow,
    TableRow,
    TableSelectionSingle,
    Title,
    type TablePropTypes,
} from '@ui5/webcomponents-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { ColumnResizer, useColumnWidths } from '@/components/table-column-resize';

import styles from './family-structure-dnd.module.css';

export interface StructureAttribute {
    id: number;
    code: string;
    name: string;
    type: string;
}

export interface StructureGroup {
    id: number;
    code: string;
    name: string;
    attributes: StructureAttribute[];
    expanded: boolean;
}

type MoveEvent = Parameters<NonNullable<TablePropTypes['onMove']>>[0];

/** row keys: u:<attr> (available), g:<group>, a:<group>:<attr> */
type RowRef = { kind: 'available'; attrId: number } | { kind: 'group'; groupId: number } | { kind: 'attr'; groupId: number; attrId: number };

function parseKey(key: string | null | undefined): RowRef | null {
    if (!key) return null;
    const [kind, a, b] = key.split(':');
    if (kind === 'u') return { kind: 'available', attrId: Number(a) };
    if (kind === 'g') return { kind: 'group', groupId: Number(a) };
    if (kind === 'a') return { kind: 'attr', groupId: Number(a), attrId: Number(b) };
    return null;
}

const keyOf = (element: HTMLElement | null | undefined) => parseKey(element?.getAttribute('row-key'));

interface Props {
    groups: StructureGroup[];
    available: StructureAttribute[];
    /** place from Available (sourceGroupId null) / move between or within groups; index = position among the target group's other attributes */
    onPlaceOrMove: (attr: StructureAttribute, sourceGroupId: number | null, targetGroupId: number, index?: number) => void;
    onRemoveFromGroup: (attr: StructureAttribute, groupId: number) => void;
    onSetGroupOrder: (groupIds: number[]) => void;
    onToggleGroup: (groupId: number) => void;
    onRemoveGroup: (groupId: number) => void;
    onAddToAnotherGroup: (element: HTMLElement, attr: StructureAttribute, groupId: number) => void;
    /** true (and shows the "add a group first" warning) when there is no group to drop into yet */
    requireGroup: () => boolean;
}

/**
 * Attribute family structure editor in the sap.ui.table "DnD" sample layout:
 * Available attributes on the left, the family structure (groups with their
 * attributes) on the right, → / ← buttons between them and ↑ / ↓ on the
 * right table. Rows drag between the tables and reorder within the right one
 * (UI5 Table drag and drop — movable rows, Before / After drop positions).
 */
export function FamilyStructureDnD({
    groups,
    available,
    onPlaceOrMove,
    onRemoveFromGroup,
    onSetGroupOrder,
    onToggleGroup,
    onRemoveGroup,
    onAddToAnotherGroup,
    requireGroup,
}: Props) {
    const { t } = useTranslation('catalog');
    const [availableSearch, setAvailableSearch] = useState('');
    const { widths, setWidth } = useColumnWidths('attribute-family-structure');
    const resizer = (key: string) => <ColumnResizer onResize={(width, done) => setWidth(key, width, done)} />;
    const [structureSearch, setStructureSearch] = useState('');
    const [selectedAvailable, setSelectedAvailable] = useState<string>('');
    const [selectedStructure, setSelectedStructure] = useState<string>('');

    const label = (a: StructureAttribute) => a.name || a.code;
    const matches = (a: StructureAttribute, q: string) => !q || label(a).toLowerCase().includes(q) || a.code.toLowerCase().includes(q);

    const availableQuery = availableSearch.trim().toLowerCase();
    const visibleAvailable = useMemo(() => available.filter((a) => matches(a, availableQuery)), [available, availableQuery]); // eslint-disable-line react-hooks/exhaustive-deps
    const structureQuery = structureSearch.trim().toLowerCase();

    // how many groups each attribute sits in (an attribute may be placed in several)
    const placements = useMemo(() => {
        const count = new Map<number, number>();
        groups.forEach((g) => g.attributes.forEach((a) => count.set(a.id, (count.get(a.id) ?? 0) + 1)));
        return count;
    }, [groups]);

    const groupById = (id: number) => groups.find((g) => g.id === id);
    const attrIn = (groupId: number, attrId: number) => groupById(groupId)?.attributes.find((a) => a.id === attrId);
    const availableAttr = (attrId: number) => available.find((a) => a.id === attrId);

    /**
     * Where a drop on `dest` (with placement) lands an attribute: the target group and the index
     * among that group's attributes once `movingAttrId` is taken out of it.
     */
    const attributeTarget = (dest: RowRef, placement: string, movingAttrId: number): { groupId: number; index: number } | null => {
        if (dest.kind === 'attr') {
            const group = groupById(dest.groupId);
            if (!group) return null;
            const others = group.attributes.filter((a) => a.id !== movingAttrId);
            const at = others.findIndex((a) => a.id === dest.attrId);
            if (at === -1) return { groupId: group.id, index: others.length };
            return { groupId: group.id, index: placement === 'After' ? at + 1 : at };
        }
        if (dest.kind === 'group') {
            const gi = groups.findIndex((g) => g.id === dest.groupId);
            if (gi === -1) return null;
            // above a group header = end of the previous group; on / below it = top of this group
            if (placement === 'Before' && gi > 0) {
                const prev = groups[gi - 1];
                return { groupId: prev.id, index: prev.attributes.filter((a) => a.id !== movingAttrId).length };
            }
            return { groupId: dest.groupId, index: 0 };
        }
        return null;
    };

    const groupOrderAfterDrop = (movingGroupId: number, dest: RowRef, placement: string): number[] | null => {
        const destGroupId = dest.kind === 'group' || dest.kind === 'attr' ? dest.groupId : null;
        if (destGroupId === null || destGroupId === movingGroupId) return null;
        const ids = groups.map((g) => g.id).filter((id) => id !== movingGroupId);
        const at = ids.indexOf(destGroupId);
        // dropping onto one of a group's attribute rows puts the moved group after that group
        const after = placement === 'After' || dest.kind === 'attr';
        ids.splice(after ? at + 1 : at, 0, movingGroupId);
        return ids;
    };

    // ── right table (structure) ───────────────────────────────────────────
    const onStructureMoveOver: TablePropTypes['onMoveOver'] = (e) => {
        const source = keyOf(e.detail.source.element);
        const dest = keyOf(e.detail.destination.element);
        if (!source || !dest || dest.kind === 'available') return;
        const placement = e.detail.destination.placement;
        if (source.kind === 'group') {
            if (placement !== 'On' && groupOrderAfterDrop(source.groupId, dest, placement)) e.preventDefault();
            return;
        }
        // attributes: Before / After a row, or On a group header (= top of that group)
        if (placement === 'On' && dest.kind !== 'group') return;
        e.preventDefault();
    };

    const onStructureMove = (e: MoveEvent) => {
        const source = keyOf(e.detail.source.element);
        const dest = keyOf(e.detail.destination.element);
        const placement = e.detail.destination.placement;
        if (!source || !dest) return;

        if (source.kind === 'group') {
            const order = groupOrderAfterDrop(source.groupId, dest, placement);
            if (order) onSetGroupOrder(order);
            return;
        }
        const attr = source.kind === 'available' ? availableAttr(source.attrId) : attrIn(source.groupId, source.attrId);
        if (!attr) return;
        if (source.kind === 'available' && requireGroup()) return;
        const target = attributeTarget(dest, placement, attr.id);
        if (!target) return;
        onPlaceOrMove(attr, source.kind === 'attr' ? source.groupId : null, target.groupId, target.index);
        setSelectedStructure(`a:${target.groupId}:${attr.id}`);
    };

    // ── left table (available) — dropping a structure attribute here takes it out of its group ──
    const onAvailableMoveOver: TablePropTypes['onMoveOver'] = (e) => {
        if (keyOf(e.detail.source.element)?.kind === 'attr') e.preventDefault();
    };
    const onAvailableMove = (e: MoveEvent) => {
        const source = keyOf(e.detail.source.element);
        if (source?.kind !== 'attr') return;
        const attr = attrIn(source.groupId, source.attrId);
        if (attr) onRemoveFromGroup(attr, source.groupId);
    };

    // ── buttons (same as the sample: → / ← between the tables, ↑ / ↓ on the right one) ──
    const selectedRef = parseKey(selectedStructure);
    const selectedAvailableRef = parseKey(selectedAvailable);

    const moveToStructure = () => {
        if (selectedAvailableRef?.kind !== 'available') return;
        const attr = availableAttr(selectedAvailableRef.attrId);
        if (!attr || requireGroup()) return;
        // into the group of the selected structure row, else the first group
        const targetGroupId = selectedRef && selectedRef.kind !== 'available' ? selectedRef.groupId : groups[0].id;
        onPlaceOrMove(attr, null, targetGroupId);
        // keep the flow going: select the next available row
        const idx = visibleAvailable.findIndex((a) => a.id === attr.id);
        const next = visibleAvailable[idx + 1] ?? visibleAvailable[idx - 1];
        setSelectedAvailable(next && next.id !== attr.id ? `u:${next.id}` : '');
    };

    const moveToAvailable = () => {
        if (selectedRef?.kind !== 'attr') return;
        const attr = attrIn(selectedRef.groupId, selectedRef.attrId);
        if (attr) onRemoveFromGroup(attr, selectedRef.groupId);
        setSelectedStructure('');
    };

    const moveSelected = (direction: -1 | 1) => {
        if (!selectedRef || selectedRef.kind === 'available') return;
        if (selectedRef.kind === 'group') {
            const ids = groups.map((g) => g.id);
            const i = ids.indexOf(selectedRef.groupId);
            const j = i + direction;
            if (i === -1 || j < 0 || j >= ids.length) return;
            [ids[i], ids[j]] = [ids[j], ids[i]];
            onSetGroupOrder(ids);
            return;
        }
        const group = groupById(selectedRef.groupId);
        const attr = attrIn(selectedRef.groupId, selectedRef.attrId);
        if (!group || !attr) return;
        const i = group.attributes.findIndex((a) => a.id === attr.id);
        const j = i + direction;
        if (j < 0 || j >= group.attributes.length) return;
        onPlaceOrMove(attr, group.id, group.id, j);
    };

    const canMoveUp = (() => {
        if (!selectedRef || selectedRef.kind === 'available') return false;
        if (selectedRef.kind === 'group') return groups.findIndex((g) => g.id === selectedRef.groupId) > 0;
        return (groupById(selectedRef.groupId)?.attributes.findIndex((a) => a.id === selectedRef.attrId) ?? 0) > 0;
    })();
    const canMoveDown = (() => {
        if (!selectedRef || selectedRef.kind === 'available') return false;
        if (selectedRef.kind === 'group') {
            const i = groups.findIndex((g) => g.id === selectedRef.groupId);
            return i !== -1 && i < groups.length - 1;
        }
        const list = groupById(selectedRef.groupId)?.attributes ?? [];
        const i = list.findIndex((a) => a.id === selectedRef.attrId);
        return i !== -1 && i < list.length - 1;
    })();

    // expand / collapse every group at once (a search shows every matching group open anyway)
    const allExpanded = groups.every((g) => g.expanded);
    const allCollapsed = groups.every((g) => !g.expanded);
    const setAllExpanded = (expanded: boolean) => groups.filter((g) => g.expanded !== expanded).forEach((g) => onToggleGroup(g.id));

    // ── rows ──────────────────────────────────────────────────────────────
    const structureRows = groups.flatMap((group) => {
        const attrs = structureQuery ? group.attributes.filter((a) => matches(a, structureQuery)) : group.attributes;
        if (structureQuery && attrs.length === 0) return [];
        const expanded = structureQuery ? true : group.expanded;
        const header = (
            <TableRow key={`g:${group.id}`} rowKey={`g:${group.id}`} movable className={styles.groupRow}>
                <TableCell>
                    <div className={styles.groupCell}>
                        <Button
                            design="Transparent"
                            className={styles.toggle}
                            icon={expanded ? 'navigation-down-arrow' : 'navigation-right-arrow'}
                            accessibleName={group.name}
                            onClick={(e) => {
                                e.stopPropagation();
                                onToggleGroup(group.id);
                            }}
                        />
                        <Icon name="folder-blank" className={styles.mutedIcon} />
                        <span className={styles.groupName}>{group.name}</span>
                        <span className={styles.count}>{group.attributes.length}</span>
                    </div>
                </TableCell>
                <TableCell>
                    <span className={styles.secondary}>{group.code}</span>
                </TableCell>
                <TableCell horizontalAlign="End">
                    <Button
                        design="Transparent"
                        icon="delete"
                        tooltip={t('familyStructure.removeGroup')}
                        accessibleName={t('familyStructure.removeGroup')}
                        className={styles.negative}
                        onClick={(e) => {
                            e.stopPropagation();
                            onRemoveGroup(group.id);
                            if (selectedRef && selectedRef.kind !== 'available' && selectedRef.groupId === group.id) setSelectedStructure('');
                        }}
                    />
                </TableCell>
            </TableRow>
        );
        if (!expanded) return [header];
        const rows = attrs.map((attr) => {
            const placed = placements.get(attr.id) ?? 0;
            return (
                <TableRow key={`a:${group.id}:${attr.id}`} rowKey={`a:${group.id}:${attr.id}`} movable>
                    <TableCell>
                        <div className={styles.attrCell}>
                            <span>{label(attr)}</span>
                            {placed > 1 && (
                                <span className={styles.multiBadge} title={t('attributeInMultipleGroups', { count: placed })}>
                                    ×{placed}
                                </span>
                            )}
                        </div>
                    </TableCell>
                    <TableCell>
                        <span className={styles.secondary}>{attr.code}</span>
                    </TableCell>
                    <TableCell horizontalAlign="End">
                        <div className={styles.rowActions}>
                            <Button
                                design="Transparent"
                                icon="sys-add"
                                tooltip={t('addToAnotherGroup')}
                                accessibleName={t('addToAnotherGroup')}
                                onClick={(e) => {
                                    e.stopPropagation();
                                    onAddToAnotherGroup(e.currentTarget as HTMLElement, attr, group.id);
                                }}
                            />
                            <Button
                                design="Transparent"
                                icon="sys-minus"
                                tooltip={t('removeFromThisGroup')}
                                accessibleName={t('removeFromThisGroup')}
                                onClick={(e) => {
                                    e.stopPropagation();
                                    onRemoveFromGroup(attr, group.id);
                                }}
                            />
                        </div>
                    </TableCell>
                </TableRow>
            );
        });
        if (!structureQuery && group.attributes.length === 0) {
            rows.push(
                <TableRow key={`e:${group.id}`} rowKey={`g:${group.id}:empty`} className={styles.emptyRow}>
                    <TableCell>
                        <span className={styles.dropHint}>{t('familyStructure.dropHere')}</span>
                    </TableCell>
                    <TableCell />
                    <TableCell />
                </TableRow>,
            );
        }
        return [header, ...rows];
    });

    return (
        <div className={styles.layout}>
            {/* left: available (unassigned) attributes */}
            <div className={styles.pane}>
                <div className={styles.toolbar}>
                    <Title level="H6" size="H6">
                        {t('familyStructure.availableTitle')} ({available.length})
                    </Title>
                    <Input
                        value={availableSearch}
                        onInput={(e) => setAvailableSearch(e.target.value)}
                        placeholder={t('familyStructure.search')}
                        icon={<Icon name="search" />}
                        showClearIcon
                        className={styles.search}
                    />
                </div>
                <div className={styles.scroll}>
                    <Table
                        className={styles.table}
                        onMoveOver={onAvailableMoveOver}
                        onMove={onAvailableMove}
                        noData={
                            <div className={styles.noData}>
                                <EmptyIllustration title={t('familyStructure.availableEmpty')} name="NoEntries" />
                            </div>
                        }
                        features={
                            <TableSelectionSingle selected={selectedAvailable} onChange={(e) => setSelectedAvailable(e.target.selected ?? '')} />
                        }
                        headerRow={
                            <TableHeaderRow sticky>
                                <TableHeaderCell width={widths['available.name']}>
                                    {t('familyStructure.colName')}
                                    {resizer('available.name')}
                                </TableHeaderCell>
                                <TableHeaderCell width={widths['available.code'] ?? '40%'}>
                                    {t('familyStructure.colCode')}
                                    {resizer('available.code')}
                                </TableHeaderCell>
                            </TableHeaderRow>
                        }
                    >
                        {visibleAvailable.map((attr) => (
                            <TableRow key={`u:${attr.id}`} rowKey={`u:${attr.id}`} movable>
                                <TableCell>{label(attr)}</TableCell>
                                <TableCell>
                                    <span className={styles.secondary}>{attr.code}</span>
                                </TableCell>
                            </TableRow>
                        ))}
                    </Table>
                </div>
            </div>

            {/* the sample's → / ← buttons */}
            <div className={styles.transfer}>
                <Button
                    icon="navigation-right-arrow"
                    tooltip={t('familyStructure.moveToGroup')}
                    accessibleName={t('familyStructure.moveToGroup')}
                    disabled={selectedAvailableRef?.kind !== 'available'}
                    onClick={moveToStructure}
                />
                <Button
                    icon="navigation-left-arrow"
                    tooltip={t('familyStructure.moveToAvailable')}
                    accessibleName={t('familyStructure.moveToAvailable')}
                    disabled={selectedRef?.kind !== 'attr'}
                    onClick={moveToAvailable}
                />
            </div>

            {/* right: the family structure */}
            <div className={styles.pane}>
                <div className={styles.toolbar}>
                    <Title level="H6" size="H6">
                        {t('familyStructure.structureTitle')}
                    </Title>
                    <div className={styles.toolbarEnd}>
                        <Input
                            value={structureSearch}
                            onInput={(e) => setStructureSearch(e.target.value)}
                            placeholder={t('familyStructure.search')}
                            icon={<Icon name="search" />}
                            showClearIcon
                            className={styles.search}
                        />
                        <Button
                            design="Transparent"
                            icon="expand-all"
                            tooltip={t('familyStructure.expandAll')}
                            accessibleName={t('familyStructure.expandAll')}
                            disabled={groups.length === 0 || allExpanded || structureQuery !== ''}
                            onClick={() => setAllExpanded(true)}
                        />
                        <Button
                            design="Transparent"
                            icon="collapse-all"
                            tooltip={t('familyStructure.collapseAll')}
                            accessibleName={t('familyStructure.collapseAll')}
                            disabled={groups.length === 0 || allCollapsed || structureQuery !== ''}
                            onClick={() => setAllExpanded(false)}
                        />
                        <Button
                            design="Transparent"
                            icon="navigation-up-arrow"
                            tooltip={t('familyStructure.moveUp')}
                            accessibleName={t('familyStructure.moveUp')}
                            disabled={!canMoveUp}
                            onClick={() => moveSelected(-1)}
                        />
                        <Button
                            design="Transparent"
                            icon="navigation-down-arrow"
                            tooltip={t('familyStructure.moveDown')}
                            accessibleName={t('familyStructure.moveDown')}
                            disabled={!canMoveDown}
                            onClick={() => moveSelected(1)}
                        />
                    </div>
                </div>
                <div className={styles.scroll}>
                    <Table
                        className={styles.table}
                        onMoveOver={onStructureMoveOver}
                        onMove={onStructureMove}
                        noData={
                            <div className={styles.noData}>
                                <EmptyIllustration
                                    title={
                                        groups.length === 0
                                            ? t('noGroupsAssignedYet')
                                            : t('familyStructure.noMatches', { query: structureSearch.trim() })
                                    }
                                    name={groups.length === 0 ? 'NoEntries' : 'NoSearchResults'}
                                />
                            </div>
                        }
                        features={
                            <TableSelectionSingle
                                selected={selectedStructure}
                                onChange={(e) => {
                                    const key = e.target.selected ?? '';
                                    // the "drop here" placeholder row isn't a real selection
                                    setSelectedStructure(key.endsWith(':empty') ? '' : key);
                                }}
                            />
                        }
                        headerRow={
                            <TableHeaderRow sticky>
                                <TableHeaderCell width={widths['structure.name']}>
                                    {t('familyStructure.colName')}
                                    {resizer('structure.name')}
                                </TableHeaderCell>
                                <TableHeaderCell width={widths['structure.code'] ?? '30%'}>
                                    {t('familyStructure.colCode')}
                                    {resizer('structure.code')}
                                </TableHeaderCell>
                                <TableHeaderCell width="6rem" horizontalAlign="End">
                                    {''}
                                </TableHeaderCell>
                            </TableHeaderRow>
                        }
                    >
                        {structureRows}
                    </Table>
                </div>
                <span className={styles.caption}>{t('familyStructure.hint')}</span>
            </div>
        </div>
    );
}
