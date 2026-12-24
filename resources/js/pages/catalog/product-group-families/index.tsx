import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { FilterGroupItem, Link, Option, Select, Tag, Text } from '@ui5/webcomponents-react';
import { useMemo, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { downloadFile } from '@/components/file-export-dialog';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import { useLocale } from '@/hooks/use-locale';
import { encodeQueryParams } from '@/lib/query-string';

import { MasterListPage, MasterListToolbar, MasterPagination, masterStyles, RowActions, StrongText } from '../master-crud';

interface FamilyRow {
    id: number;
    code: string;
    name: string | null;
    group_id: number | null;
    group_code: string | null;
    group_name: string | null;
    subcategory_name: string | null;
    category_name: string | null;
    attributes_count: number;
    /** still bound to the group it was made for */
    bound: boolean;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    families: PaginatedData<FamilyRow>;
    categories: { id: number; name: string }[];
    subcategories: { id: number; name: string; parent_id: number }[];
    filters: ServerTableFilters & { category?: number | ''; subcategory?: number | '' };
}

const URL = '/catalog/product-group-families';

/**
 * "รายการตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" — the attribute families made for one product group each;
 * the create button opens "สร้างตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" (./create.tsx).
 */
export default function ProductGroupFamilyIndex({ families, categories, subcategories, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('attribute_families.create_attribute_families');
    const canEdit = permissions.includes('attribute_families.edit_attribute_families');
    const canDelete = permissions.includes('attribute_families.delete_attribute_families');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('productGroupFamilies.title'), href: URL },
    ];

    const [category, setCategory] = useState(filters.category ? String(filters.category) : '');
    const [subcategory, setSubcategory] = useState(filters.subcategory ? String(filters.subcategory) : '');
    const [perPage, setPerPage] = useState<number>(families.per_page ?? 15);
    const [deleteRow, setDeleteRow] = useState<FamilyRow | null>(null);
    const [deleting, setDeleting] = useState(false);
    const table = useServerTable(URL, filters, { category, subcategory, per_page: perPage });
    const search = table.search;

    // every row the search / filters show (all pages), headers in the page's language
    const { locale } = useLocale();
    const exportList = (format: 'xlsx' | 'csv') =>
        downloadFile(`${URL}/export?${encodeQueryParams({ format, search, category, subcategory, locale, ...table.params }).join('&')}`);

    const subcategoryOptions = useMemo(
        () => (category === '' ? subcategories : subcategories.filter((s) => String(s.parent_id) === category)),
        [subcategories, category],
    );

    const applyFilters = (next: { category?: string; subcategory?: string }) => {
        const nextCategory = next.category ?? category;
        // a subcategory outside the chosen category no longer applies
        let nextSubcategory = next.subcategory ?? subcategory;
        if (next.category !== undefined && nextSubcategory !== '') {
            const sub = subcategories.find((s) => String(s.id) === nextSubcategory);
            if (sub && nextCategory !== '' && String(sub.parent_id) !== nextCategory) nextSubcategory = '';
        }
        setCategory(nextCategory);
        setSubcategory(nextSubcategory);
        table.reload({ category: nextCategory, subcategory: nextSubcategory });
    };

    const clearAll = () => {
        setCategory('');
        setSubcategory('');
        // a search change reloads by itself (debounced) — avoid a second request
        if (search) table.setSearch('');
        else table.reload({ category: '', subcategory: '' });
    };

    const confirmDelete = () => {
        if (!deleteRow) return;
        setDeleting(true);
        router.delete(`/catalog/attributeFamilies/${deleteRow.id}?from=product-group-families`, {
            preserveScroll: true,
            onFinish: () => {
                setDeleting(false);
                setDeleteRow(null);
            },
        });
    };

    // the header menu: sort and filter, on the server over every row (TableQuery)
    const sortHeader = (field: string, label: string, filter: SmartTableColumnFilter['type'] | null = 'text') => ({
        header: label,
        sort: table.sortFor(field),
        filter: filter ? table.filterFor(field, filter) : undefined,
    });

    const columns: SmartTableColumn<FamilyRow>[] = [
        {
            key: 'code',
            ...sortHeader('code', t('code')),
            priority: 'medium',
            render: (row) => <span className={masterStyles.secondary}>{row.code}</span>,
        },
        {
            key: 'name',
            ...sortHeader('name', t('productGroupFamilies.family')),
            priority: 'always',
            render: (row) => <StrongText>{row.name || row.code}</StrongText>,
        },
        {
            key: 'group',
            ...sortHeader('group', t('familyBindings.productGroup')),
            priority: 'always',
            render: (row) => (
                <div style={{ display: 'flex', flexDirection: 'column', gap: '0.125rem', padding: '0.25rem 0' }}>
                    <span>
                        {row.group_name ?? '—'}
                        {row.group_code && <span className={masterStyles.secondary}>{` (${row.group_code})`}</span>}
                    </span>
                    {(row.category_name || row.subcategory_name) && (
                        <span style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                            {[row.category_name, row.subcategory_name].filter(Boolean).join(' › ')}
                        </span>
                    )}
                </div>
            ),
        },
        {
            key: 'bound',
            ...sortHeader('bound', t('productGroupFamilies.binding'), 'boolean'),
            priority: 'medium',
            render: (row) =>
                row.bound ? (
                    <Tag design="Positive" hideStateIcon>
                        {t('productGroupFamilies.bound')}
                    </Tag>
                ) : (
                    // the family bindings page removed it from its group — offer the way back
                    <Link
                        href={`/catalog/family-bindings/create?group=${row.group_id}`}
                        onClick={(e) => {
                            e.preventDefault();
                            router.visit(`/catalog/family-bindings/create?group=${row.group_id}`);
                        }}
                    >
                        {t('productGroupFamilies.notBound')}
                    </Link>
                ),
        },
        {
            key: 'attributes_count',
            ...sortHeader('attributes_count', t('productGroupFamilies.attributesCount'), null),
            priority: 'low',
            align: 'right',
            render: (row) => (row.attributes_count ? <Text>{row.attributes_count}</Text> : <span className={masterStyles.dash}>0</span>),
        },
        ...(canEdit || canDelete
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: FamilyRow) => (
                          <RowActions
                              onEdit={canEdit ? () => router.visit(`/catalog/attributeFamilies/${row.id}/edit`) : undefined}
                              onDelete={canDelete ? () => setDeleteRow(row) : undefined}
                          />
                      ),
                  },
              ]
            : []),
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('productGroupFamilies.title')} />
            <MasterListPage
                title={t('productGroupFamilies.title')}
                addLabel={t('generateFromProductGroupsDialogTitle')}
                onAdd={canCreate ? () => router.visit(`${URL}/create`) : undefined}
                filterBar={
                    <MasterListToolbar
                        search={search}
                        onSearchChange={table.setSearch}
                        searchPlaceholder={t('productGroupFamilies.search')}
                        activeCount={(category ? 1 : 0) + (subcategory ? 1 : 0)}
                        onClear={clearAll}
                        variantValue={{ category, subcategory }}
                        variantStandard={{ category: '', subcategory: '' }}
                        onApplyVariant={(v) =>
                            applyFilters({
                                category: typeof v.category === 'string' ? v.category : '',
                                subcategory: typeof v.subcategory === 'string' ? v.subcategory : '',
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
                            </>
                        }
                    />
                }
            >
                <SmartTable
                    tableId="product-group-families"
                    export={{ formats: ['xlsx', 'csv'], onExport: (format) => exportList(format === 'csv' ? 'csv' : 'xlsx') }}
                    title={t('productGroupFamilies.title')}
                    count={families.total}
                    columns={columns}
                    rows={families.data}
                    getRowKey={(row) => row.id}
                    rowHighlight={(row) => (row.bound ? 'None' : 'Critical')}
                    emptyMessage={t('productGroupFamilies.empty')}
                    toolbarEnd={
                        <MasterPagination
                            currentPage={families.current_page ?? 1}
                            lastPage={families.last_page ?? 1}
                            label={tGrid('pageOf', { lastPage: families.last_page ?? 1 })}
                            onPageChange={table.goToPage}
                        >
                            <Select
                                style={{ width: '5rem' }}
                                value={String(perPage)}
                                accessibleName={tGrid('perPage')}
                                onChange={(e) => {
                                    const value = Number(e.detail.selectedOption.value);
                                    setPerPage(value);
                                    table.reload({ per_page: value });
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
                {t('productGroupFamilies.confirmDelete', { name: deleteRow?.name || deleteRow?.code || '', group: deleteRow?.group_name ?? '' })}
            </FioriMessageBox>
        </AppLayout>
    );
}
