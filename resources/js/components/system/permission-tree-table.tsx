import listReportStyles from '@/components/list-report/list-report.module.css';
import '@ui5/webcomponents-icons/dist/collapse-all.js';
import '@ui5/webcomponents-icons/dist/expand-all.js';
import '@ui5/webcomponents-icons/dist/search.js';
import {
    AnalyticalTable,
    Button,
    CheckBox,
    Icon,
    Input,
    Tag,
    Text,
    Title,
    type AnalyticalTableCellInstance,
    type AnalyticalTableColumnDefinition,
} from '@ui5/webcomponents-react';
import { useEffect, useMemo, useRef } from 'react';
import { useTranslation } from 'react-i18next';

export interface PermissionChildDef {
    label: string;
}

export interface PermissionActionDef {
    label: string;
    children?: Record<string, PermissionChildDef>;
}

export interface PermissionResourceDef {
    label: string;
    actions: Record<string, PermissionActionDef>;
}

export interface PermissionModuleDef {
    label: string;
    resources: Record<string, PermissionResourceDef>;
}

type RowKind = 'module' | 'resource' | 'action' | 'child';

interface TreeRow {
    id: string;
    kind: RowKind;
    label: string;
    code: string;
    checked: boolean;
    indeterminate: boolean;
    granted?: number;
    total?: number;
    onToggle: () => void;
    subRows?: TreeRow[];
}

export interface PermissionTreeHandlers {
    isModuleFullyGranted: (moduleKey: string) => boolean;
    isModulePartiallyGranted: (moduleKey: string) => boolean;
    moduleGrantedResourceCount: (moduleKey: string) => number;
    isResourceFullyGranted: (resourceKey: string) => boolean;
    isResourcePartiallyGranted: (resourceKey: string) => boolean;
    isChecked: (resourceKey: string, key: string) => boolean;
    isParentIndeterminate: (resourceKey: string, actionKey: string, children?: Record<string, PermissionChildDef>) => boolean;
    toggleModuleAll: (moduleKey: string) => void;
    toggleResourceAll: (resourceKey: string) => void;
    toggleAction: (resourceKey: string, actionKey: string, children?: Record<string, PermissionChildDef>) => void;
    toggleChild: (resourceKey: string, actionKey: string, childKey: string, siblingKeys: string[]) => void;
}

interface Props {
    /** module → resource entries already filtered by the search (see role-form filteredModuleEntries) */
    moduleEntries: [string, PermissionModuleDef, [string, PermissionResourceDef][]][];
    permissions: Record<string, string[]>;
    handlers: PermissionTreeHandlers;
    search: string;
    onSearchChange: (value: string) => void;
}

const KIND_COLOR: Record<RowKind, string> = { module: '6', resource: '8', action: '10', child: '10' };

/**
 * Role permissions as a tree table (sap.ui.comp.sample.smarttable.smarttreetable): module → resource → action →
 * sub-action, each row with its own tri-state checkbox. The card/toolbar follows the SmartTable look.
 */
export function PermissionTreeTable({ moduleEntries, permissions, handlers, search, onSearchChange }: Props) {
    const { t } = useTranslation('system');
    // eslint-disable-next-line @typescript-eslint/no-explicit-any -- react-table instance (toggleAllRowsExpanded / toggleRowExpanded)
    const tableRef = useRef<any>(null);

    const rows = useMemo<TreeRow[]>(
        () =>
            moduleEntries.map(([moduleKey, module, resourceEntries]) => {
                const moduleFull = handlers.isModuleFullyGranted(moduleKey);
                const modulePartial = handlers.isModulePartiallyGranted(moduleKey);
                return {
                    id: `m:${moduleKey}`,
                    kind: 'module' as const,
                    label: module.label,
                    code: moduleKey,
                    checked: moduleFull || modulePartial,
                    indeterminate: modulePartial && !moduleFull,
                    granted: handlers.moduleGrantedResourceCount(moduleKey),
                    total: Object.keys(module.resources || {}).length,
                    onToggle: () => handlers.toggleModuleAll(moduleKey),
                    subRows: resourceEntries.map(([resourceKey, resource]) => {
                        const resourceFull = handlers.isResourceFullyGranted(resourceKey);
                        const resourcePartial = handlers.isResourcePartiallyGranted(resourceKey);
                        const actionKeys = Object.keys(resource.actions);
                        return {
                            id: `r:${resourceKey}`,
                            kind: 'resource' as const,
                            label: resource.label,
                            code: resourceKey,
                            checked: resourceFull || resourcePartial,
                            indeterminate: resourcePartial && !resourceFull,
                            granted: actionKeys.filter((a) => handlers.isChecked(resourceKey, a)).length,
                            total: actionKeys.length,
                            onToggle: () => handlers.toggleResourceAll(resourceKey),
                            subRows: Object.entries(resource.actions).map(([actionKey, action]) => {
                                const partial = handlers.isParentIndeterminate(resourceKey, actionKey, action.children);
                                const childKeys = Object.keys(action.children ?? {});
                                return {
                                    id: `a:${resourceKey}:${actionKey}`,
                                    kind: 'action' as const,
                                    label: action.label,
                                    code: actionKey,
                                    checked: handlers.isChecked(resourceKey, actionKey) || partial,
                                    indeterminate: partial,
                                    onToggle: () => handlers.toggleAction(resourceKey, actionKey, action.children),
                                    subRows: action.children
                                        ? Object.entries(action.children).map(([childKey, child]) => ({
                                              id: `c:${resourceKey}:${actionKey}.${childKey}`,
                                              kind: 'child' as const,
                                              label: child.label,
                                              code: `${actionKey}.${childKey}`,
                                              checked: handlers.isChecked(resourceKey, `${actionKey}.${childKey}`),
                                              indeterminate: false,
                                              onToggle: () => handlers.toggleChild(resourceKey, actionKey, childKey, childKeys),
                                          }))
                                        : undefined,
                                };
                            }),
                        };
                    }),
                };
            }),
        // handlers read `permissions` — rebuild the rows whenever a tick changes
        // eslint-disable-next-line react-hooks/exhaustive-deps
        [moduleEntries, permissions],
    );

    const grantedTotal = Object.values(permissions).reduce((n, keys) => n + keys.length, 0);

    // modules open on first render; a search opens everything it matched
    const searching = search.trim() !== '';
    const didInit = useRef(false);
    useEffect(() => {
        const instance = tableRef.current;
        if (!instance) return;
        if (searching) {
            instance.toggleAllRowsExpanded?.(true);
        } else if (!didInit.current) {
            rows.forEach((row) => instance.toggleRowExpanded?.(row.id, true));
        }
        didInit.current = true;
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [searching, search]);

    const columns = useMemo<AnalyticalTableColumnDefinition[]>(
        () => [
            {
                id: 'label',
                Header: t('roleFormPermissionTreeColName'),
                accessor: 'label',
                minWidth: 320,
                Cell: ({ row }: AnalyticalTableCellInstance) => {
                    const r = row.original as TreeRow;
                    return (
                        <span style={{ display: 'inline-flex', alignItems: 'center', minWidth: 0 }}>
                            <CheckBox
                                checked={r.checked}
                                indeterminate={r.indeterminate}
                                accessibleName={r.label}
                                onChange={r.onToggle}
                                onClick={(e) => e.stopPropagation()}
                            />
                            <Text maxLines={1} style={{ fontWeight: r.kind === 'module' ? 700 : r.kind === 'resource' ? 600 : 400 }}>
                                {r.label}
                            </Text>
                        </span>
                    );
                },
            },
            {
                id: 'kind',
                Header: t('roleFormPermissionTreeColLevel'),
                accessor: 'kind',
                width: 150,
                Cell: ({ row }: AnalyticalTableCellInstance) => (
                    <Tag colorScheme={KIND_COLOR[(row.original as TreeRow).kind]}>
                        {t(`roleFormPermissionTreeLevel.${(row.original as TreeRow).kind}`)}
                    </Tag>
                ),
            },
            {
                id: 'granted',
                Header: t('roleFormPermissionTreeColGranted'),
                accessor: 'granted',
                width: 170,
                Cell: ({ row }: AnalyticalTableCellInstance) => {
                    const r = row.original as TreeRow;
                    if (r.total !== undefined) {
                        const design = r.granted === r.total && r.total > 0 ? 'Positive' : (r.granted ?? 0) > 0 ? 'Critical' : 'Neutral';
                        return <Tag design={design}>{`${r.granted ?? 0} / ${r.total}`}</Tag>;
                    }
                    return r.checked && !r.indeterminate ? (
                        <Tag design="Positive">{t('roleFormPermissionTreeAllowed')}</Tag>
                    ) : r.indeterminate ? (
                        <Tag design="Critical">{t('roleFormPermissionTreePartial')}</Tag>
                    ) : (
                        <Text style={{ color: 'var(--sapContent_LabelColor)' }}>—</Text>
                    );
                },
            },
            {
                id: 'code',
                Header: t('roleFormPermissionTreeColCode'),
                accessor: 'code',
                width: 260,
                Cell: ({ row }: AnalyticalTableCellInstance) => (
                    <Text maxLines={1} style={{ color: 'var(--sapContent_LabelColor)', fontFamily: 'var(--sapFontFamily)' }}>
                        {(row.original as TreeRow).code}
                    </Text>
                ),
            },
        ],
        [t],
    );

    return (
        <div className={listReportStyles.card}>
            <div className={listReportStyles.toolbar}>
                <Title level="H3" size="H5">
                    {t('roleFormPermissionTreeTitle')} ({grantedTotal})
                </Title>
                <span className={listReportStyles.toolbarEnd}>
                    <Input
                        value={search}
                        placeholder={t('searchByName')}
                        showClearIcon
                        icon={<Icon name="search" />}
                        onInput={(e) => onSearchChange(e.target.value)}
                        style={{ width: 260 }}
                    />
                    <Button
                        design="Transparent"
                        icon="expand-all"
                        tooltip={t('roleFormExpandAll')}
                        accessibleName={t('roleFormExpandAll')}
                        onClick={() => tableRef.current?.toggleAllRowsExpanded?.(true)}
                    />
                    <Button
                        design="Transparent"
                        icon="collapse-all"
                        tooltip={t('roleFormCollapseAll')}
                        accessibleName={t('roleFormCollapseAll')}
                        onClick={() => tableRef.current?.toggleAllRowsExpanded?.(false)}
                    />
                </span>
            </div>
            <AnalyticalTable
                tableInstance={tableRef}
                data={rows as unknown as Record<string, unknown>[]}
                columns={columns}
                isTreeTable
                visibleRowCountMode="Fixed"
                visibleRows={16}
                rowHeight={44}
                scaleWidthMode="Smart"
                sortable={false}
                filterable={false}
                groupable={false}
                selectionMode="None"
                noDataText={t('noResultsFound')}
                reactTableOptions={{
                    getRowId: (row: TreeRow) => row.id,
                    autoResetExpanded: false,
                }}
            />
        </div>
    );
}
