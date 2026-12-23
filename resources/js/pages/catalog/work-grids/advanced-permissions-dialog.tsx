import { xsrfToken } from '@/lib/csrf';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/employee.js';
import '@ui5/webcomponents-icons/dist/group.js';
import '@ui5/webcomponents-icons/dist/history.js';
import '@ui5/webcomponents-icons/dist/locked.js';
import '@ui5/webcomponents-icons/dist/navigation-down-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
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
import { useEffect, useMemo, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { PermissionsHistory } from './permissions-history';
import { WorkGridColumnsDialog, type AttributeOption } from './work-grid-columns-dialog';
import styles from './work-grids.module.css';

type Access = 'manage' | 'edit' | 'view' | 'none';
type FieldMode = 'all' | 'custom';
/** View permissions — a view is one work grid tab: every one, or the ones picked */
type ViewMode = 'all' | 'specific';
interface FieldTick {
    view: boolean;
    add: boolean;
    edit: boolean;
}
interface GridRef {
    id: number;
    name: string;
    is_ecommerce?: boolean;
    columns: { id: number; code: string; name: string }[];
}
/** a PIM role: what it gets comes from the role page — shown here, not set */
interface SystemRole {
    id: number;
    label: string;
    access: Access;
    edit_status: boolean;
    edit_data: boolean;
    /** Record permissions from the role page: Create / Delete Products */
    add_records: boolean;
    delete_records: boolean;
    limits: { view: number[]; edit: number[] };
    /** its users (directly or by a user group) — managed on the user / role pages */
    members: number[];
    /** View permissions: every grid, or (the default) the grids ticked in `scope`; a manage role sees them all */
    view_mode: ViewMode;
    scope: number[];
}
/**
 * made here, Lark style: its members, ONE table level and one set of field permissions —
 * both used in every grid it sees (View permissions) (id < 0 = not saved yet)
 */
interface CustomRole {
    id: number;
    name: string;
    members: number[];
    access: Access;
    field_mode: FieldMode;
    fields: Record<string, FieldTick>;
    /** Record permissions: add (create / duplicate) and delete records — products; with Can edit, always with Can manage */
    can_add_records: boolean;
    can_delete_records: boolean;
    view_mode: ViewMode;
    views: number[];
    /** full: every setting; members: a grid manager's role made by someone else — only their people in / out */
    edit?: 'full' | 'members';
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
    /** null for Manage Work Grids; a grid manager: the grids they manage, the users under them */
    scope: { grids: number[]; assignable: number[] } | null;
}
type Selected = { kind: 'system' | 'custom'; id: number } | null;
type Section = 'table' | 'record' | 'field' | 'view';

const LEVELS: Access[] = ['manage', 'edit', 'view', 'none'];
const NO_TICK: FieldTick = { view: false, add: false, edit: false };
const writes = (access: Access) => access === 'edit' || access === 'manage';

/**
 * Lark-Base-style Advanced permissions of the work grids (one product table, so no table search).
 * Permissions Config: pick a role (System roles = the PIM's roles, shown with what the role page
 * gives them; Custom roles = made here), then its Table permissions and Specific permissions —
 * Record (all records), Field and View. Customize Field Config: each grid's columns.
 * Everything is kept until Save.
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
    /** a grid manager's limits (null = Manage Work Grids: everything) */
    const [limits, setLimits] = useState<Payload['scope']>(null);
    const [deleted, setDeleted] = useState<number[]>([]);
    const [dirty, setDirty] = useState(false);
    const [selected, setSelected] = useState<Selected>(null);
    const [gridId, setGridId] = useState<number | null>(null);
    /** Permissions Config (roles and what they get) | Customize Field Config (each grid's columns) */
    const [tab, setTab] = useState<'permissions' | 'fields' | 'history'>('permissions');
    /** ประวัติการแก้ไข: loaded afresh each time the tab is opened */
    const [historyKey, setHistoryKey] = useState(0);
    /** the collapsible sections of a role, Lark style */
    const [expanded, setExpanded] = useState<Record<Section, boolean>>({ table: true, record: false, field: false, view: false });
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
        setTab('permissions');
        fetch('/catalog/work-grids/permissions', { headers: { Accept: 'application/json', 'X-XSRF-TOKEN': xsrfToken() } })
            .then((res) => (res.ok ? (res.json() as Promise<Payload>) : null))
            .then((body) => {
                if (!active || !body) return;
                setGrids(body.grids);
                setSystemRoles(body.systemRoles);
                setCustomRoles(body.customRoles.map((r) => ({ ...r, fields: { ...r.fields } })));
                setUsers(body.users);
                setLimits(body.scope ?? null);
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
    // what applies differently in an E-Commerce grid (no adding / deleting records, no editing in it; Edit to push / create)
    const hasEcommerce = grids.some((g) => g.is_ecommerce);
    const ecommerceNote = (key: 'ecomTableNote' | 'ecomRecordsNote' | 'ecomFieldsNote') =>
        hasEcommerce ? (
            <MessageStrip design="Information" hideCloseButton>
                {t(`workGrids.${key}`)}
            </MessageStrip>
        ) : null;
    /** the fields of every grid, once each: what a role's Field permissions cover */
    const allColumns = useMemo(() => {
        const seen = new Map<number, GridRef['columns'][number]>();
        for (const g of grids) for (const c of g.columns) if (!seen.has(c.id)) seen.set(c.id, c);
        return [...seen.values()];
    }, [grids]);
    const shownColumns = useMemo(() => {
        const term = fieldSearch.trim().toLowerCase();
        return term ? allColumns.filter((c) => `${c.name} ${c.code}`.toLowerCase().includes(term)) : allColumns;
    }, [allColumns, fieldSearch]);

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

    const changeRole = (id: number, next: (role: CustomRole) => CustomRole) => {
        setCustomRoles((prev) => prev.map((r) => (r.id === id ? next(r) : r)));
        setDirty(true);
    };
    const changeSystemRole = (id: number, next: (role: SystemRole) => SystemRole) => {
        setSystemRoles((prev) => prev.map((r) => (r.id === id ? next(r) : r)));
        setDirty(true);
    };
    const toggled = (ids: number[], id: number, on: boolean) => (on ? [...new Set([...ids, id])] : ids.filter((x) => x !== id));
    const liveCount = (ids: number[]) => ids.filter((id) => grids.some((g) => g.id === id)).length;

    const addRole = () => {
        const id = Math.min(0, ...customRoles.map((r) => r.id)) - 1;
        setCustomRoles((prev) => [
            ...prev,
            {
                id,
                name: t('workGrids.newRoleName', { n: prev.length + 1 }),
                members: [],
                access: 'view',
                field_mode: 'all',
                fields: {},
                can_add_records: false,
                can_delete_records: false,
                // a grid manager: Specific views, of their grids
                view_mode: limits ? 'specific' : 'all',
                views: [],
                edit: 'full',
            },
        ]);
        setSelected({ kind: 'custom', id });
        setDirty(true);
    };
    const removeRole = (role: CustomRole) => {
        setCustomRoles((prev) => prev.filter((r) => r.id !== role.id));
        if (role.id > 0) setDeleted((prev) => [...prev, role.id]);
        setSelected(null);
        setDirty(true);
    };

    /** a custom role's one table level */
    const setAccess = (role: CustomRole, access: Access) =>
        changeRole(role.id, (r) => ({
            ...r,
            access,
            // a level without writes can't keep add/edit ticks; Can manage = every field
            fields: writes(access)
                ? r.fields
                : Object.fromEntries(Object.entries(r.fields).map(([id, f]) => [id, { ...f, add: false, edit: false }])),
            field_mode: access === 'manage' ? 'all' : r.field_mode,
        }));
    const setFieldMode = (role: CustomRole, mode: FieldMode) =>
        changeRole(role.id, (r) => ({
            ...r,
            field_mode: mode,
            // starting a custom list: tick what "all" gave, so nothing is lost until unticked
            fields:
                mode === 'custom' && Object.keys(r.fields).length === 0
                    ? Object.fromEntries(allColumns.map((c) => [String(c.id), { view: true, add: writes(r.access), edit: writes(r.access) }]))
                    : r.fields,
        }));
    const ticked = (current: FieldTick, key: keyof FieldTick, value: boolean): FieldTick => {
        // adding or editing needs viewing; no viewing, nothing else
        if (key === 'view' && !value) return { view: false, add: false, edit: false };
        const next = { ...current, [key]: value };
        return key !== 'view' && value ? { ...next, view: true } : next;
    };
    const tick = (role: CustomRole, attributeId: number, key: keyof FieldTick, value: boolean) =>
        changeRole(role.id, (r) => ({ ...r, fields: { ...r.fields, [attributeId]: ticked(r.fields[attributeId] ?? NO_TICK, key, value) } }));
    const tickAll = (role: CustomRole, key: keyof FieldTick, value: boolean) =>
        changeRole(role.id, (r) => {
            const fields = { ...r.fields };
            for (const c of shownColumns) fields[c.id] = ticked(fields[c.id] ?? NO_TICK, key, value);
            return { ...r, fields };
        });

    const setCustomViewMode = (role: CustomRole, mode: ViewMode) =>
        changeRole(role.id, (r) => ({
            ...r,
            view_mode: mode,
            // first switch to Specific views: start from every grid (what All views gave), so none disappears
            views: mode === 'specific' && r.views.length === 0 ? grids.map((g) => g.id) : r.views,
        }));

    const blankName = customRoles.some((r) => r.name.trim() === '');
    const save = () => {
        if (!dirty) return onClose();
        setSaving(true);
        setError(null);
        router.put(
            '/catalog/work-grids/permissions',
            {
                deleted,
                // a grid manager sees system roles read-only
                system: (limits ? [] : systemRoles)
                    .filter((r) => r.access !== 'manage')
                    .map((r) => ({ role_id: r.id, view_mode: r.view_mode, grids: r.scope.filter((id) => grids.some((g) => g.id === id)) })),
                roles: customRoles.map((r) => ({
                    id: r.id > 0 ? r.id : null,
                    name: r.name.trim(),
                    members: r.members,
                    access: r.access,
                    field_mode: r.field_mode,
                    fields:
                        r.field_mode === 'custom'
                            ? Object.entries(r.fields)
                                  .filter(([, f]) => f.view || f.add || f.edit)
                                  .map(([attributeId, f]) => ({ attribute_id: Number(attributeId), ...f }))
                            : [],
                    can_add_records: r.can_add_records,
                    can_delete_records: r.can_delete_records,
                    view_mode: r.view_mode,
                    views: r.views.filter((id) => grids.some((g) => g.id === id)),
                })),
            },
            {
                preserveScroll: true,
                onSuccess: () => {
                    setSaving(false);
                    onClose();
                },
                onError: (errors) => setError(Object.values(errors)[0] ?? null),
                onFinish: () => setSaving(false),
            },
        );
    };

    const levelLabel = (access: Access) => t(`workGrids.access_${access}`);
    const toggleSection = (key: Section) => setExpanded((prev) => ({ ...prev, [key]: !prev[key] }));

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

    /** a collapsible section, Lark style: title, what it's set to on the right, the settings below */
    const section = (key: Section, title: string, summary: ReactNode, body: ReactNode) => (
        <section key={key} className={styles.permCard}>
            <button type="button" className={styles.permRowHead} aria-expanded={expanded[key]} onClick={() => toggleSection(key)}>
                <Icon name={expanded[key] ? 'navigation-down-arrow' : 'navigation-right-arrow'} className={styles.tabIcon} />
                <span className={styles.permCardTitle}>{title}</span>
                <span className={styles.permRowSummary}>{summary}</span>
            </button>
            {expanded[key] && <div className={styles.permRowBody}>{body}</div>}
        </section>
    );

    const members = (ids: number[]) => ids.map((id) => users.find((u) => u.id === id)).filter((u): u is UserRef => !!u);
    const memberChips = (list: UserRef[]) => (
        <div className={styles.permChips}>
            {list.map((u) => (
                <span key={u.id} className={styles.permChip} title={u.username}>
                    <span className={styles.permAvatar} aria-hidden>
                        {u.name.trim().charAt(0).toUpperCase()}
                    </span>
                    {u.name}
                </span>
            ))}
        </div>
    );

    /** a system role's level from the role page, and where it comes from */
    const systemFrom = (role: SystemRole) =>
        [
            'List Work Grids',
            role.access === 'manage' && 'Manage Work Grids',
            role.edit_status && 'Edit Work Status',
            role.edit_data && 'Edit Work Data',
        ]
            .filter(Boolean)
            .join(', ');
    const rolePageLink = (role: SystemRole) => (
        <Link href={`/system/roles/${role.id}/edit`} target="_blank">
            {t('workGrids.editOnRolePage')}
        </Link>
    );

    /**
     * Record permissions: every record (product) of the grids it sees — no per-record rules yet —
     * and whether it may add (create / duplicate) and delete records. A custom role sets them (with
     * Can edit; Can manage always may), a system role shows the role page's Create / Delete Products.
     */
    const recordSection = (opts: {
        name: string;
        add: boolean;
        remove: boolean;
        locked: boolean;
        hint: ReactNode;
        onChange?: (key: 'add' | 'remove', on: boolean) => void;
    }) => {
        const summary = [t('workGrids.recordAll'), opts.add && t('workGrids.recordAdd'), opts.remove && t('workGrids.recordDelete')]
            .filter(Boolean)
            .join(' · ');
        return section(
            'record',
            t('workGrids.recordPermissions'),
            summary,
            <>
                <div className={styles.permRadios}>
                    <RadioButton name={opts.name} text={t('workGrids.recordAll')} checked disabled />
                    <span className={styles.permHint}>{t('workGrids.recordAllHelp')}</span>
                </div>
                <span className={styles.permHeading}>{t('workGrids.recordSettings')}</span>
                <div className={styles.permRoleHead}>
                    <CheckBox
                        text={t('workGrids.recordAdd')}
                        checked={opts.add}
                        disabled={opts.locked}
                        onChange={(e) => opts.onChange?.('add', e.target.checked)}
                    />
                    <CheckBox
                        text={t('workGrids.recordDelete')}
                        checked={opts.remove}
                        disabled={opts.locked}
                        onChange={(e) => opts.onChange?.('remove', e.target.checked)}
                    />
                </div>
                <span className={styles.permHint}>{opts.hint}</span>
                {ecommerceNote('ecomRecordsNote')}
            </>,
        );
    };

    /** View permissions (a view = a work grid tab): All views, or Specific views with the grids ticked */
    const viewSection = (opts: {
        name: string;
        mode: ViewMode;
        chosen: number[];
        locked?: boolean;
        /** shown as set, not changeable */
        readOnly?: boolean;
        /** false: Specific views only (a grid manager, over their grids) */
        allowAll?: boolean;
        onMode: (mode: ViewMode) => void;
        onChosen: (ids: number[]) => void;
    }) => {
        const specific = !opts.locked && opts.mode === 'specific';
        const fixed = opts.locked || opts.readOnly;
        const count = liveCount(opts.chosen);
        const summary = specific ? t('workGrids.viewSpecificCount', { count, total: grids.length }) : t('workGrids.viewAll');
        return section(
            'view',
            t('workGrids.viewPermissions'),
            summary,
            <>
                <span className={styles.permHint}>{t('workGrids.viewPermissionsHelp')}</span>
                <div className={styles.permRadios}>
                    <RadioButton
                        name={opts.name}
                        text={t('workGrids.viewAll')}
                        checked={!specific}
                        disabled={fixed || opts.allowAll === false}
                        onChange={() => opts.onMode('all')}
                    />
                    <RadioButton
                        name={opts.name}
                        text={t('workGrids.viewSpecific')}
                        checked={specific}
                        disabled={fixed}
                        onChange={() => opts.onMode('specific')}
                    />
                </div>
                <span className={styles.permHint}>
                    {opts.locked
                        ? t('workGrids.scopeManage')
                        : opts.allowAll === false && !opts.readOnly
                          ? t('workGrids.scopeViewsOwn', { count, total: grids.length })
                          : specific
                            ? t('workGrids.viewSpecificHelp', { count, total: grids.length })
                            : t('workGrids.viewAllHelp')}
                </span>
                {specific &&
                    (grids.length === 0 ? (
                        <span className={styles.permHint}>{t('workGrids.permNoGrids')}</span>
                    ) : (
                        <div className={styles.permGridList}>
                            <CheckBox
                                text={t('workGrids.selectAll')}
                                checked={count === grids.length}
                                indeterminate={count > 0 && count < grids.length}
                                disabled={opts.readOnly}
                                onChange={(e) => opts.onChosen(e.target.checked ? grids.map((g) => g.id) : [])}
                            />
                            {grids.map((g) => (
                                <CheckBox
                                    key={g.id}
                                    text={g.is_ecommerce ? `${g.name} (E-Commerce)` : g.name}
                                    checked={opts.chosen.includes(g.id)}
                                    disabled={opts.readOnly}
                                    onChange={(e) => opts.onChosen(toggled(opts.chosen, g.id, e.target.checked))}
                                />
                            ))}
                        </div>
                    ))}
            </>,
        );
    };

    const fieldSearchInput = (
        <Input
            value={fieldSearch}
            placeholder={t('workGrids.searchFields')}
            icon={<Icon name="search" />}
            onInput={(e) => setFieldSearch(e.target.value ?? '')}
            style={{ width: '100%', maxWidth: '24rem' }}
        />
    );

    /** Permissions Config › a system role: its users, the role page's level, and its Specific permissions */
    const systemPermissions = (role: SystemRole) => {
        const list = members(role.members);
        const limitView = new Set(role.limits.view);
        const limitEdit = new Set(role.limits.edit);
        const dataWrites = role.access === 'manage' || (role.access === 'edit' && role.edit_data);
        return (
            <>
                <div className={styles.permRoleTop}>
                    <Title level="H5" size="H5">
                        {role.label}
                    </Title>
                    <span className={styles.permHint}>{t('workGrids.memberCount', { count: list.length })}</span>
                </div>
                <section className={styles.permCard}>
                    <span className={styles.permCardTitle}>{t('workGrids.members')}</span>
                    {list.length === 0 ? <span className={styles.permHint}>{t('workGrids.systemNoMembers')}</span> : memberChips(list)}
                    <span className={styles.permHint}>{t('workGrids.systemMembersHelp')}</span>
                </section>
                {section(
                    'table',
                    t('workGrids.tablePermissions'),
                    levelLabel(role.access),
                    <>
                        <Text style={{ fontWeight: 600 }}>{levelLabel(role.access)}</Text>
                        <span className={styles.permHint}>
                            {role.access === 'none' ? t('workGrids.systemNoList') : t('workGrids.systemFrom', { perms: systemFrom(role) })}{' '}
                            {rolePageLink(role)}
                        </span>
                        {role.access !== 'none' && ecommerceNote('ecomTableNote')}
                    </>,
                )}
                {role.access !== 'none' && (
                    <>
                        <span className={styles.permHeading}>{t('workGrids.specificPermissions')}</span>
                        {recordSection({
                            name: `records-system-${role.id}`,
                            add: role.add_records,
                            remove: role.delete_records,
                            locked: true,
                            hint: (
                                <>
                                    {t('workGrids.recordSystemHint')} {rolePageLink(role)}
                                </>
                            ),
                        })}
                        {section(
                            'field',
                            t('workGrids.fieldPermissions'),
                            t('workGrids.fieldsFromRolePage'),
                            <>
                                <span className={styles.permHint}>
                                    {t('workGrids.systemFields')} {rolePageLink(role)}
                                </span>
                                {ecommerceNote('ecomFieldsNote')}
                                {allColumns.length === 0 ? (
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
                            </>,
                        )}
                        {viewSection({
                            name: `views-system-${role.id}`,
                            mode: role.view_mode,
                            chosen: role.scope,
                            locked: role.access === 'manage',
                            readOnly: !!limits,
                            onMode: (mode) => changeSystemRole(role.id, (r) => ({ ...r, view_mode: mode })),
                            onChosen: (ids) => changeSystemRole(role.id, (r) => ({ ...r, scope: ids })),
                        })}
                    </>
                )}
            </>
        );
    };

    /** Permissions Config › a custom role: name, members, its one level, and its Specific permissions */
    const customPermissions = (role: CustomRole) => {
        const canWrite = writes(role.access);
        /** a grid manager's role made by someone else: only their people in / out */
        const ro = role.edit === 'members';
        const assignable = new Set(limits?.assignable ?? []);
        // a grid manager: members not under them stay, shown apart
        const lockedMembers = limits ? role.members.filter((id) => !assignable.has(id)) : [];
        const pickable = limits ? users.filter((u) => assignable.has(u.id)) : users;
        const keys = (['view', 'add', 'edit'] as const).filter((k) => k === 'view' || canWrite);
        const viewable = allColumns.filter((c) => role.fields[c.id]?.view).length;
        const allChecked = (key: keyof FieldTick) => shownColumns.length > 0 && shownColumns.every((c) => role.fields[c.id]?.[key]);
        const someChecked = (key: keyof FieldTick) => shownColumns.some((c) => role.fields[c.id]?.[key]);
        const fieldSummary =
            role.access === 'none'
                ? '—'
                : role.access === 'manage' || role.field_mode === 'all'
                  ? t(canWrite ? 'workGrids.fieldsAllEdit' : 'workGrids.fieldsAllView')
                  : t('workGrids.fieldsCustomCount', { count: viewable, total: allColumns.length });
        return (
            <>
                <div className={styles.permRoleTop}>
                    <Input
                        value={role.name}
                        maxlength={100}
                        accessibleName={t('workGrids.roleName')}
                        valueState={role.name.trim() === '' ? 'Negative' : 'None'}
                        readonly={ro}
                        onInput={(e) => changeRole(role.id, (r) => ({ ...r, name: e.target.value ?? '' }))}
                        style={{ flex: 1, maxWidth: '24rem' }}
                    />
                    <span className={styles.permHint}>{t('workGrids.memberCount', { count: role.members.length })}</span>
                    {!ro && (
                        <Button design="Transparent" icon="delete" onClick={() => removeRole(role)}>
                            {t('workGrids.deleteRole')}
                        </Button>
                    )}
                </div>
                {ro && (
                    <MessageStrip design="Information" hideCloseButton>
                        {t('workGrids.scopeMembersOnly')}
                    </MessageStrip>
                )}

                <section className={styles.permCard}>
                    <span className={styles.permCardTitle}>{t('workGrids.members')}</span>
                    {lockedMembers.length > 0 && (
                        <>
                            <span className={styles.permHint}>{t('workGrids.scopeMembersLocked')}</span>
                            {memberChips(members(lockedMembers))}
                        </>
                    )}
                    <MultiComboBox
                        style={{ width: '100%' }}
                        placeholder={t('workGrids.membersPlaceholder')}
                        selectedValues={role.members.filter((id) => !limits || assignable.has(id)).map(String)}
                        onSelectionChange={(e) =>
                            changeRole(role.id, (r) => ({
                                ...r,
                                members: [...lockedMembers, ...e.detail.items.map((item) => Number(item.value)).filter((id) => !Number.isNaN(id))],
                            }))
                        }
                    >
                        {pickable.map((u) => (
                            <MultiComboBoxItem
                                key={u.id}
                                value={String(u.id)}
                                text={u.name}
                                additionalText={u.name === u.username ? undefined : u.username}
                            />
                        ))}
                    </MultiComboBox>
                    <span className={styles.permHint}>
                        {limits && pickable.length === 0
                            ? t('workGrids.scopeNoAssignable')
                            : t(limits ? 'workGrids.scopeMembersHelp' : 'workGrids.membersHelp')}
                    </span>
                </section>

                {section(
                    'table',
                    t('workGrids.tablePermissions'),
                    levelLabel(role.access),
                    <>
                        <span className={styles.permHint}>{t('workGrids.tableLevelHelp')}</span>
                        <div className={styles.permLevels}>
                            {LEVELS.map((level) => (
                                <div key={level} className={styles.permLevelOption}>
                                    <RadioButton
                                        name={`level-${role.id}`}
                                        text={levelLabel(level)}
                                        checked={role.access === level}
                                        disabled={ro}
                                        onChange={() => setAccess(role, level)}
                                    />
                                    <span className={styles.permLevelHelp}>{t(`workGrids.access_${level}_help`)}</span>
                                </div>
                            ))}
                        </div>
                        {ecommerceNote('ecomTableNote')}
                    </>,
                )}

                {role.access !== 'none' && (
                    <>
                        <span className={styles.permHeading}>{t('workGrids.specificPermissions')}</span>
                        {recordSection({
                            name: `records-custom-${role.id}`,
                            add: role.access === 'manage' || (canWrite && role.can_add_records),
                            remove: role.access === 'manage' || (canWrite && role.can_delete_records),
                            locked: ro || !canWrite || role.access === 'manage',
                            hint: t(
                                role.access === 'manage'
                                    ? 'workGrids.recordManageHint'
                                    : canWrite
                                      ? 'workGrids.recordCustomHint'
                                      : 'workGrids.recordNeedEdit',
                            ),
                            onChange: (key, on) =>
                                changeRole(role.id, (r) => ({ ...r, [key === 'add' ? 'can_add_records' : 'can_delete_records']: on })),
                        })}
                        {section(
                            'field',
                            t('workGrids.fieldPermissions'),
                            fieldSummary,
                            role.access === 'manage' ? (
                                <span className={styles.permHint}>{t('workGrids.fieldManageAll')}</span>
                            ) : (
                                <>
                                    <div className={styles.permRadios}>
                                        <RadioButton
                                            name={`fields-${role.id}`}
                                            text={t(canWrite ? 'workGrids.fieldsAllEdit' : 'workGrids.fieldsAllView')}
                                            checked={role.field_mode === 'all'}
                                            disabled={ro}
                                            onChange={() => setFieldMode(role, 'all')}
                                        />
                                        <RadioButton
                                            name={`fields-${role.id}`}
                                            text={t('workGrids.fieldsCustom')}
                                            checked={role.field_mode === 'custom'}
                                            disabled={ro}
                                            onChange={() => setFieldMode(role, 'custom')}
                                        />
                                    </div>
                                    <span className={styles.permHint}>{t('workGrids.fieldsCapHint')}</span>
                                    {ecommerceNote('ecomFieldsNote')}
                                    {role.field_mode === 'custom' &&
                                        (allColumns.length === 0 ? (
                                            <span className={styles.permHint}>{t('workGrids.permNoColumns')}</span>
                                        ) : (
                                            <>
                                                {fieldSearchInput}
                                                <table className={styles.permTable}>
                                                    <thead>
                                                        <tr>
                                                            <th>{t('workGrids.field')}</th>
                                                            {keys.map((k) => (
                                                                <th key={k} className={styles.permCheckCol}>
                                                                    <CheckBox
                                                                        text={t(`workGrids.can_${k}_all`)}
                                                                        checked={allChecked(k)}
                                                                        indeterminate={!allChecked(k) && someChecked(k)}
                                                                        disabled={ro}
                                                                        onChange={(e) => tickAll(role, k, e.target.checked)}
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
                                                                {keys.map((k) => (
                                                                    <td key={k} className={styles.permCheckCol}>
                                                                        <CheckBox
                                                                            accessibleName={`${t(`workGrids.can_${k}_all`)} ${c.name}`}
                                                                            checked={!!role.fields[c.id]?.[k]}
                                                                            disabled={ro}
                                                                            onChange={(e) => tick(role, c.id, k, e.target.checked)}
                                                                        />
                                                                    </td>
                                                                ))}
                                                            </tr>
                                                        ))}
                                                    </tbody>
                                                </table>
                                            </>
                                        ))}
                                </>
                            ),
                        )}
                        {viewSection({
                            name: `views-custom-${role.id}`,
                            mode: role.view_mode,
                            chosen: role.views,
                            readOnly: ro,
                            allowAll: !limits,
                            onMode: (mode) => setCustomViewMode(role, mode),
                            onChosen: (ids) => changeRole(role.id, (r) => ({ ...r, views: ids })),
                        })}
                    </>
                )}
            </>
        );
    };

    return (
        <Dialog
            open={open}
            onClose={onClose}
            // Esc while saving: stay open until the save is done. Only Esc — a close asked for by
            // the page (after a save) must go through, or the dialog stays up while the page thinks
            // it is closed, and Cancel / X then do nothing
            onBeforeClose={(e) => saving && e.detail.escPressed && e.preventDefault()}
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
                        <div className={styles.tabs} role="tablist" aria-label={t('workGrids.advancedPermissions')}>
                            {(['permissions', 'fields', 'history'] as const).map((key) => (
                                <button
                                    key={key}
                                    type="button"
                                    role="tab"
                                    aria-selected={tab === key}
                                    className={`${styles.tab} ${tab === key ? styles.tabSelected : ''}`}
                                    onClick={() => {
                                        setTab(key);
                                        if (key === 'history') setHistoryKey((n) => n + 1);
                                    }}
                                >
                                    <Icon
                                        name={{ permissions: 'locked', fields: 'action-settings', history: 'history' }[key]}
                                        className={styles.tabIcon}
                                    />
                                    <span className={styles.tabText}>
                                        {t(
                                            {
                                                permissions: 'workGrids.tabPermissions',
                                                fields: 'workGrids.tabFields',
                                                history: 'workGrids.tabHistory',
                                            }[key],
                                        )}
                                    </span>
                                </button>
                            ))}
                        </div>
                        <MessageStrip design="Information" hideCloseButton>
                            {t(
                                tab === 'permissions'
                                    ? limits
                                        ? 'workGrids.scopedRule'
                                        : 'workGrids.rolesRule'
                                    : tab === 'fields'
                                      ? 'workGrids.fieldsRule'
                                      : 'workGrids.histRule',
                            )}
                        </MessageStrip>
                        {error && (
                            <MessageStrip design="Negative" hideCloseButton>
                                {error}
                            </MessageStrip>
                        )}
                        {tab === 'history' ? (
                            <div className={styles.permHistory}>
                                <PermissionsHistory reloadKey={historyKey} />
                            </div>
                        ) : tab === 'permissions' ? (
                            <div className={styles.perm}>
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
                                <div className={styles.permSettings}>
                                    {systemRole && systemPermissions(systemRole)}
                                    {customRole && customPermissions(customRole)}
                                </div>
                            </div>
                        ) : (
                            <div className={styles.perm}>
                                <div className={styles.permRoles}>
                                    <span className={styles.permHeading}>{t('workGrids.viewGrid')}</span>
                                    {grids.length === 0 && <span className={styles.permHint}>{t('workGrids.permNoGrids')}</span>}
                                    {grids.map((g) => (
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
                                            <span className={styles.permLevel}>{t('workGrids.gridFieldsCount', { count: g.columns.length })}</span>
                                        </button>
                                    ))}
                                </div>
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
                                            {grid.columns.length > 0 && (
                                                <div className={styles.permChips}>
                                                    {grid.columns.map((c) => (
                                                        <span key={c.id} className={styles.permChip} title={c.code}>
                                                            {c.name}
                                                        </span>
                                                    ))}
                                                </div>
                                            )}
                                        </section>
                                    )}
                                </div>
                            </div>
                        )}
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
