import { masterTableExport } from '@/components/catalog/master-export-button';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { useServerTable, type ServerTableFilters } from '@/components/list-report/use-server-table';
import AppLayout from '@/layouts/app-layout';
import { DEFAULT_MASTER_THUMBNAIL } from '@/lib/default-thumbnail';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-left.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-right.js';
import '@ui5/webcomponents-icons/dist/sys-first-page.js';
import '@ui5/webcomponents-icons/dist/sys-last-page.js';
import { Button, FilterGroupItem, Link, Option, Select } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

import { ClickableThumbnail, ImagePreviewProvider } from '@/components/image-preview';
import { FioriStatus } from '@/lib/fiori-style';

import styles from '../categories/category-pages.module.css';

interface SubcategoryItem {
    id: number;
    code: string;
    name: string;
    category_name: string | null;
    thumbnail_url: string | null;
    children_count?: number;
    products_count?: number;
    is_active: boolean;
}

interface PaginatedData<T> {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    total: number;
}

interface Props {
    subcategories: PaginatedData<SubcategoryItem>;
    categories: { id: number; name: string }[];
    filters: ServerTableFilters & { category?: number | '' };
}

const PER_PAGE_OPTIONS = [10, 15, 25, 50];

export default function SubcategoryIndex({ subcategories, categories, filters }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tGrid } = useTranslation('grid');
    const { t: tNav } = useTranslation('nav');

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('subcategories.create_subcategories');
    const canEdit = permissions.includes('subcategories.edit_subcategories');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: tNav('subCategories'), href: '/catalog/subcategories' },
    ];

    const [category, setCategory] = useState<string>(filters.category ? String(filters.category) : '');
    const perPage = subcategories.per_page ?? 15;
    const table = useServerTable('/catalog/subcategories', filters, { category, per_page: perPage });

    const currentPage = subcategories.current_page ?? 1;
    const lastPage = subcategories.last_page ?? 1;

    const applyCategory = (value: string) => {
        setCategory(value);
        table.reload({ category: value });
    };
    const handlePerPageChange = (value: number) => {
        table.reload({ per_page: value });
    };

    // the header menu: sort and filter, on the server over every row (TableQuery)
    const sortHeader = (field: string, label: string, filter: SmartTableColumnFilter['type'] | null = 'text', sortable = true) => ({
        header: label,
        sort: sortable ? table.sortFor(field) : undefined,
        filter: filter ? table.filterFor(field, filter) : undefined,
    });

    const columns: SmartTableColumn<SubcategoryItem>[] = [
        {
            key: 'thumbnail',
            header: t('thumbnail'),
            priority: 'low',
            hideInPopin: true,
            render: (row) => <ClickableThumbnail src={row.thumbnail_url || DEFAULT_MASTER_THUMBNAIL} alt={row.name} size={36} radius={1} />,
        },
        {
            key: 'code',
            ...sortHeader('code', t('code')),
            priority: 'medium',
            render: (row) => <span className={styles.muted}>{row.code}</span>,
        },
        {
            key: 'name',
            ...sortHeader('name', t('subcategoryName')),
            priority: 'always',
            render: (row) => <span className={styles.strong}>{row.name}</span>,
        },
        {
            key: 'category',
            ...sortHeader('category', t('category')),
            priority: 'high',
            render: (row) => <span>{row.category_name || '-'}</span>,
        },
        {
            key: 'groups_count',
            ...sortHeader('groups_count', tNav('productGroups'), null),
            priority: 'medium',
            align: 'right',
            render: (row) =>
                row.children_count ? (
                    <Link
                        href={`/catalog/product-groups?subcategory=${row.id}`}
                        className={styles.link}
                        onClick={(e) => {
                            e.preventDefault();
                            router.visit(`/catalog/product-groups?subcategory=${row.id}`);
                        }}
                    >
                        {row.children_count}
                    </Link>
                ) : (
                    <span className={styles.disabled}>0</span>
                ),
        },
        {
            key: 'products_count',
            ...sortHeader('products_count', t('productsCount'), null),
            priority: 'medium',
            align: 'right',
            render: (row) =>
                row.products_count ? <span className={styles.strong}>{row.products_count}</span> : <span className={styles.disabled}>0</span>,
        },
        {
            key: 'status',
            ...sortHeader('status', t('status'), 'boolean'),
            priority: 'high',
            render: (row) => <FioriStatus label={row.is_active ? t('active') : t('nonActive')} tone={row.is_active ? 'success' : 'neutral'} />,
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      render: (row: SubcategoryItem) => (
                          <div className={styles.rowActions}>
                              <Button
                                  design="Transparent"
                                  icon="edit"
                                  tooltip={tGrid('rowActions.edit')}
                                  accessibleName={tGrid('rowActions.edit')}
                                  onClick={() => router.visit(`/catalog/subcategories/${row.id}/edit`)}
                              />
                          </div>
                      ),
                  },
              ]
            : []),
    ];

    return (
        <ImagePreviewProvider>
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title={tNav('subCategories')} />
                <ListReportPage
                    title={tNav('subCategories')}
                    actions={
                        <>
                            {canCreate && (
                                <Button design="Emphasized" icon="add" onClick={() => router.visit('/catalog/subcategories/create')}>
                                    {t('createSubcategory')}
                                </Button>
                            )}
                        </>
                    }
                    filterBar={
                        <SearchFilterBar
                            search={table.search}
                            onSearchChange={table.setSearch}
                            searchPlaceholder={t('searchSubcategories')}
                            activeCount={category ? 1 : 0}
                            variantValue={{ category }}
                            variantStandard={{ category: '' }}
                            onApplyVariant={(v) => applyCategory(typeof v.category === 'string' ? v.category : '')}
                            filters={
                                <FilterGroupItem filterKey="category" label={t('category')} active={category !== ''}>
                                    <Select
                                        value={category}
                                        accessibleName={t('category')}
                                        onChange={(e) => applyCategory(e.detail.selectedOption.value ?? '')}
                                    >
                                        <Option value="">{t('allCategories')}</Option>
                                        {categories.map((c) => (
                                            <Option key={c.id} value={String(c.id)}>
                                                {c.name}
                                            </Option>
                                        ))}
                                    </Select>
                                </FilterGroupItem>
                            }
                        />
                    }
                >
                    <SmartTable
                        tableId="subcategories"
                        export={masterTableExport('subcategories')}
                        title={tNav('subCategories')}
                        count={subcategories.total}
                        columns={columns}
                        rows={subcategories.data}
                        getRowKey={(row) => row.id}
                        emptyMessage={t('noSubcategoriesFound')}
                        toolbarEnd={
                            <ListPager
                                currentPage={currentPage}
                                lastPage={lastPage}
                                onPageChange={table.goToPage}
                                perPage={perPage}
                                perPageOptions={PER_PAGE_OPTIONS}
                                onPerPageChange={handlePerPageChange}
                            />
                        }
                    />
                </ListReportPage>
            </AppLayout>
        </ImagePreviewProvider>
    );
}
