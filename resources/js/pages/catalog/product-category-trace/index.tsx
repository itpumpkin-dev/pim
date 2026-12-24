import { EmptyIllustration } from '@/components/empty-illustration';
import { FioriFormGroup, FioriMessageStrip } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn } from '@/components/list-report/smart-table';
import { useClientTable } from '@/components/list-report/use-client-table';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/add.js';
import '@ui5/webcomponents-icons/dist/chain-link.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/less.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/upload.js';
import { Button, Link, Tag, Text, Timeline, TimelineItem } from '@ui5/webcomponents-react';
import { useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import { RowActions } from '../master-crud';

interface Ref {
    id: number;
    code: string;
    name: string | null;
}

interface FamilyBinding extends Ref {
    sort_order: number;
}

interface LinkRow extends Ref {
    parent_id: number | null;
    depth: number;
    stale: boolean;
    /** ids removing this link takes with it */
    removes: number[];
    matched_by: string | null;
    linked_at: string | null;
    linked_source: string | null;
    linked_by: string | null;
    families_updated_at: string | null;
    updated_at: string | null;
    families: FamilyBinding[];
}

interface EffectiveFamily extends Ref {
    from: (Ref & { stale: boolean })[];
}

interface HistoryEntry {
    id: number;
    event: 'created' | 'duplicated' | 'categories_updated' | 'attribute_families_updated';
    at: string | null;
    actor: string | null;
    via_console: boolean;
    url: string | null;
    source?: string | null;
    added?: Ref[];
    removed?: Ref[];
    job?: { id: number; config: string | null } | null;
    codes?: string[] | null;
    group?: Ref;
    families_before?: Ref[];
    families_after?: Ref[];
}

interface Trace {
    product: { id: number; sku: string; name: string | null; created_at: string | null };
    codes: Record<string, string>;
    links: LinkRow[];
    group_count: number;
    effective_families: EffectiveFamily[];
    history: HistoryEntry[];
}

interface Props {
    sku: string;
    trace: Trace | null;
}

const URL = '/catalog/family-bindings/trace';
const BINDINGS_URL = '/catalog/family-bindings';
const LEVEL_KEYS = ['category', 'subcategory', 'productGroup'] as const;
const CODE_ATTRIBUTES = ['pcatname', 'psubcatname', 'productgroupname'] as const;

const label = (r: Ref) => (r.name ? `${r.code} — ${r.name}` : r.code);

export default function ProductCategoryTrace({ sku, trace }: Props) {
    const { t, i18n } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const [search, setSearch] = useState(sku);
    const { t: tGrid } = useTranslation('grid');
    const { auth } = usePage<SharedData>().props;
    const canEdit = (auth.permissions || []).includes('products.edit_products');
    const [deleteTarget, setDeleteTarget] = useState<LinkRow | null>(null);
    const [deleting, setDeleting] = useState(false);

    const removeLink = () => {
        if (!trace || !deleteTarget) return;
        setDeleting(true);
        router.delete(`${URL}/${trace.product.id}/categories/${deleteTarget.id}`, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => setDeleteTarget(null),
            onFinish: () => setDeleting(false),
        });
    };

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('familyBindings.title'), href: BINDINGS_URL },
        { title: tNav('productCategoryTrace'), href: URL },
    ];

    const go = (value = search) => router.get(URL, value.trim() ? { sku: value.trim() } : {}, { preserveState: true, replace: true });

    const formatDate = (iso: string | null) => (iso ? new Date(iso).toLocaleString(i18n.language, { dateStyle: 'medium', timeStyle: 'short' }) : '—');

    const levelLabel = (depth: number) => t(`productCategoryTrace.level.${LEVEL_KEYS[Math.min(depth, 2)]}`);

    // the column header sort and filters (the grid view); unsorted, the links keep their tree order
    const sourceOf = (row: LinkRow) => (row.stale ? 'stale' : row.matched_by ? 'matched' : 'chosen');
    const table = useClientTable(trace?.links ?? [], {
        updated: { type: 'date', value: (row) => row.updated_at },
        level: {
            type: 'option',
            value: (row) => Math.min(row.depth, 2),
            options: LEVEL_KEYS.map((_, depth) => ({ value: String(depth), label: levelLabel(depth) })),
        },
        category: { type: 'text', value: (row) => [row.code, row.name] },
        source: {
            type: 'option',
            value: sourceOf,
            options: [
                { value: 'stale', label: t('productCategoryTrace.sourceStale') },
                { value: 'matched', label: t('productCategoryTrace.sourceMatched', { attribute: '' }).trim() },
                { value: 'chosen', label: t('productCategoryTrace.sourceUnderChosen') },
            ],
        },
        families: { type: 'text', value: (row) => row.families.flatMap((f) => [f.code, f.name]) },
    });
    const header = (key: string) => ({ sort: table.sortFor(key), filter: table.filterFor(key) });

    const linkColumns: SmartTableColumn<LinkRow>[] = [
        {
            key: 'updated',
            header: t('productCategoryTrace.colUpdated'),
            ...header('updated'),
            width: 230,
            renderGrid: (row) => <Text>{row.updated_at ? formatDate(row.updated_at) : t('productCategoryTrace.noDate')}</Text>,
            render: (row) => (
                <div style={{ display: 'grid', gap: '0.125rem' }}>
                    <Text style={{ fontWeight: 600 }}>{row.updated_at ? formatDate(row.updated_at) : t('productCategoryTrace.noDate')}</Text>
                    <Text style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)' }}>
                        {row.linked_at
                            ? t('productCategoryTrace.linkedAt', {
                                  date: formatDate(row.linked_at),
                                  source: row.linked_source
                                      ? t(`productCategoryTrace.source.${row.linked_source}`, { defaultValue: row.linked_source })
                                      : t('productCategoryTrace.source.unknown'),
                              }) + (row.linked_by ? ` · ${row.linked_by}` : '')
                            : t('productCategoryTrace.linkedUntracked')}
                    </Text>
                    {row.families_updated_at && (
                        <Text style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)' }}>
                            {t('productCategoryTrace.familiesUpdatedAt', { date: formatDate(row.families_updated_at) })}
                        </Text>
                    )}
                </div>
            ),
        },
        {
            key: 'level',
            header: t('productCategoryTrace.colLevel'),
            ...header('level'),
            width: 140,
            render: (row) => <Tag colorScheme={row.depth >= 2 ? '6' : '10'}>{levelLabel(row.depth)}</Tag>,
        },
        {
            key: 'category',
            header: t('productCategoryTrace.colCategory'),
            ...header('category'),
            required: true,
            render: (row) => <div style={{ fontWeight: row.depth >= 2 ? 600 : 400 }}>{label(row)}</div>,
        },
        {
            key: 'source',
            header: t('productCategoryTrace.colSource'),
            ...header('source'),
            render: (row) =>
                row.stale ? (
                    <Tag design="Critical" wrappingType="Normal">
                        {t('productCategoryTrace.sourceStale')}
                    </Tag>
                ) : row.matched_by ? (
                    <Tag design="Positive" wrappingType="Normal">
                        {t('productCategoryTrace.sourceMatched', { attribute: row.matched_by })}
                    </Tag>
                ) : (
                    <Tag design="Information" wrappingType="Normal">
                        {t('productCategoryTrace.sourceUnderChosen')}
                    </Tag>
                ),
        },
        {
            key: 'families',
            header: t('productCategoryTrace.colFamilies'),
            ...header('families'),
            render: (row) =>
                row.families.length === 0 ? (
                    <Text style={{ color: 'var(--sapContent_LabelColor)' }}>—</Text>
                ) : (
                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.25rem', alignItems: 'center' }}>
                        {row.families.map((f, i) => (
                            <Tag key={f.id} colorScheme={i === 0 ? '6' : '8'}>
                                {`${i + 1}. ${f.name ?? f.code}`}
                            </Tag>
                        ))}
                        {row.depth >= 2 && (
                            <Link onClick={() => router.visit(`/catalog/family-bindings/${row.id}/edit`)}>
                                {t('productCategoryTrace.editBinding')}
                            </Link>
                        )}
                    </div>
                ),
        },
        ...(canEdit
            ? [
                  {
                      key: 'actions',
                      header: tGrid('actionsHeader'),
                      priority: 'always' as const,
                      align: 'right' as const,
                      width: 120,
                      minWidth: 120,
                      resizable: false,
                      render: (row: LinkRow) => <RowActions onDelete={() => setDeleteTarget(row)} />,
                  },
              ]
            : []),
    ];

    const sourceText = (entry: HistoryEntry) => {
        if (entry.source) {
            return t(`productCategoryTrace.source.${entry.source}`, { defaultValue: entry.source });
        }
        return t('productCategoryTrace.source.unknown');
    };

    const actorText = (entry: HistoryEntry) =>
        entry.actor ?? (entry.via_console ? t('productCategoryTrace.actorSystem') : t('productCategoryTrace.actorUnknown'));

    const refList = (refs: Ref[] | undefined) => (refs ?? []).map(label).join(', ');

    const historyItem = (entry: HistoryEntry) => {
        let title: string;
        let icon: string;
        let body: ReactNode = null;

        if (entry.event === 'categories_updated') {
            title = t('productCategoryTrace.eventCategories', { source: sourceText(entry) });
            icon = 'chain-link';
            body = (
                <div style={{ display: 'grid', gap: '0.25rem' }}>
                    {(entry.added?.length ?? 0) > 0 && (
                        <Text>
                            <Tag design="Positive">{t('productCategoryTrace.added')}</Tag> {refList(entry.added)}
                        </Text>
                    )}
                    {(entry.removed?.length ?? 0) > 0 && (
                        <Text>
                            <Tag design="Negative">{t('productCategoryTrace.removed')}</Tag> {refList(entry.removed)}
                        </Text>
                    )}
                    {entry.job && (
                        <Text style={{ color: 'var(--sapContent_LabelColor)' }}>
                            {t('productCategoryTrace.fromImportJob', { id: entry.job.id, config: entry.job.config ?? '—' })}
                        </Text>
                    )}
                    {entry.codes && entry.codes.length > 0 && (
                        <Text style={{ color: 'var(--sapContent_LabelColor)' }}>
                            {t('productCategoryTrace.fromCodes', { codes: entry.codes.join(', ') })}
                        </Text>
                    )}
                </div>
            );
        } else if (entry.event === 'attribute_families_updated') {
            title = t('productCategoryTrace.eventGroupFamilies', { group: entry.group ? label(entry.group) : '' });
            icon = 'edit';
            body = (
                <div style={{ display: 'grid', gap: '0.25rem' }}>
                    <Text>
                        {t('productCategoryTrace.before')}: {refList(entry.families_before) || '—'}
                    </Text>
                    <Text>
                        {t('productCategoryTrace.after')}: {refList(entry.families_after) || '—'}
                    </Text>
                </div>
            );
        } else {
            title = t(entry.event === 'duplicated' ? 'productCategoryTrace.eventDuplicated' : 'productCategoryTrace.eventCreated');
            icon = entry.via_console ? 'upload' : 'add';
            body = entry.via_console ? (
                <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{t('productCategoryTrace.createdViaConsole')}</Text>
            ) : null;
        }

        return (
            <TimelineItem key={entry.id} icon={icon} titleText={title} subtitleText={`${formatDate(entry.at)} · ${actorText(entry)}`}>
                {body}
            </TimelineItem>
        );
    };

    const hasStale = trace?.links.some((l) => l.stale) ?? false;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={tNav('productCategoryTrace')} />
            <ListReportPage
                title={tNav('productCategoryTrace')}
                description={t('productCategoryTrace.intro')}
                actions={
                    <Button icon="nav-back" onClick={() => router.visit(BINDINGS_URL)}>
                        {t('productCategoryTrace.back')}
                    </Button>
                }
                filterBar={
                    <SearchFilterBar
                        search={search}
                        onSearchChange={setSearch}
                        searchPlaceholder={t('productCategoryTrace.searchPlaceholder')}
                        onGo={() => go()}
                        onClear={() => {
                            setSearch('');
                            go('');
                        }}
                    />
                }
            >
                {!sku ? (
                    <EmptyIllustration
                        name="NoData"
                        title={t('productCategoryTrace.emptyTitle')}
                        subtitle={t('productCategoryTrace.emptySubtitle')}
                    />
                ) : !trace ? (
                    <EmptyIllustration name="NoSearchResults" title={t('productCategoryTrace.notFound', { sku })} />
                ) : (
                    <div style={{ display: 'grid', gap: '1rem' }}>
                        <FioriFormGroup
                            title={`${trace.product.sku}${trace.product.name ? ` — ${trace.product.name}` : ''}`}
                            description={t('productCategoryTrace.createdAt', { date: formatDate(trace.product.created_at) })}
                            actions={
                                <Button icon="product" onClick={() => router.visit(`/catalog/products/${trace.product.id}/edit`)}>
                                    {t('productCategoryTrace.openProduct')}
                                </Button>
                            }
                        >
                            <div style={{ display: 'grid', gap: '0.75rem' }}>
                                {trace.group_count > 1 && (
                                    <FioriMessageStrip severity="warning">
                                        {t('productCategoryTrace.multipleGroups', { count: trace.group_count })}
                                    </FioriMessageStrip>
                                )}
                                {hasStale && <FioriMessageStrip severity="warning">{t('productCategoryTrace.staleHint')}</FioriMessageStrip>}
                                {trace.links.length === 0 && (
                                    <FioriMessageStrip severity="information">{t('productCategoryTrace.noLinks')}</FioriMessageStrip>
                                )}

                                <div>
                                    <Text style={{ fontWeight: 600 }}>{t('productCategoryTrace.codesTitle')}</Text>
                                    <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.5rem', marginTop: '0.375rem' }}>
                                        {CODE_ATTRIBUTES.map((attr) => (
                                            <Tag key={attr} design={trace.codes[attr] ? 'Neutral' : 'Set2'}>
                                                {`${attr} = ${trace.codes[attr] ?? '—'}`}
                                            </Tag>
                                        ))}
                                    </div>
                                </div>
                            </div>
                        </FioriFormGroup>

                        <SmartTable
                            tableId="product-category-trace-links"
                            title={t('productCategoryTrace.linksTitle')}
                            count={table.rows.length}
                            header={
                                <Text style={{ display: 'block', padding: '0.75rem 1rem 0', color: 'var(--sapContent_LabelColor)' }}>
                                    {t('productCategoryTrace.linksDescription')}
                                </Text>
                            }
                            columns={linkColumns}
                            rows={table.rows}
                            getRowKey={(row) => row.id}
                            rowHighlight={(row) => (row.stale ? 'Critical' : row.matched_by ? 'Positive' : 'None')}
                            emptyMessage={t('productCategoryTrace.noLinks')}
                            defaultType="responsive"
                            rowHeight={64}
                            fill={false}
                        />

                        <FioriFormGroup title={t('productCategoryTrace.effectiveTitle')} description={t('productCategoryTrace.effectiveDescription')}>
                            {trace.effective_families.length === 0 ? (
                                <Text>{t('productCategoryTrace.noEffective')}</Text>
                            ) : (
                                <ol style={{ margin: 0, paddingInlineStart: '1.5rem', display: 'grid', gap: '0.5rem' }}>
                                    {trace.effective_families.map((f) => (
                                        <li key={f.id}>
                                            <Text style={{ fontWeight: 600 }}>{f.name ?? f.code}</Text>{' '}
                                            <Text style={{ color: 'var(--sapContent_LabelColor)' }}>({f.code})</Text>
                                            <div style={{ display: 'flex', flexWrap: 'wrap', gap: '0.25rem', marginTop: '0.25rem' }}>
                                                {f.from.map((g) => (
                                                    <Tag key={g.id} design={g.stale ? 'Critical' : 'Information'} wrappingType="Normal">
                                                        {t(g.stale ? 'productCategoryTrace.fromStaleGroup' : 'productCategoryTrace.fromGroup', {
                                                            group: label(g),
                                                        })}
                                                    </Tag>
                                                ))}
                                            </div>
                                        </li>
                                    ))}
                                </ol>
                            )}
                        </FioriFormGroup>

                        <FioriFormGroup title={t('productCategoryTrace.historyTitle')} description={t('productCategoryTrace.historyDescription')}>
                            {trace.history.length === 0 ? (
                                <Text>{t('productCategoryTrace.noHistory')}</Text>
                            ) : (
                                <Timeline>{trace.history.map(historyItem)}</Timeline>
                            )}
                            {hasStale && (
                                <FioriMessageStrip severity="information" style={{ marginTop: '0.75rem' }}>
                                    {t('productCategoryTrace.untrackedHint')}
                                </FioriMessageStrip>
                            )}
                        </FioriFormGroup>
                    </div>
                )}
            </ListReportPage>

            <FioriMessageBox
                open={deleteTarget !== null}
                onCancel={() => setDeleteTarget(null)}
                onConfirm={removeLink}
                title={t('productCategoryTrace.deleteTitle')}
                severity="warning"
                destructive
                confirmLabel={tGrid('rowActions.delete')}
                cancelLabel={tGrid('cancel')}
                confirmLoading={deleting}
            >
                {deleteTarget && trace && (
                    <div style={{ display: 'grid', gap: '0.5rem' }}>
                        <Text>{t('productCategoryTrace.deleteIntro', { sku: trace.product.sku })}</Text>
                        <ul style={{ margin: 0, paddingInlineStart: '1.25rem' }}>
                            {trace.links
                                .filter((l) => deleteTarget.removes.includes(l.id))
                                .map((l) => (
                                    <li key={l.id}>
                                        <Text>{`${levelLabel(l.depth)}: ${label(l)}`}</Text>
                                    </li>
                                ))}
                        </ul>
                        {!deleteTarget.stale && (
                            <FioriMessageStrip severity="warning">{t('productCategoryTrace.deleteMatchedWarning')}</FioriMessageStrip>
                        )}
                    </div>
                )}
            </FioriMessageBox>
        </AppLayout>
    );
}
