import { FioriMessageBox } from '@/components/fiori-message-box';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useGridQuery } from '@/components/list-report/use-grid-query';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus } from '@/lib/fiori-style';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/close-command-field.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/filter.js';
import '@ui5/webcomponents-icons/dist/navigation-left-arrow.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/open-command-field.js';
import '@ui5/webcomponents-icons/dist/search.js';
import '@ui5/webcomponents-icons/dist/translate.js';
import { Button } from '@ui5/webcomponents-react';
import { useState } from 'react';
import { useTranslation } from 'react-i18next';

interface ProviderRow {
    id: number;
    name: string;
    type: string;
    enabled: boolean;
    is_default: boolean;
    [key: string]: unknown;
}
interface GridData {
    data: ProviderRow[];
    total: number;
    current_page?: number;
    last_page?: number;
    per_page?: number;
}
interface Props {
    gridData: GridData;
    filters: { search?: string; sort?: string; dir?: string };
}

export default function TranslationProviderIndex({ gridData, filters }: Props) {
    const { t } = useTranslation('grid');
    const { t: tSystem } = useTranslation('system');
    const { t: tNav } = useTranslation('nav');
    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('system'), href: '#' },
        { title: tNav('translationProviders'), href: '/system/translationProviders' },
    ];

    const { auth } = usePage<SharedData>().props;
    const permissions = auth.permissions || [];
    const canCreate = permissions.includes('translation_providers.create_translation_providers');
    const canEdit = permissions.includes('translation_providers.edit_translation_providers');
    const canDelete = permissions.includes('translation_providers.delete_translation_providers');

    const { search, setSearch, goToPage, setPerPage, sortFor, filterFor } = useGridQuery({
        url: '/system/translationProviders',
        filters,
        perPage: gridData.per_page,
    });
    const [deleteId, setDeleteId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    const [testingId, setTestingId] = useState<number | null>(null);

    // Column pop-in priority (SAP Fiori responsive table): name identifies
    // the row and always stays; type is important context and follows;
    // status/default reflow first as the least essential at a glance.
    // Actions (test/edit/delete) stay pinned alongside the identifying
    // column since they're directly-actionable controls.
    const columns: SmartTableColumn<ProviderRow>[] = [
        {
            key: 'name',
            header: tSystem('translationProviderName'),
            sort: sortFor('name'),
            filter: filterFor('name', 'text'),
            priority: 'always',
            render: (row) => <span style={{ fontWeight: 600 }}>{row.name}</span>,
        },
        {
            key: 'type',
            header: tSystem('translationProviderType'),
            sort: sortFor('type'),
            filter: filterFor('type', 'text'),
            priority: 'high',
            render: (row) => row.type,
        },
        {
            key: 'status',
            header: t('fields.status'),
            sort: sortFor('enabled'),
            filter: filterFor('enabled', 'boolean'),
            priority: 'medium',
            render: (row) => <FioriStatus label={row.enabled ? t('enabled') : t('disabled')} tone={row.enabled ? 'success' : 'neutral'} />,
        },
        {
            key: 'isDefault',
            header: tSystem('isDefaultProvider'),
            sort: sortFor('is_default'),
            filter: filterFor('is_default', 'boolean'),
            priority: 'low',
            render: (row) => (row.is_default ? <FioriStatus label={tSystem('defaultProvider')} tone="information" /> : null),
        },
        {
            key: 'actions',
            header: t('actionsHeader'),
            priority: 'always',
            align: 'right',
            render: (row) => (
                <div style={{ display: 'flex', justifyContent: 'flex-end', gap: '0.25rem' }}>
                    <Button
                        design="Transparent"
                        icon="translate"
                        tooltip={tSystem('testProvider')}
                        accessibleName={tSystem('testProvider')}
                        disabled={testingId === row.id}
                        loading={testingId === row.id}
                        loadingDelay={0}
                        onClick={() => {
                            setTestingId(row.id);
                            router.post(
                                `/system/translationProviders/${row.id}/test`,
                                {},
                                {
                                    preserveScroll: true,
                                    onFinish: () => setTestingId(null),
                                },
                            );
                        }}
                    />
                    {canEdit && (
                        <Button
                            design="Transparent"
                            icon="edit"
                            accessibleName={t('rowActions.edit')}
                            onClick={() => router.visit(`/system/translationProviders/${row.id}/edit`)}
                        />
                    )}
                    {canDelete && (
                        <Button design="Transparent" icon="delete" accessibleName={t('rowActions.delete')} onClick={() => setDeleteId(row.id)} />
                    )}
                </div>
            ),
        },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tSystem('translationProvidersTitle')} />
            <ListReportPage
                title={tSystem('translationProvidersTitle')}
                actions={
                    canCreate && (
                        <Button design="Emphasized" icon="add" onClick={() => router.visit('/system/translationProviders/create')}>
                            {tSystem('createTranslationProvider')}
                        </Button>
                    )
                }
                filterBar={<SearchFilterBar search={search} onSearchChange={setSearch} searchPlaceholder={tSystem('searchByName')} />}
            >
                <SmartTable
                    tableId="system-translation-providers"
                    title={tSystem('translationProvidersTitle')}
                    count={gridData.total}
                    columns={columns}
                    rows={gridData.data}
                    getRowKey={(row) => row.id}
                    emptyMessage={tSystem('noTranslationProvidersFound')}
                    toolbarEnd={
                        <ListPager
                            currentPage={gridData.current_page ?? 1}
                            lastPage={gridData.last_page ?? 1}
                            onPageChange={goToPage}
                            perPage={gridData.per_page}
                            perPageOptions={[10, 25, 50]}
                            onPerPageChange={setPerPage}
                        />
                    }
                />
            </ListReportPage>

            <FioriMessageBox
                open={deleteId !== null}
                onCancel={() => setDeleteId(null)}
                onConfirm={() => {
                    if (deleteId !== null) {
                        setDeleting(true);
                        router.delete(`/system/translationProviders/${deleteId}`, {
                            onSuccess: () => setDeleteId(null),
                            onFinish: () => setDeleting(false),
                        });
                    }
                }}
                title={t('confirmDeletion')}
                severity="warning"
                destructive
                confirmLabel={t('delete')}
                cancelLabel={t('cancel')}
                confirmLoading={deleting}
            >
                {tSystem('confirmDeleteTranslationProviderMessage')}
            </FioriMessageBox>
        </AppLayout>
    );
}
