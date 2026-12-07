import { MasterExportButton } from '@/components/catalog/master-export-button';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable } from '@/components/list-report/smart-table';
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
import { useEffect, useRef, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { type FioriResponsiveColumn } from '@/components/fiori-responsive-table';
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
    filters: { search?: string; category?: number | '' };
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

    const [search, setSearch] = useState(filters.search ?? '');
    const [category, setCategory] = useState<string>(filters.category ? String(filters.category) : '');
    const [perPage, setPerPage] = useState<number>(subcategories.per_page ?? 15);
    const firstRender = useRef(true);

    const query = (extra: Record<string, unknown>) => ({ search, category, per_page: perPage, ...extra });

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }
        const timeout = setTimeout(() => {
            router.get('/catalog/subcategories', query({}), { preserveState: true, replace: true });
        }, 300);
        return () => clearTimeout(timeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const currentPage = subcategories.current_page ?? 1;
    const lastPage = subcategories.last_page ?? 1;
    const goToPage = (page: number) => router.get('/catalog/subcategories', query({ page }), { preserveState: true });

    const applyCategory = (value: string) => {
        setCategory(value);
        router.get('/catalog/subcategories', query({ category: value }), { preserveState: true });
    };
    const handlePerPageChange = (value: number) => {
        setPerPage(value);
        router.get('/catalog/subcategories', query({ page: 1, per_page: value }), { preserveState: true });
    };

    const columns: FioriResponsiveColumn<SubcategoryItem>[] = [
        {
            key: 'thumbnail',
            header: t('thumbnail'),
            priority: 'low',
            hideInPopin: true,
            render: (row) => <ClickableThumbnail src={row.thumbnail_url || DEFAULT_MASTER_THUMBNAIL} alt={row.name} size={36} radius={1} />,
        },
        {
            key: 'code',
            header: t('code'),
            priority: 'medium',
            render: (row) => <span className={styles.muted}>{row.code}</span>,
        },
        {
            key: 'name',
            header: t('subcategoryName'),
            priority: 'always',
            render: (row) => <span className={styles.strong}>{row.name}</span>,
        },
        {
            key: 'category',
            header: t('category'),
            priority: 'high',
            render: (row) => <span>{row.category_name || '-'}</span>,
        },
        {
            key: 'groups_count',
            header: tNav('productGroups'),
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
            header: t('productsCount'),
            priority: 'medium',
            align: 'right',
            render: (row) =>
                row.products_count ? <span className={styles.strong}>{row.products_count}</span> : <span className={styles.disabled}>0</span>,
        },
        {
            key: 'status',
            header: t('status'),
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
                            <MasterExportButton type="subcategories" />
                            {canCreate && (
                                <Button design="Emphasized" icon="add" onClick={() => router.visit('/catalog/subcategories/create')}>
                                    {t('createSubcategory')}
                                </Button>
                            )}
                        </>
                    }
                    filterBar={
                        <SearchFilterBar
                            search={search}
                            onSearchChange={setSearch}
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
                                onPageChange={goToPage}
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
