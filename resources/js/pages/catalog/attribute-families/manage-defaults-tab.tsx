import { FioriMessageBox } from '@/components/fiori-message-box';
import { ListPager } from '@/components/list-report/list-pager';
import { SmartFilterBar } from '@/components/list-report/smart-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { TwoLineListItem } from '@/components/two-line-list-item';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/broken-link.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/popup-window.js';
import '@ui5/webcomponents-icons/dist/switch-views.js';
import { Button, ComboBox, ComboBoxItemCustom, FilterBarSearchIcon, FilterGroupItem, FlexBox, Input, Text } from '@ui5/webcomponents-react';
import { useCallback, useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

interface FamilyOption {
    id: number;
    code: string;
    name?: string;
}

interface DefaultAssignmentRow {
    family_id: number;
    family_code: string;
    family_name: string | null;
    group_id: number;
    group_name: string | null;
    subcategory_name: string | null;
    category_name: string | null;
}

interface DefaultAssignmentResponse {
    data: DefaultAssignmentRow[];
    current_page: number;
    last_page: number;
    total: number;
}

interface Props {
    families: FamilyOption[];
    /** the filter bar's values — the bar itself (ManageDefaultsFilterBar) sits in the page header */
    search: string;
    familyFilter: FamilyOption | null;
    canEdit: boolean;
    canAssignDefault: boolean;
    canEditProductGroup: boolean;
}

const familyLabel = (f: { code: string; name?: string | null }) => (f.name ? `${f.name} (${f.code})` : f.code);

/**
 * The "จัดการ" tab's SmartFilterBar (page header, like the list tab's GridFilterBar): search +
 * the attribute family filter, both applied right away.
 */
export function ManageDefaultsFilterBar({
    families,
    search,
    onSearchChange,
    familyFilter,
    onFamilyChange,
}: {
    families: FamilyOption[];
    search: string;
    onSearchChange: (value: string) => void;
    familyFilter: FamilyOption | null;
    onFamilyChange: (family: FamilyOption | null) => void;
}) {
    const { t: tCatalog } = useTranslation('catalog');
    const familyText = tCatalog('manageDefaultsFamilyFilter');

    return (
        <SmartFilterBar<{ search: string; familyId: number | null }>
            id="attribute-families-manage"
            value={{ search, familyId: familyFilter?.id ?? null }}
            standardValue={{ search: '', familyId: null }}
            onApplyVariant={(v) => {
                onSearchChange(v.search);
                onFamilyChange(families.find((f) => f.id === v.familyId) ?? null);
            }}
            activeCount={familyFilter ? 1 : 0}
            onClear={() => {
                onSearchChange('');
                onFamilyChange(null);
            }}
            search={
                <Input
                    value={search}
                    placeholder={tCatalog('manageDefaultsSearch')}
                    accessibleName={tCatalog('manageDefaultsSearch')}
                    icon={<FilterBarSearchIcon />}
                    onInput={(e) => onSearchChange(e.target.value)}
                />
            }
        >
            <FilterGroupItem filterKey="family" label={familyText} active={familyFilter !== null}>
                <ComboBox
                    accessibleName={familyText}
                    placeholder={tCatalog('manageDefaultsAllFamilies')}
                    showClearIcon
                    filter="Contains"
                    selectedValue={familyFilter ? String(familyFilter.id) : undefined}
                    value={familyFilter ? familyLabel(familyFilter) : ''}
                    onInput={(e) => {
                        // cleared (clear button or emptied) = every family again
                        if ((e.target.value ?? '') === '' && familyFilter) onFamilyChange(null);
                    }}
                    onSelectionChange={(e) => {
                        const id = e.detail.item?.value;
                        onFamilyChange(id ? (families.find((f) => String(f.id) === id) ?? null) : null);
                    }}
                >
                    {families.map((f) => (
                        <ComboBoxItemCustom key={f.id} value={String(f.id)} text={familyLabel(f)}>
                            <TwoLineListItem title={f.name || f.code} description={f.name ? f.code : null} />
                        </ComboBoxItemCustom>
                    ))}
                </ComboBox>
            </FilterGroupItem>
        </SmartFilterBar>
    );
}

/**
 * แท็บ "จัดการ" บนหน้า index ตระกูลแอตทริบิวต์ — ตารางว่าตอนนี้แต่ละกลุ่มสินค้า
 * ใช้ตระกูลไหนเป็นค่าเริ่มต้นอยู่ (ดู AttributeFamilyController::defaultAssignments())
 * พร้อมปุ่มเปลี่ยน/ถอดตระกูลทีละกลุ่ม ซึ่งยิงไปที่ endpoint set/unset-default-for-groups
 * ตัวเดียวกับ dialog บนหน้าแก้ไขตระกูล แค่ส่ง category_ids ไปกลุ่มเดียว
 */
export function ManageDefaultsTab({ families, search, familyFilter, canEdit, canAssignDefault, canEditProductGroup }: Props) {
    const { t } = useTranslation('grid');
    const { t: tCatalog } = useTranslation('catalog');

    const [debouncedSearch, setDebouncedSearch] = useState(search);
    const [page, setPage] = useState(1);
    const [perPage, setPerPage] = useState(15);
    const [data, setData] = useState<DefaultAssignmentResponse | null>(null);
    const [loading, setLoading] = useState(false);
    const [reloadKey, setReloadKey] = useState(0);
    // the column header filters and sort, read by the endpoint (TableQuery: f[key] / sort / dir)
    const [columnFilters, setColumnFilters] = useState<Record<string, string>>({});
    const [sort, setSort] = useState<{ key: string; dir: 'asc' | 'desc' } | null>(null);

    const [changeRow, setChangeRow] = useState<DefaultAssignmentRow | null>(null);
    const [changeTarget, setChangeTarget] = useState<FamilyOption | null>(null);
    const [unassignRow, setUnassignRow] = useState<DefaultAssignmentRow | null>(null);
    const [submitting, setSubmitting] = useState(false);

    useEffect(() => {
        const timeout = setTimeout(() => {
            setDebouncedSearch(search);
            setPage(1);
        }, 300);
        return () => clearTimeout(timeout);
    }, [search]);

    // another family picked in the filter bar → back to page 1
    useEffect(() => setPage(1), [familyFilter]);

    useEffect(() => {
        const controller = new AbortController();
        const params = new URLSearchParams({ page: String(page), per_page: String(perPage) });
        if (debouncedSearch) params.set('search', debouncedSearch);
        if (familyFilter) params.set('family_id', String(familyFilter.id));
        Object.entries(columnFilters).forEach(([key, value]) => params.set(`f[${key}]`, value));
        if (sort) {
            params.set('sort', sort.key);
            params.set('dir', sort.dir);
        }

        setLoading(true);
        fetch(`/catalog/attributeFamilies/default-assignments?${params.toString()}`, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((res) => (res.ok ? res.json() : null))
            .then((json: DefaultAssignmentResponse | null) => {
                if (json) setData(json);
            })
            .catch(() => undefined)
            .finally(() => {
                if (!controller.signal.aborted) setLoading(false);
            });

        return () => controller.abort();
    }, [page, perPage, debouncedSearch, familyFilter, reloadKey, columnFilters, sort]);

    const reload = useCallback(() => setReloadKey((k) => k + 1), []);

    const submit = (url: string, groupId: number, onDone: () => void) => {
        setSubmitting(true);
        router.post(
            url,
            { category_ids: [groupId] },
            {
                preserveState: true,
                preserveScroll: true,
                onSuccess: () => {
                    onDone();
                    reload();
                },
                onFinish: () => setSubmitting(false),
            },
        );
    };

    const currentPage = data?.current_page ?? 1;
    const lastPage = data?.last_page ?? 1;

    const header = (key: string) => ({
        sort: {
            active: sort?.key === key,
            direction: sort?.key === key ? sort.dir : 'asc',
            onSort: () => {
                setSort(sort?.key === key && sort.dir === 'asc' ? { key, dir: 'desc' } : { key, dir: 'asc' });
                setPage(1);
            },
            onSortDirection: (direction: 'asc' | 'desc' | 'clear') => {
                setSort(direction === 'clear' ? null : { key, dir: direction });
                setPage(1);
            },
        },
        filter: {
            type: 'text' as const,
            value: columnFilters[key] ?? null,
            onChange: (value: string | null) => {
                setColumnFilters((current) => {
                    const next = { ...current };
                    if (value) next[key] = value;
                    else delete next[key];
                    return next;
                });
                setPage(1);
            },
        },
    });

    const columns: SmartTableColumn<DefaultAssignmentRow>[] = [
        { key: 'id', header: t('fields.id'), ...header('id'), priority: 'low', render: (row) => row.family_id },
        {
            key: 'code',
            header: t('fields.code'),
            ...header('code'),
            priority: 'always',
            render: (row) => <span style={{ fontWeight: 500 }}>{row.family_code}</span>,
        },
        { key: 'name', header: t('fields.name'), ...header('name'), priority: 'high', render: (row) => row.family_name || row.family_code },
        {
            key: 'group',
            header: tCatalog('manageDefaultsProductGroup'),
            ...header('group'),
            priority: 'always',
            render: (row) => (
                <div>
                    <div style={{ fontWeight: 500, color: 'var(--sapTextColor)', fontSize: 'var(--sapFontSize)' }}>{row.group_name}</div>
                    {(row.category_name || row.subcategory_name) && (
                        <div style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                            {[row.category_name, row.subcategory_name].filter(Boolean).join(' › ')}
                        </div>
                    )}
                </div>
            ),
        },
        {
            key: 'actions',
            header: t('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <FlexBox justifyContent="End" style={{ gap: '0.25rem' }}>
                    {canEdit && (
                        <Button
                            design="Transparent"
                            icon="edit"
                            tooltip={tCatalog('manageDefaultsEditFamily')}
                            accessibleName={tCatalog('manageDefaultsEditFamily')}
                            onClick={() => router.visit(`/catalog/attributeFamilies/${row.family_id}/edit`)}
                        />
                    )}
                    {canEditProductGroup && (
                        <Button
                            design="Transparent"
                            icon="popup-window"
                            tooltip={tCatalog('manageDefaultsOpenProductGroup')}
                            accessibleName={tCatalog('manageDefaultsOpenProductGroup')}
                            onClick={() => router.visit(`/catalog/product-groups/${row.group_id}/edit`)}
                        />
                    )}
                    {canAssignDefault && (
                        <Button
                            design="Transparent"
                            icon="switch-views"
                            tooltip={tCatalog('manageDefaultsChange')}
                            accessibleName={tCatalog('manageDefaultsChange')}
                            onClick={() => {
                                setChangeRow(row);
                                setChangeTarget(null);
                            }}
                        />
                    )}
                    {canAssignDefault && (
                        <Button
                            design="Transparent"
                            icon="broken-link"
                            tooltip={tCatalog('manageDefaultsUnassign')}
                            accessibleName={tCatalog('manageDefaultsUnassign')}
                            onClick={() => setUnassignRow(row)}
                        />
                    )}
                </FlexBox>
            ),
        },
    ];

    const changeOptions = changeRow ? families.filter((f) => f.id !== changeRow.family_id) : [];

    return (
        <>
            <SmartTable
                tableId="attribute-families-manage"
                title={tCatalog('manageDefaultsTableTitle')}
                count={data?.total ?? 0}
                columns={columns}
                rows={data?.data ?? []}
                getRowKey={(row) => `${row.group_id}-${row.family_id}`}
                loading={loading}
                emptyMessage={tCatalog('manageDefaultsEmpty')}
                toolbarEnd={
                    <ListPager
                        currentPage={currentPage}
                        lastPage={lastPage}
                        onPageChange={setPage}
                        perPage={perPage}
                        perPageOptions={[10, 15, 25, 50]}
                        onPerPageChange={(next) => {
                            setPerPage(next);
                            setPage(1);
                        }}
                    />
                }
            />

            {/* เปลี่ยนตระกูลเริ่มต้นของกลุ่มสินค้านี้ */}
            <FioriMessageBox
                open={changeRow !== null}
                onCancel={() => setChangeRow(null)}
                onConfirm={() => {
                    if (changeRow && changeTarget) {
                        submit(`/catalog/attributeFamilies/${changeTarget.id}/set-default-for-groups`, changeRow.group_id, () => setChangeRow(null));
                    }
                }}
                title={tCatalog('manageDefaultsChangeTitle')}
                severity="confirm"
                confirmLabel={tCatalog('manageDefaultsChange')}
                cancelLabel={t('cancel')}
                confirmLoading={submitting}
                confirmDisabled={!changeTarget || changeTarget.id === changeRow?.family_id}
            >
                {changeRow && (
                    <FlexBox direction="Column" style={{ gap: '0.75rem', minWidth: 'min(400px, 100%)' }}>
                        <Text>
                            {tCatalog('manageDefaultsChangeMessage', {
                                group: changeRow.group_name,
                                family: familyLabel({ code: changeRow.family_code, name: changeRow.family_name }),
                            })}
                        </Text>
                        <ComboBox
                            placeholder={tCatalog('manageDefaultsPickFamily')}
                            showClearIcon
                            selectedValue={changeTarget ? String(changeTarget.id) : undefined}
                            value={changeTarget ? familyLabel(changeTarget) : ''}
                            onInput={(e) => {
                                if ((e.target.value ?? '') === '' && changeTarget) setChangeTarget(null);
                            }}
                            onSelectionChange={(e) => {
                                const id = e.detail.item?.value;
                                setChangeTarget(id ? (changeOptions.find((f) => String(f.id) === id) ?? null) : null);
                            }}
                            style={{ width: '100%' }}
                        >
                            {changeOptions.map((f) => (
                                <ComboBoxItemCustom key={f.id} value={String(f.id)} text={familyLabel(f)}>
                                    <TwoLineListItem title={f.name || f.code} description={f.name ? f.code : null} />
                                </ComboBoxItemCustom>
                            ))}
                        </ComboBox>
                    </FlexBox>
                )}
            </FioriMessageBox>

            {/* ถอดตระกูลออกจากกลุ่มสินค้านี้ */}
            <FioriMessageBox
                open={unassignRow !== null}
                onCancel={() => setUnassignRow(null)}
                onConfirm={() => {
                    if (unassignRow) {
                        submit(`/catalog/attributeFamilies/${unassignRow.family_id}/unset-default-for-groups`, unassignRow.group_id, () =>
                            setUnassignRow(null),
                        );
                    }
                }}
                title={tCatalog('manageDefaultsUnassign')}
                severity="warning"
                destructive
                confirmLabel={tCatalog('manageDefaultsUnassign')}
                cancelLabel={t('cancel')}
                confirmLoading={submitting}
            >
                {unassignRow &&
                    tCatalog('manageDefaultsUnassignMessage', {
                        group: unassignRow.group_name,
                        family: familyLabel({ code: unassignRow.family_code, name: unassignRow.family_name }),
                    })}
            </FioriMessageBox>
        </>
    );
}
