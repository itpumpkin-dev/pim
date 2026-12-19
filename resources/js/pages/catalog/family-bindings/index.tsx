import { TwoLineListItem } from '@/components/two-line-list-item';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/search.js';
import {
    Button,
    ComboBox,
    ComboBoxItemCustom,
    FilterGroupItem,
    Link,
    Option,
    SegmentedButton,
    SegmentedButtonItem,
    Select,
    Tag,
} from '@ui5/webcomponents-react';
import { useEffect, useMemo, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
import { SmartTable } from '@/components/list-report/smart-table';

import { MasterListPage, MasterListToolbar, MasterPagination, masterStyles, RowActions, StrongText } from '../master-crud';

interface FamilyRef {
    id: number;
    code: string;
    name: string;
}

interface BindingRow {
    id: number;
    code: string;
    name: string;
    category_name: string | null;
    subcategory_name: string | null;
    products_count: number;
    /** bound families in their sort order — the first is the default family */
    families: FamilyRef[];
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

/** bound = has a family (default), unbound = product groups with no family yet, all = every product group */
type BindingStatus = 'bound' | 'unbound' | 'all';
const STATUSES: BindingStatus[] = ['bound', 'unbound', 'all'];
const isStatus = (v: unknown): v is BindingStatus => typeof v === 'string' && (STATUSES as string[]).includes(v);

interface Props {
    bindings: PaginatedData<BindingRow>;
    statusCounts: Record<BindingStatus, number>;
    categories: { id: number; name: string }[];
    subcategories: { id: number; name: string; parent_id: number }[];
    families: FamilyRef[];
    filters: { status?: BindingStatus; search?: string; category?: number | ''; subcategory?: number | ''; family?: number | '' };
}

const URL = '/catalog/family-bindings';

export default function FamilyBindingIndex({ bindings, statusCounts, categories, subcategories, families, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const canManage = (auth.permissions || []).includes('attribute_families.assign_default_family');
    const canTrace = (auth.permissions || []).includes('products.list_products');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('familyBindings.title'), href: URL },
    ];

    const [status, setStatus] = useState<BindingStatus>(isStatus(filters.status) ? filters.status : 'bound');
    const [search, setSearch] = useState(filters.search ?? '');
    const [category, setCategory] = useState(filters.category ? String(filters.category) : '');
    const [subcategory, setSubcategory] = useState(filters.subcategory ? String(filters.subcategory) : '');
    const [family, setFamily] = useState(filters.family ? String(filters.family) : '');
    const [perPage, setPerPage] = useState<number>(bindings.per_page ?? 15);
    const [deleteRow, setDeleteRow] = useState<BindingRow | null>(null);
    const [deleting, setDeleting] = useState(false);
    const firstRender = useRef(true);

    type Query = { status: BindingStatus; search: string; category: string; subcategory: string; family: string; per_page: number; page?: number };
    const current = (): Query => ({ status, search, category, subcategory, family, per_page: perPage });
    const load = (next: Partial<Query>) => router.get(URL, { ...current(), ...next }, { preserveState: true, replace: true });

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timeout = setTimeout(() => load({}), 300);
        return () => clearTimeout(timeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const subcategoryOptions = useMemo(
        () => (category === '' ? subcategories : subcategories.filter((s) => String(s.parent_id) === category)),
        [subcategories, category],
    );

    const applyFilters = (next: { category?: string; subcategory?: string; family?: string }) => {
        const nextCategory = next.category ?? category;
        // a subcategory outside the chosen category no longer applies
        let nextSubcategory = next.subcategory ?? subcategory;
        if (next.category !== undefined && nextSubcategory !== '') {
            const sub = subcategories.find((s) => String(s.id) === nextSubcategory);
            if (sub && nextCategory !== '' && String(sub.parent_id) !== nextCategory) nextSubcategory = '';
        }
        const nextFamily = next.family ?? family;
        setCategory(nextCategory);
        setSubcategory(nextSubcategory);
        setFamily(nextFamily);
        load({ category: nextCategory, subcategory: nextSubcategory, family: nextFamily, page: 1 });
    };

    const chooseStatus = (next: BindingStatus) => {
        if (next === status) return;
        setStatus(next);
        load({ status: next, page: 1 });
    };
    // groups with nothing bound can't match a family
    const familyFilterApplies = status !== 'unbound';

    const clearAll = () => {
        setCategory('');
        setSubcategory('');
        setFamily('');
        // a search change reloads by itself (debounced) — avoid a second request
        if (search) setSearch('');
        else load({ category: '', subcategory: '', family: '', page: 1 });
    };

    const confirmDelete = () => {
        if (!deleteRow) return;
        setDeleting(true);
        router.delete(`${URL}/${deleteRow.id}`, {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(false);
                setDeleteRow(null);
            },
        });
    };

    const familyLabel = (f: FamilyRef) => (f.name && f.name !== f.code ? `${f.name} (${f.code})` : f.code);

    const columns: FioriResponsiveColumn<BindingRow>[] = [
        {
            key: 'code',
            header: t('code'),
            priority: 'medium',
            render: (row) => <span className={masterStyles.secondary}>{row.code}</span>,
        },
        {
            key: 'group',
            header: t('familyBindings.productGroup'),
            priority: 'always',
            render: (row) => (
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', padding: '0.25rem 0' }}>
                    <StrongText>{row.name}</StrongText>
                    {(row.category_name || row.subcategory_name) && (
                        <span style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                            {[row.category_name, row.subcategory_name].filter(Boolean).join(' › ')}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'families',
            header: t('familyBindings.families'),
            priority: 'always',
            render: (row) => (
                <div style={{ display: 'flex', gap: '0.25rem', flexWrap: 'wrap', padding: '0.25rem 0' }}>
                    {row.families.length === 0 && (
                        <Tag design="Critical" hideStateIcon>
                            {t('familyBindings.notBound')}
                        </Tag>
                    )}
                    {row.families.map((f, index) => (
                        <Tag key={f.id} design={index === 0 ? 'Information' : 'Neutral'} hideStateIcon title={familyLabel(f)}>
                            {`${index + 1}. ${f.name || f.code}`}
                        </Tag>
                    ))}
                </div>
            ),
        },
        {
            key: 'family_codes',
            header: t('familyBindings.familyCodes'),
            priority: 'medium',
            render: (row) =>
                row.families.length === 0 ? (
                    <span className={masterStyles.dash}>-</span>
                ) : (
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', padding: '0.25rem 0' }}>
                        {row.families.map((f, index) => (
                            <span key={f.id} className={masterStyles.secondary}>{`${index + 1}. ${f.code}`}</span>
                        ))}
                    </div>
                ),
        },
        {
            key: 'products_count',
            header: t('productsCount'),
            priority: 'low',
            align: 'right',
            render: (row) =>
                row.products_count ? (
                    <Link
                        href={`/catalog/products?category_id=${row.id}&category_name=${encodeURIComponent(row.name)}`}
                        onClick={(e) => {
                            e.preventDefault();
                            router.visit(`/catalog/products?category_id=${row.id}&category_name=${encodeURIComponent(row.name)}`);
                        }}
                        style={{ fontWeight: 600 }}
                    >
                        {row.products_count}
                    </Link>
                ) : (
                    <span className={masterStyles.dash}>0</span>
                ),
        },
        ...(canManage
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: BindingRow) =>
                          row.families.length === 0 ? (
                              // nothing to edit or remove yet — open the create form with this group picked
                              <RowActions>
                                  <Button
                                      design="Transparent"
                                      icon="chain-link"
                                      tooltip={t('familyBindings.bindNow')}
                                      accessibleName={t('familyBindings.bindNow')}
                                      onClick={() => router.visit(`${URL}/create?group=${row.id}`)}
                                  />
                              </RowActions>
                          ) : (
                              <RowActions onEdit={() => router.visit(`${URL}/${row.id}/edit`)} onDelete={() => setDeleteRow(row)} />
                          ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('familyBindings.title')} />
            <MasterListPage
                title={t('familyBindings.title')}
                addLabel={t('familyBindings.create')}
                onAdd={canManage ? () => router.visit(`${URL}/create`) : undefined}
                actions={
                    canTrace ? (
                        <Button icon="search" onClick={() => router.visit(`${URL}/trace`)}>
                            {tNav('productCategoryTrace')}
                        </Button>
                    ) : undefined
                }
                filterBar={
                    <MasterListToolbar
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('familyBindings.search')}
                        activeCount={(category ? 1 : 0) + (subcategory ? 1 : 0) + (family && familyFilterApplies ? 1 : 0)}
                        onClear={clearAll}
                        variantValue={{ category, subcategory, family }}
                        variantStandard={{ category: '', subcategory: '', family: '' }}
                        onApplyVariant={(v) =>
                            applyFilters({
                                category: typeof v.category === 'string' ? v.category : '',
                                subcategory: typeof v.subcategory === 'string' ? v.subcategory : '',
                                family: typeof v.family === 'string' ? v.family : '',
                            })
                        }
                        filters={
                            <>
                                <FilterGroupItem filterKey="category" label={t('category')} active={category !== ''}>
                                    <Select
                                        value={category}
                                        accessibleName={t('category')}
                                        onChange={(e) => applyFilters({ category: e.detail.selectedOption.value ?? '' })}
                                    >
                                        <Option value="">{t('allCategories')}</Option>
                                        {categories.map((c) => (
                                            <Option key={c.id} value={String(c.id)}>
                                                {c.name}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="subcategory" label={t('subcategory')} active={subcategory !== ''}>
                                    <Select
                                        value={subcategory}
                                        accessibleName={t('subcategory')}
                                        onChange={(e) => applyFilters({ subcategory: e.detail.selectedOption.value ?? '' })}
                                    >
                                        <Option value="">{t('allSubcategories')}</Option>
                                        {subcategoryOptions.map((s) => (
                                            <Option key={s.id} value={String(s.id)}>
                                                {s.name}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                                <FilterGroupItem filterKey="family" label={t('attributeFamily')} active={family !== '' && familyFilterApplies}>
                                    <ComboBox
                                        disabled={!familyFilterApplies}
                                        title={familyFilterApplies ? undefined : t('familyBindings.familyFilterUnbound')}
                                        placeholder={t('familyBindings.allFamilies')}
                                        accessibleName={t('attributeFamily')}
                                        showClearIcon
                                        selectedValue={family || undefined}
                                        value={
                                            family ? familyLabel(families.find((f) => String(f.id) === family) ?? { id: 0, code: '', name: '' }) : ''
                                        }
                                        onInput={(e) => {
                                            if ((e.target.value ?? '') === '' && family) applyFilters({ family: '' });
                                        }}
                                        onSelectionChange={(e) => applyFilters({ family: e.detail.item?.value ?? '' })}
                                    >
                                        {families.map((f) => (
                                            <ComboBoxItemCustom key={f.id} value={String(f.id)} text={familyLabel(f)}>
                                                <TwoLineListItem title={f.name || f.code} description={f.name && f.name !== f.code ? f.code : null} />
                                            </ComboBoxItemCustom>
                                        ))}
                                    </ComboBox>
                                </FilterGroupItem>
                            </>
                        }
                    />
                }
            >
                <SmartTable
                    tableId="family-bindings"
                    title={t('familyBindings.title')}
                    count={bindings.total}
                    columns={columns}
                    rows={bindings.data}
                    getRowKey={(row) => row.id}
                    rowHighlight={(row) => (row.families.length === 0 ? 'Critical' : 'None')}
                    emptyMessage={t(
                        status === 'unbound' ? 'familyBindings.emptyUnbound' : status === 'all' ? 'familyBindings.emptyAll' : 'familyBindings.empty',
                    )}
                    actions={
                        <SegmentedButton
                            accessibleName={t('familyBindings.status')}
                            onSelectionChange={(e) => {
                                const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                                if (isStatus(v)) chooseStatus(v);
                            }}
                        >
                            {STATUSES.map((s) => (
                                <SegmentedButtonItem key={s} data-value={s} selected={status === s}>
                                    {`${t(`familyBindings.status_${s}`)} (${statusCounts[s].toLocaleString('th-TH')})`}
                                </SegmentedButtonItem>
                            ))}
                        </SegmentedButton>
                    }
                    toolbarEnd={
                        <MasterPagination
                            currentPage={bindings.current_page ?? 1}
                            lastPage={bindings.last_page ?? 1}
                            label={tGrid('pageOf', { lastPage: bindings.last_page ?? 1 })}
                            onPageChange={(page) => load({ page })}
                        >
                            <Select
                                style={{ width: '5rem' }}
                                value={String(perPage)}
                                accessibleName={tGrid('perPage')}
                                onChange={(e) => {
                                    const value = Number(e.detail.selectedOption.value);
                                    setPerPage(value);
                                    load({ page: 1, per_page: value });
                                }}
                            >
                                {[10, 15, 25, 50].map((n) => (
                                    <Option key={n} value={String(n)}>
                                        {n}
                                    </Option>
                                ))}
                            </Select>
                        </MasterPagination>
                    }
                />
            </MasterListPage>

            <FioriMessageBox
                open={deleteRow !== null}
                onCancel={() => setDeleteRow(null)}
                onConfirm={confirmDelete}
                title={tGrid('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={tGrid('delete')}
                cancelLabel={tGrid('cancel')}
                confirmLoading={deleting}
            >
                {t('familyBindings.confirmDelete', { name: deleteRow?.name ?? '' })}
            </FioriMessageBox>
        </AppLayout>
    );
}
