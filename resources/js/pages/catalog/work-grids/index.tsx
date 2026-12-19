import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { SmartTable } from '@/components/list-report/smart-table';
import { ManageColumnsDialog } from '@/components/manage-columns-dialog';
import AppLayout from '@/layouts/app-layout';
import { formatDateTime } from '@/lib/format';
import { type BreadcrumbItem } from '@/types';
import { Head, Link, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/action-settings.js';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/share-2.js';
import '@ui5/webcomponents-icons/dist/table-view.js';
import {
    Bar,
    Button,
    Dialog,
    Icon,
    IllustratedMessage,
    Input,
    Label,
    MultiComboBox,
    MultiComboBoxItem,
    Option,
    SegmentedButton,
    SegmentedButtonItem,
    Select,
    Tag,
    Text,
} from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { MasterListPage, MasterListToolbar, MasterPagination, masterStyles, StrongText } from '../master-crud';
import styles from './work-grids.module.css';

const URL = '/catalog/work-grids';
const STATUSES = ['not_started', 'in_progress', 'done'] as const;
type WorkStatus = (typeof STATUSES)[number];
const FILTERS = ['all', ...STATUSES] as const;
type StatusFilter = (typeof FILTERS)[number];
const STATUS_DESIGN: Record<WorkStatus, 'Neutral' | 'Information' | 'Positive'> = {
    not_started: 'Neutral',
    in_progress: 'Information',
    done: 'Positive',
};

interface ViewRef {
    id: number;
    name: string;
    roles: { id: number; label: string }[];
}
interface Column {
    id: number;
    code: string;
    name: string;
    type: string;
}
interface Cell {
    text?: string;
    url?: string;
    image?: boolean;
    count?: number;
}
interface Row {
    id: number;
    sku: string;
    product_status: string;
    name: string | null;
    image: string | null;
    filled: number;
    work_status: WorkStatus;
    manual: boolean;
    cells: Record<string, Cell>;
    created_by: string | null;
    created_at: string | null;
    updated_by: string | null;
    updated_at: string | null;
    status_by: string | null;
    status_at: string | null;
}
interface Props {
    views: ViewRef[];
    current: {
        id: number;
        name: string;
        role_ids: number[];
        column_ids: number[];
        columns: Column[];
        total_columns: number;
        hidden_columns: number;
    } | null;
    rows: { data: Row[]; total: number; current_page: number; last_page: number } | null;
    counts: Record<StatusFilter, number> | null;
    filters: { search: string; status: StatusFilter; per_page: number };
    can: { create: boolean; edit: boolean; delete: boolean; setStatus: boolean };
    attributeOptions: { id: number; code: string; name: string }[];
    roleOptions: { id: number; label: string }[];
}

const isFilter = (v: unknown): v is StatusFilter => typeof v === 'string' && (FILTERS as readonly string[]).includes(v);

export default function WorkGridIndex({ views, current, rows, counts, filters, can, attributeOptions, roleOptions }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('workGrids.title'), href: URL },
    ];

    const [search, setSearch] = useState(filters.search);
    const [viewDialog, setViewDialog] = useState<'create' | 'edit' | null>(null);
    const [columnsOpen, setColumnsOpen] = useState(false);
    const [deleteOpen, setDeleteOpen] = useState(false);

    const load = (params: Record<string, string | number | undefined>) =>
        router.get(
            URL,
            { view: current?.id, search: filters.search || undefined, status: filters.status, per_page: filters.per_page, ...params },
            { preserveState: true, preserveScroll: true },
        );

    const setStatus = (row: Row, status: string) =>
        router.put(`${URL}/${current?.id}/status`, { product_id: row.id, status }, { preserveScroll: true, preserveState: true });

    const statusLabel = (s: WorkStatus) => t(`workGrids.status_${s}`);

    const columns: FioriResponsiveColumn<Row>[] = current
        ? [
              {
                  key: 'image',
                  header: t('workGrids.image'),
                  priority: 'medium',
                  width: '4rem',
                  render: (row) =>
                      row.image ? (
                          <img
                              src={row.image}
                              alt=""
                              loading="lazy"
                              style={{ width: '2.5rem', height: '2.5rem', objectFit: 'contain', display: 'block' }}
                          />
                      ) : (
                          <span className={masterStyles.dash}>-</span>
                      ),
              },
              {
                  key: 'sku',
                  header: t('workGrids.sku'),
                  priority: 'always',
                  render: (row) => (
                      <Link href={`/catalog/products/${row.id}/edit`} style={{ fontWeight: 600 }}>
                          {row.sku}
                      </Link>
                  ),
              },
              {
                  key: 'name',
                  header: t('workGrids.productName'),
                  priority: 'high',
                  minWidth: '14rem',
                  render: (row) => <StrongText>{row.name ?? '-'}</StrongText>,
              },
              {
                  key: 'work_status',
                  header: t('workGrids.workStatus'),
                  priority: 'always',
                  minWidth: '11rem',
                  render: (row) => (
                      <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', padding: '0.25rem 0' }}>
                          {can.setStatus ? (
                              <Select
                                  style={{ width: '10.5rem' }}
                                  accessibleName={t('workGrids.workStatus')}
                                  value={row.manual ? row.work_status : 'auto'}
                                  onChange={(e) => setStatus(row, e.detail.selectedOption.value ?? 'auto')}
                              >
                                  <Option value="auto">{t('workGrids.statusAuto', { status: statusLabel(row.work_status) })}</Option>
                                  {STATUSES.map((s) => (
                                      <Option key={s} value={s}>
                                          {statusLabel(s)}
                                      </Option>
                                  ))}
                              </Select>
                          ) : (
                              <Tag design={STATUS_DESIGN[row.work_status]} hideStateIcon>
                                  {statusLabel(row.work_status)}
                              </Tag>
                          )}
                          {row.manual && (
                              <span className={masterStyles.secondary} style={{ fontSize: 'var(--sapFontSmallSize)' }}>
                                  {t('workGrids.statusSetBy', { name: row.status_by ?? '-', at: formatDateTime(row.status_at) })}
                              </span>
                          )}
                      </div>
                  ),
              },
              {
                  key: 'progress',
                  header: t('workGrids.progress'),
                  priority: 'medium',
                  align: 'right',
                  render: (row) => <span className={masterStyles.secondary}>{`${row.filled}/${current.total_columns}`}</span>,
              },
              {
                  key: 'created_by',
                  header: t('workGrids.createdBy'),
                  priority: 'low',
                  render: (row) => row.created_by ?? <span className={masterStyles.dash}>-</span>,
              },
              {
                  key: 'created_at',
                  header: t('workGrids.createdAt'),
                  priority: 'low',
                  render: (row) => <span className={masterStyles.secondary}>{formatDateTime(row.created_at)}</span>,
              },
              {
                  key: 'updated_by',
                  header: t('workGrids.updatedBy'),
                  priority: 'low',
                  render: (row) => row.updated_by ?? <span className={masterStyles.dash}>-</span>,
              },
              {
                  key: 'updated_at',
                  header: t('workGrids.updatedAt'),
                  priority: 'low',
                  render: (row) => <span className={masterStyles.secondary}>{formatDateTime(row.updated_at)}</span>,
              },
              ...current.columns.map(
                  (col): FioriResponsiveColumn<Row> => ({
                      key: `attr_${col.id}`,
                      header: col.name,
                      priority: 'low',
                      minWidth: '10rem',
                      render: (row) => <CellView cell={row.cells[col.id]} />,
                  }),
              ),
          ]
        : [];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('workGrids.title')} />
            <MasterListPage
                title={t('workGrids.title')}
                intro={t('workGrids.intro')}
                addLabel={t('workGrids.create')}
                onAdd={can.create ? () => setViewDialog('create') : undefined}
                before={
                    views.length > 0 ? (
                        // Lark-style compact tabs: icon + name on one line, a thin bar between them
                        <div className={styles.tabs} role="tablist" aria-label={t('workGrids.title')}>
                            {views.map((v) => {
                                const selected = v.id === current?.id;
                                return (
                                    <button
                                        key={v.id}
                                        type="button"
                                        role="tab"
                                        aria-selected={selected}
                                        className={`${styles.tab} ${selected ? styles.tabSelected : ''}`}
                                        onClick={() => !selected && router.get(URL, { view: v.id }, { preserveState: false })}
                                    >
                                        <Icon name="table-view" className={styles.tabIcon} />
                                        <span className={styles.tabText}>{v.name}</span>
                                    </button>
                                );
                            })}
                        </div>
                    ) : undefined
                }
                filterBar={
                    current ? (
                        <MasterListToolbar
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t('workGrids.search')}
                            onGo={() => load({ search: search || undefined, page: 1 })}
                            onClear={() => {
                                setSearch('');
                                load({ search: undefined, status: 'all', page: 1 });
                            }}
                        />
                    ) : undefined
                }
            >
                {!current || !rows || !counts ? (
                    <IllustratedMessage
                        name="NoData"
                        titleText={t('workGrids.emptyTitle')}
                        subtitleText={t(can.create ? 'workGrids.emptyCreate' : 'workGrids.emptyNone')}
                    />
                ) : (
                    <>
                        {current.total_columns === 0 && (
                            <Text style={{ display: 'block', marginBottom: '0.5rem', color: 'var(--sapCriticalTextColor)' }}>
                                {t(can.edit ? 'workGrids.noColumnsEdit' : 'workGrids.noColumns')}
                            </Text>
                        )}
                        {current.hidden_columns > 0 && (
                            <Text style={{ display: 'block', marginBottom: '0.5rem', color: 'var(--sapContent_LabelColor)' }}>
                                {t('workGrids.hiddenColumns', { count: current.hidden_columns })}
                            </Text>
                        )}
                        <SmartTable
                            tableId={`work-grid-${current.id}`}
                            title={current.name}
                            count={rows.total}
                            columns={columns}
                            rows={rows.data}
                            getRowKey={(row) => row.id}
                            emptyMessage={t('workGrids.noRows')}
                            actions={
                                <SegmentedButton
                                    accessibleName={t('workGrids.workStatus')}
                                    onSelectionChange={(e) => {
                                        const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                                        if (isFilter(v)) load({ status: v, page: 1 });
                                    }}
                                >
                                    {FILTERS.map((s) => (
                                        <SegmentedButtonItem key={s} data-value={s} selected={filters.status === s}>
                                            {`${s === 'all' ? t('workGrids.status_all') : statusLabel(s)} (${counts[s].toLocaleString('th-TH')})`}
                                        </SegmentedButtonItem>
                                    ))}
                                </SegmentedButton>
                            }
                            toolbarEnd={
                                <>
                                    {can.edit && (
                                        <>
                                            <Button icon="action-settings" onClick={() => setColumnsOpen(true)}>
                                                {t('workGrids.customizeField')}
                                            </Button>
                                            <Button icon="share-2" onClick={() => setViewDialog('edit')}>
                                                {t('workGrids.shareAndRename')}
                                            </Button>
                                        </>
                                    )}
                                    {can.delete && (
                                        <Button
                                            design="Transparent"
                                            icon="delete"
                                            tooltip={t('workGrids.delete')}
                                            accessibleName={t('workGrids.delete')}
                                            onClick={() => setDeleteOpen(true)}
                                        />
                                    )}
                                    <MasterPagination
                                        currentPage={rows.current_page}
                                        lastPage={rows.last_page}
                                        label={tGrid('pageOf', { lastPage: rows.last_page })}
                                        onPageChange={(page) => load({ page })}
                                    >
                                        <Select
                                            style={{ width: '5rem' }}
                                            value={String(filters.per_page)}
                                            accessibleName={tGrid('perPage')}
                                            onChange={(e) => load({ page: 1, per_page: Number(e.detail.selectedOption.value) })}
                                        >
                                            {[25, 50, 100].map((n) => (
                                                <Option key={n} value={String(n)}>
                                                    {n}
                                                </Option>
                                            ))}
                                        </Select>
                                    </MasterPagination>
                                </>
                            }
                        />
                    </>
                )}
            </MasterListPage>

            {viewDialog && (
                <ViewDialog
                    mode={viewDialog}
                    initial={viewDialog === 'edit' && current ? { name: current.name, role_ids: current.role_ids } : { name: '', role_ids: [] }}
                    roleOptions={roleOptions}
                    onClose={() => setViewDialog(null)}
                    onSave={(data, done) => {
                        const options = { preserveScroll: true, onSuccess: () => setViewDialog(null), onFinish: done };
                        if (viewDialog === 'edit' && current) router.put(`${URL}/${current.id}`, data, options);
                        else router.post(URL, { ...data, columns: [] }, options);
                    }}
                />
            )}

            {current && (
                <ManageColumnsDialog
                    open={columnsOpen}
                    size="large"
                    onClose={() => setColumnsOpen(false)}
                    columns={attributeOptions.map((a) => ({ key: String(a.id), label: a.name === a.code ? a.code : `${a.name} (${a.code})` }))}
                    selected={current.column_ids.map(String)}
                    onApply={(selected) => router.put(`${URL}/${current.id}/columns`, { columns: selected.map(Number) }, { preserveScroll: true })}
                />
            )}

            <FioriMessageBox
                open={deleteOpen}
                onCancel={() => setDeleteOpen(false)}
                onConfirm={() => current && router.delete(`${URL}/${current.id}`, { onFinish: () => setDeleteOpen(false) })}
                title={tGrid('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={tGrid('delete')}
                cancelLabel={tGrid('cancel')}
            >
                {t('workGrids.confirmDelete', { name: current?.name ?? '' })}
            </FioriMessageBox>
        </AppLayout>
    );
}

function CellView({ cell }: { cell?: Cell }) {
    if (!cell) return <span className={masterStyles.dash}>-</span>;
    if (cell.url) {
        return (
            <a href={cell.url} target="_blank" rel="noreferrer" style={{ display: 'inline-flex', alignItems: 'center', gap: '0.375rem' }}>
                {cell.image ? (
                    <img src={cell.url} alt="" loading="lazy" style={{ width: '2rem', height: '2rem', objectFit: 'contain' }} />
                ) : (
                    <span>{cell.url.split('/').pop()}</span>
                )}
                {(cell.count ?? 0) > 1 && <span className={masterStyles.secondary}>{`+${(cell.count ?? 1) - 1}`}</span>}
            </a>
        );
    }
    return <span title={cell.text}>{cell.text}</span>;
}

function ViewDialog({
    mode,
    initial,
    roleOptions,
    onClose,
    onSave,
}: {
    mode: 'create' | 'edit';
    initial: { name: string; role_ids: number[] };
    roleOptions: { id: number; label: string }[];
    onClose: () => void;
    onSave: (data: { name: string; role_ids: number[] }, done: () => void) => void;
}) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const [name, setName] = useState(initial.name);
    const [roleIds, setRoleIds] = useState<number[]>(initial.role_ids);
    const [saving, setSaving] = useState(false);

    const save = () => {
        if (name.trim() === '') return;
        setSaving(true);
        onSave({ name: name.trim(), role_ids: roleIds }, () => setSaving(false));
    };

    return (
        <Dialog
            open
            headerText={t(mode === 'create' ? 'workGrids.create' : 'workGrids.shareAndRename')}
            onClose={onClose}
            style={{ width: '32rem' }}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <>
                            <Button design="Emphasized" onClick={save} disabled={saving || name.trim() === ''}>
                                {tGrid('save')}
                            </Button>
                            <Button design="Transparent" onClick={onClose}>
                                {tGrid('cancel')}
                            </Button>
                        </>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem', padding: '0.5rem 0' }}>
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                    <Label required for="work-grid-name">
                        {t('workGrids.name')}
                    </Label>
                    <Input
                        id="work-grid-name"
                        value={name}
                        maxlength={150}
                        placeholder={t('workGrids.namePlaceholder')}
                        onInput={(e) => setName(e.target.value ?? '')}
                        style={{ width: '100%' }}
                    />
                </div>
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                    <Label for="work-grid-roles">{t('workGrids.visibleTo')}</Label>
                    <MultiComboBox
                        id="work-grid-roles"
                        style={{ width: '100%' }}
                        placeholder={t('workGrids.everyone')}
                        onSelectionChange={(e) =>
                            setRoleIds(
                                e.detail.items
                                    .map((item) => Number((item as unknown as { dataset: { id?: string } }).dataset.id))
                                    .filter((id) => !Number.isNaN(id)),
                            )
                        }
                    >
                        {roleOptions.map((r) => (
                            <MultiComboBoxItem key={r.id} data-id={r.id} text={r.label} selected={roleIds.includes(r.id)} />
                        ))}
                    </MultiComboBox>
                    <Text style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>{t('workGrids.visibleToHelp')}</Text>
                </div>
            </div>
        </Dialog>
    );
}
