import { xsrfToken } from '@/lib/csrf';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/employee.js';
import '@ui5/webcomponents-icons/dist/group.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import {
    Bar,
    BusyIndicator,
    Button,
    CheckBox,
    Dialog,
    Icon,
    Input,
    Link,
    MessageStrip,
    MultiComboBox,
    MultiComboBoxItem,
    RadioButton,
    Text,
    Title,
} from '@ui5/webcomponents-react';
import { useEffect, useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { WorkGridColumnsDialog, type AttributeOption } from './work-grid-columns-dialog';
import styles from './work-grids.module.css';

type Access = 'manage' | 'edit' | 'view' | 'none';
type FieldMode = 'all' | 'custom';
interface FieldTick {
    view: boolean;
    add: boolean;
    edit: boolean;
}
interface Entry {
    access: Access;
    field_mode: FieldMode;
    fields: Record<string, FieldTick>;
}
interface GridRef {
    id: number;
    name: string;
    columns: { id: number; code: string; name: string }[];
}
/** a PIM role: what it gets comes from the role page — shown here, not set */
interface SystemRole {
    id: number;
    label: string;
    access: Access;
    edit_status: boolean;
    edit_data: boolean;
    limits: { view: number[]; edit: number[] };
    /** the grids ticked for it here: the only ones it sees (a manage role sees them all) */
    scope: number[];
}
/** made here: its members, user by user, and per grid a level and field permissions (id < 0 = not saved yet) */
interface CustomRole {
    id: number;
    name: string;
    members: number[];
    entries: Record<string, Entry>;
}
interface UserRef {
    id: number;
    name: string;
    username: string;
}
interface Payload {
    grids: GridRef[];
    systemRoles: SystemRole[];
    customRoles: CustomRole[];
    users: UserRef[];
}
type Selected = { kind: 'system' | 'custom'; id: number } | null;

const LEVELS: Access[] = ['manage', 'edit', 'view', 'none'];
const NO_ENTRY: Entry = { access: 'none', field_mode: 'all', fields: {} };
const writes = (access: Access) => access === 'edit' || access === 'manage';

/**
 * Lark-Base-style Advanced permissions of the work grids. System roles are the PIM's roles,
 * shown with what the role page gives them; Custom roles are made here — their members, and per
 * grid a table level and which fields they view / add / edit. Everything is kept until Save.
 */
export function AdvancedPermissionsDialog({
    open,
    onClose,
    initialGridId,
    attributeOptions,
    attributeFamilies,
}: {
    open: boolean;
    onClose: () => void;
    initialGridId?: number;
    /** for Customize Field (the grid's columns), here with the grid's permissions */
    attributeOptions: AttributeOption[];
    attributeFamilies: AttributeOption[];
}) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const [loading, setLoading] = useState(false);
    const [grids, setGrids] = useState<GridRef[]>([]);
    const [systemRoles, setSystemRoles] = useState<SystemRole[]>([]);
    const [customRoles, setCustomRoles] = useState<CustomRole[]>([]);
    const [users, setUsers] = useState<UserRef[]>([]);
    const [deleted, setDeleted] = useState<number[]>([]);
    const [dirty, setDirty] = useState(false);
    const [selected, setSelected] = useState<Selected>(null);
    const [gridId, setGridId] = useState<number | null>(null);
    const [gridSearch, setGridSearch] = useState('');
    const [fieldSearch, setFieldSearch] = useState('');
    const [saving, setSaving] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [columnsOpen, setColumnsOpen] = useState(false);

    useEffect(() => {
        if (!open) return;
        let active = true;
        setLoading(true);
        setDeleted([]);
        setDirty(false);
        setError(null);
        fetch('/catalog/work-grids/permissions', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() } })
            .then((res) => (res.ok ? (res.json() as Promise<Payload>) : null))
            .then((body) => {
                if (!active || !body) return;
                setGrids(body.grids);
                setSystemRoles(body.systemRoles);
                setCustomRoles(body.customRoles.map((r) => ({ ...r, entries: { ...r.entries } })));
                setUsers(body.users);
                setSelected(
                    body.customRoles[0]
                        ? { kind: 'custom', id: body.customRoles[0].id }
                        : body.systemRoles[0]
                          ? { kind: 'system', id: body.systemRoles[0].id }
                          : null,
                );
                setGridId(body.grids.find((g) => g.id === initialGridId)?.id ?? body.grids[0]?.id ?? null);
            })
            .finally(() => active && setLoading(false));
        return () => {
            active = false;
        };
    }, [open, initialGridId]);

    const grid = grids.find((g) => g.id === gridId) ?? null;
    const attributeById = useMemo(() => new Map(attributeOptions.map((a) => [a.id, a])), [attributeOptions]);
    const columnsSaved = (id: number, columns: number[]) => {
        setError(null);
        setGrids((prev) =>
            prev.map((g) =>
                g.id === id
                    ? {
                          ...g,
                          columns: columns
                              .map((c) => attributeById.get(c))
                              .filter((a): a is AttributeOption => !!a)
                              .map((a) => ({ ...a })),
                      }
                    : g,
            ),
        );
    };
    const systemRole = selected?.kind === 'system' ? (systemRoles.find((r) => r.id === selected.id) ?? null) : null;
    const customRole = selected?.kind === 'custom' ? (customRoles.find((r) => r.id === selected.id) ?? null) : null;
    const entry = customRole && grid ? (customRole.entries[grid.id] ?? NO_ENTRY) : null;

    const changeRole = (id: number, next: (role: CustomRole) => CustomRole) => {
        setCustomRoles((prev) => prev.map((r) => (r.id === id ? next(r) : r)));
        setDirty(true);
    };
    const update = (next: Partial<Entry>) => {
        if (!customRole || !grid || !entry) return;
        changeRole(customRole.id, (r) => ({ ...r, entries: { ...r.entries, [grid.id]: { ...entry, ...next } } }));
    };

    const changeSystemRole = (id: number, next: (role: SystemRole) => SystemRole) => {
        setSystemRoles((prev) => prev.map((r) => (r.id === id ? next(r) : r)));
        setDirty(true);
    };
    const setInScope = (role: SystemRole, gridId: number, on: boolean) =>
        changeSystemRole(role.id, (r) => ({ ...r, scope: on ? [...new Set([...r.scope, gridId])] : r.scope.filter((id) => id !== gridId) }));
    /** what a system role gets in a grid: its role-page level, or none outside its chosen grids */
    const systemLevel = (role: SystemRole, g: GridRef): Access => (role.access !== 'manage' && !role.scope.includes(g.id) ? 'none' : role.access);

    const addRole = () => {
        const id = Math.min(0, ...customRoles.map((r) => r.id)) - 1;
        setCustomRoles((prev) => [...prev, { id, name: t('workGrids.newRoleName', { n: prev.length + 1 }), members: [], entries: {} }]);
        setSelected({ kind: 'custom', id });
        setDirty(true);
    };
    const removeRole = (role: CustomRole) => {
        setCustomRoles((prev) => prev.filter((r) => r.id !== role.id));
        if (role.id > 0) setDeleted((prev) => [...prev, role.id]);
        setSelected(null);
        setDirty(true);
    };

    const setAccess = (access: Access) => {
        if (!entry) return;
        // a level without writes can't keep add/edit ticks
        const fields = writes(access)
            ? entry.fields
            : Object.fromEntries(Object.entries(entry.fields).map(([id, f]) => [id, { ...f, add: false, edit: false }]));
        update({ access, fields, field_mode: access === 'manage' ? 'all' : entry.field_mode });
    };

    const setFieldMode = (mode: FieldMode) => {
        if (!entry || !grid) return;
        // starting a custom list: tick what "all" gave, so nothing is lost until unticked
        const fields =
            mode === 'custom' && Object.keys(entry.fields).length === 0
                ? Object.fromEntries(grid.columns.map((c) => [String(c.id), { view: true, add: writes(entry.access), edit: writes(entry.access) }]))
                : entry.fields;
        update({ field_mode: mode, fields });
    };

    const ticked = (current: FieldTick, key: keyof FieldTick, value: boolean): FieldTick => {
        // adding or editing needs viewing; no viewing, nothing else
        if (key === 'view' && !value) return { view: false, add: false, edit: false };
        const next = { ...current, [key]: value };
        return key !== 'view' && value ? { ...next, view: true } : next;
    };
    const tick = (attributeId: number, key: keyof FieldTick, value: boolean) => {
        if (!entry) return;
        update({
            fields: { ...entry.fields, [attributeId]: ticked(entry.fields[attributeId] ?? { view: false, add: false, edit: false }, key, value) },
        });
    };
    const tickAll = (key: keyof FieldTick, value: boolean) => {
        if (!entry || !grid) return;
        const fields = { ...entry.fields };
        for (const c of grid.columns) fields[c.id] = ticked(fields[c.id] ?? { view: false, add: false, edit: false }, key, value);
        update({ fields });
    };

    const blankName = customRoles.some((r) => r.name.trim() === '');
    const save = () => {
        if (!dirty) return onClose();
        setSaving(true);
        setError(null);
        router.put(
            '/catalog/work-grids/permissions',
            {
                deleted,
                system: systemRoles
                    .filter((r) => r.access !== 'manage')
                    .map((r) => ({ role_id: r.id, grids: r.scope.filter((id) => grids.some((g) => g.id === id)) })),
                roles: customRoles.map((r) => ({
                    id: r.id > 0 ? r.id : null,
                    name: r.name.trim(),
                    members: r.members,
                    entries: grids
                        .map((g) => ({ grid_id: g.id, ...(r.entries[g.id] ?? NO_ENTRY) }))
                        .filter((e) => e.access !== 'none')
                        .map((e) => ({
                            grid_id: e.grid_id,
                            access: e.access,
                            field_mode: e.field_mode,
                            fields: Object.entries(e.fields).map(([attributeId, f]) => ({ attribute_id: Number(attributeId), ...f })),
                        })),
                })),
            },
            {
                preserveScroll: true,
                onSuccess: () => onClose(),
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
                onFinish: () => setSaving(false),
            },
        );
    };

    const levelLabel = (access: Access) => t(`workGrids.access_${access}`);
    const levelOf = (g: GridRef): Access => (systemRole ? systemLevel(systemRole, g) : (customRole?.entries[g.id]?.access ?? 'none'));
    const shownGrids = useMemo(() => {
        const term = gridSearch.trim().toLowerCase();
        return term ? grids.filter((g) => g.name.toLowerCase().includes(term)) : grids;
    }, [grids, gridSearch]);
    const shownColumns = useMemo(() => {
        const term = fieldSearch.trim().toLowerCase();
        const columns = grid?.columns ?? [];
        return term ? columns.filter((c) => `${c.name} ${c.code}`.toLowerCase().includes(term)) : columns;
    }, [grid, fieldSearch]);

    const allChecked = (key: keyof FieldTick) => !!grid && grid.columns.length > 0 && grid.columns.every((c) => entry?.fields[c.id]?.[key]);
    const someChecked = (key: keyof FieldTick) => !!grid && grid.columns.some((c) => entry?.fields[c.id]?.[key]);

    const roleButton = (kind: 'system' | 'custom', id: number, label: string) => (
        <button
            key={`${kind}-${id}`}
            type="button"
            className={`${styles.permItem} ${selected?.kind === kind && selected.id === id ? styles.permItemSelected : ''}`}
            onClick={() => setSelected({ kind, id })}
        >
            <Icon name={kind === 'system' ? 'employee' : 'group'} className={styles.tabIcon} />
            <span className={styles.tabText}>{label || '—'}</span>
        </button>
    );

    const fieldSearchInput = (
        <Input
            value={fieldSearch}
            placeholder={t('workGrids.searchFields')}
            icon={<Icon name="search" />}
            onInput={(e) => setFieldSearch(e.target.value ?? '')}
            style={{ width: '100%', maxWidth: '24rem' }}
        />
    );

    /** a system role: the role page decides — the level, and the fields its Attribute Access opens */
    const systemSettings = (role: SystemRole, g: GridRef) => {
        const level = systemLevel(role, g);
        const limitView = new Set(role.limits.view);
        const limitEdit = new Set(role.limits.edit);
        const dataWrites = role.access === 'manage' || (role.access === 'edit' && role.edit_data);
        const from = [
            'List Work Grids',
            role.access === 'manage' && 'Manage Work Grids',
            role.edit_status && 'Edit Work Status',
            role.edit_data && 'Edit Work Data',
        ].filter(Boolean);
        const chosen = role.scope.filter((id) => grids.some((x) => x.id === id)).length;
        return (
            <>
                {role.access !== 'none' && (
                    <section className={styles.permCard}>
                        <span className={styles.permCardTitle}>{t('workGrids.scopeTitle')}</span>
                        <CheckBox
                            text={t('workGrids.scopeThisGrid', { name: g.name })}
                            checked={role.access === 'manage' || role.scope.includes(g.id)}
                            disabled={role.access === 'manage'}
                            onChange={(e) => setInScope(role, g.id, e.target.checked)}
                        />
                        <span className={styles.permHint}>
                            {role.access === 'manage' ? t('workGrids.scopeManage') : t('workGrids.scopeHelp', { count: chosen, total: grids.length })}
                        </span>
                    </section>
                )}
                <section className={styles.permCard}>
                    <span className={styles.permCardTitle}>{t('workGrids.tablePermissions')}</span>
                    <Text style={{ fontWeight: 600 }}>{levelLabel(level)}</Text>
                    <span className={styles.permHint}>
                        {role.access === 'none'
                            ? t('workGrids.systemNoList')
                            : level === 'none'
                              ? t('workGrids.scopeNotChosen')
                              : t('workGrids.systemFrom', { perms: from.join(', ') })}{' '}
                        <Link href={`/system/roles/${role.id}/edit`} target="_blank">
                            {t('workGrids.editOnRolePage')}
                        </Link>
                    </span>
                </section>
                {level !== 'none' && (
                    <section className={styles.permCard}>
                        <span className={styles.permCardTitle}>{t('workGrids.fieldPermissions')}</span>
                        <span className={styles.permHint}>{t('workGrids.systemFields')}</span>
                        {g.columns.length === 0 ? (
                            <span className={styles.permHint}>{t('workGrids.permNoColumns')}</span>
                        ) : (
                            <>
                                {fieldSearchInput}
                                <table className={styles.permTable}>
                                    <thead>
                                        <tr>
                                            <th>{t('workGrids.field')}</th>
                                            <th className={styles.permCheckCol}>{t('workGrids.can_view_all')}</th>
                                            <th className={styles.permCheckCol}>{t('workGrids.can_edit_all')}</th>
                                        </tr>
                                    </thead>
                                    <tbody>
                                        {shownColumns.map((c) => (
                                            <tr key={c.id}>
                                                <td>
                                                    <span>{c.name}</span> <span className={styles.permCode}>{c.code}</span>
                                                </td>
                                                <td className={styles.permCheckCol}>
                                                    <CheckBox
                                                        disabled
                                                        checked={limitView.has(c.id)}
                                                        accessibleName={`${t('workGrids.can_view_all')} ${c.name}`}
                                                    />
                                                </td>
                                                <td className={styles.permCheckCol}>
                                                    <CheckBox
                                                        disabled
                                                        checked={dataWrites && limitEdit.has(c.id)}
                                                        accessibleName={`${t('workGrids.can_edit_all')} ${c.name}`}
                                                    />
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </>
                        )}
                    </section>
                )}
            </>
        );
    };

    /** a custom role: its members, then the chosen grid's level and field permissions */
    const customSettings = (role: CustomRole) => (
        <>
            <div className={styles.permRoleHead}>
                <Input
                    value={role.name}
                    maxlength={100}
                    accessibleName={t('workGrids.roleName')}
                    valueState={role.name.trim() === '' ? 'Negative' : 'None'}
                    onInput={(e) => changeRole(role.id, (r) => ({ ...r, name: e.target.value ?? '' }))}
                    style={{ flex: 1, maxWidth: '24rem' }}
                />
                <Button design="Transparent" icon="delete" onClick={() => removeRole(role)}>
                    {t('workGrids.deleteRole')}
                </Button>
            </div>

            <section className={styles.permCard}>
                <span className={styles.permCardTitle}>{t('workGrids.members')}</span>
                <MultiComboBox
                    style={{ width: '100%' }}
                    placeholder={t('workGrids.membersPlaceholder')}
                    selectedValues={role.members.map(String)}
                    onSelectionChange={(e) =>
                        changeRole(role.id, (r) => ({
                            ...r,
                            members: e.detail.items.map((item) => Number(item.value)).filter((id) => !Number.isNaN(id)),
                        }))
                    }
                >
                    {users.map((u) => (
                        <MultiComboBoxItem
                            key={u.id}
                            value={String(u.id)}
                            text={u.name}
                            additionalText={u.name === u.username ? undefined : u.username}
                        />
                    ))}
                </MultiComboBox>
                <span className={styles.permHint}>{t('workGrids.membersHelp')}</span>
            </section>

            {grid && entry && (
                <>
                    <Title level="H6" size="H6">
                        {grid.name}
                    </Title>
                    <section className={styles.permCard}>
                        <span className={styles.permCardTitle}>{t('workGrids.tablePermissions')}</span>
                        <div className={styles.permRadios}>
                            {LEVELS.map((level) => (
                                <RadioButton
                                    key={level}
                                    name={`access-${grid.id}-${role.id}`}
                                    text={levelLabel(level)}
                                    checked={entry.access === level}
                                    onChange={() => setAccess(level)}
                                />
                            ))}
                        </div>
                        <span className={styles.permHint}>{t(`workGrids.access_${entry.access}_help`)}</span>
                    </section>

                    {(entry.access === 'view' || entry.access === 'edit') && (
                        <section className={styles.permCard}>
                            <span className={styles.permCardTitle}>{t('workGrids.fieldPermissions')}</span>
                            <div className={styles.permRadios}>
                                <RadioButton
                                    name={`fields-${grid.id}-${role.id}`}
                                    text={t(writes(entry.access) ? 'workGrids.fieldsAllEdit' : 'workGrids.fieldsAllView')}
                                    checked={entry.field_mode === 'all'}
                                    onChange={() => setFieldMode('all')}
                                />
                                <RadioButton
                                    name={`fields-${grid.id}-${role.id}`}
                                    text={t('workGrids.fieldsCustom')}
                                    checked={entry.field_mode === 'custom'}
                                    onChange={() => setFieldMode('custom')}
                                />
                            </div>
                            <span className={styles.permHint}>{t('workGrids.fieldsCapHint')}</span>

                            {entry.field_mode === 'custom' &&
                                (grid.columns.length === 0 ? (
                                    <span className={styles.permHint}>{t('workGrids.permNoColumns')}</span>
                                ) : (
                                    <>
                                        {fieldSearchInput}
                                        <table className={styles.permTable}>
                                            <thead>
                                                <tr>
                                                    <th>{t('workGrids.field')}</th>
                                                    {(['view', 'add', 'edit'] as const)
                                                        .filter((k) => k === 'view' || writes(entry.access))
                                                        .map((k) => (
                                                            <th key={k} className={styles.permCheckCol}>
                                                                <CheckBox
                                                                    text={t(`workGrids.can_${k}_all`)}
                                                                    checked={allChecked(k)}
                                                                    indeterminate={!allChecked(k) && someChecked(k)}
                                                                    onChange={(e) => tickAll(k, e.target.checked)}
                                                                />
                                                            </th>
                                                        ))}
                                                </tr>
                                            </thead>
                                            <tbody>
                                                {shownColumns.map((c) => (
                                                    <tr key={c.id}>
                                                        <td>
                                                            <span>{c.name}</span> <span className={styles.permCode}>{c.code}</span>
                                                        </td>
                                                        {(['view', 'add', 'edit'] as const)
                                                            .filter((k) => k === 'view' || writes(entry.access))
                                                            .map((k) => (
                                                                <td key={k} className={styles.permCheckCol}>
                                                                    <CheckBox
                                                                        accessibleName={`${t(`workGrids.can_${k}_all`)} ${c.name}`}
                                                                        checked={!!entry.fields[c.id]?.[k]}
                                                                        onChange={(e) => tick(c.id, k, e.target.checked)}
                                                                    />
                                                                </td>
                                                            ))}
                                                    </tr>
                                                ))}
                                            </tbody>
                                        </table>
                                    </>
                                ))}
                        </section>
                    )}
                </>
            )}
        </>
    );

    return (
        <Dialog
            open={open}
            onClose={onClose}
            // Esc while saving: stay open until the save is done
            onBeforeClose={(e) => saving && e.preventDefault()}
            style={{ width: 'min(1280px, calc(100vw - 2rem))', height: 'min(88vh, 960px)' }}
            header={
                <Bar
                    startContent={
                        <Title level="H5" size="H5">
                            {t('workGrids.advancedPermissions')}
                        </Title>
                    }
                    endContent={<Button design="Transparent" icon="decline" accessibleName={tGrid('cancel')} onClick={onClose} disabled={saving} />}
                />
            }
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            <Button design="Emphasized" onClick={save} disabled={saving || loading || blankName}>
                                {saving ? t('saving') : t('save')}
                            </Button>
                            <Button design="Transparent" onClick={onClose} disabled={saving}>
                                {tGrid('cancel')}
                            </Button>
                        </>
                    }
                />
            }
        >
            {loading ? (
                <div className={styles.permLoading}>
                    <BusyIndicator active delay={0} />
                </div>
            ) : (
                // saving: the whole dialog busy, so nothing changes under the save
                <BusyIndicator active={saving} delay={0} className={styles.permBusy}>
                    <div className={styles.permWrap}>
                        <MessageStrip design="Information" hideCloseButton>
                            {t('workGrids.rolesRule')}
                        </MessageStrip>
                        {error && (
                            <MessageStrip design="Negative" hideCloseButton>
                                {error}
                            </MessageStrip>
                        )}
                        <div className={styles.perm}>
                            {/* roles */}
                            <div className={styles.permRoles}>
                                <span className={styles.permHeading}>{t('workGrids.systemRoles')}</span>
                                {systemRoles.map((r) => roleButton('system', r.id, r.label))}
                                <div className={styles.permHeadingRow}>
                                    <span className={styles.permHeading}>{t('workGrids.customRoles')}</span>
                                    <Button design="Transparent" icon="add" onClick={addRole}>
                                        {t('workGrids.addCustomRole')}
                                    </Button>
                                </div>
                                {customRoles.length === 0 && <span className={styles.permHint}>{t('workGrids.noCustomRoles')}</span>}
                                {customRoles.map((r) => roleButton('custom', r.id, r.name))}
                            </div>

                            {/* grids */}
                            <div className={styles.permGrids}>
                                <Input
                                    value={gridSearch}
                                    placeholder={t('workGrids.searchGrids')}
                                    icon={<Icon name="search" />}
                                    onInput={(e) => setGridSearch(e.target.value ?? '')}
                                    style={{ width: '100%', marginBottom: '0.5rem' }}
                                />
                                {grids.length === 0 && <Text>{t('workGrids.permNoGrids')}</Text>}
                                {selected &&
                                    shownGrids.map((g) => (
                                        <button
                                            key={g.id}
                                            type="button"
                                            className={`${styles.permItem} ${g.id === gridId ? styles.permItemSelected : ''}`}
                                            onClick={() => setGridId(g.id)}
                                        >
                                            <Icon name="table-view" className={styles.tabIcon} />
                                            <span className={styles.tabText} style={{ flex: 1, textAlign: 'start' }}>
                                                {g.name}
                                            </span>
                                            <span className={styles.permLevel}>{levelLabel(levelOf(g))}</span>
                                        </button>
                                    ))}
                            </div>

                            {/* settings */}
                            <div className={styles.permSettings}>
                                {grid && (
                                    <section className={styles.permCard}>
                                        <span className={styles.permCardTitle}>{t('workGrids.gridFieldsTitle', { name: grid.name })}</span>
                                        <div className={styles.permRoleHead}>
                                            <Text style={{ flex: 1 }}>{t('workGrids.gridFieldsCount', { count: grid.columns.length })}</Text>
                                            <Button icon="action-settings" onClick={() => setColumnsOpen(true)}>
                                                {t('workGrids.customizeField')}
                                            </Button>
                                        </div>
                                        <span className={styles.permHint}>{t('workGrids.gridFieldsHelp')}</span>
                                    </section>
                                )}
                                {systemRole && grid && (
                                    <>
                                        <Title level="H5" size="H5">
                                            {`${systemRole.label} · ${grid.name}`}
                                        </Title>
                                        {systemSettings(systemRole, grid)}
                                    </>
                                )}
                                {customRole && customSettings(customRole)}
                            </div>
                        </div>
                    </div>
                </BusyIndicator>
            )}
            {grid && (
                <WorkGridColumnsDialog
                    open={columnsOpen}
                    gridId={grid.id}
                    selected={grid.columns.map((c) => c.id)}
                    attributeOptions={attributeOptions}
                    attributeFamilies={attributeFamilies}
                    onClose={() => setColumnsOpen(false)}
                    onSaved={(columns) => columnsSaved(grid.id, columns)}
                    onError={setError}
                />
            )}
        </Dialog>
    );
}
