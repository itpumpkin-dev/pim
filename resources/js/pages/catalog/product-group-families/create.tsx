import { AnalyticalTableNoData } from '@/components/empty-illustration';
import AppLayout from '@/layouts/app-layout';
import { type BreadcrumbItem } from '@/types';
import { Head, useForm } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/search.js';
import {
    AnalyticalTable,
    Button,
    CheckBox,
    ComboBox,
    ComboBoxItemCustom,
    Icon,
    Input,
    Tag,
    Title,
    Toolbar,
    ToolbarSeparator,
    ToolbarSpacer,
    type AnalyticalTableCellInstance,
    type AnalyticalTableColumnDefinition,
    type AnalyticalTablePropTypes,
} from '@ui5/webcomponents-react';
import { useCallback, useEffect, useMemo, useRef, useState, type FormEvent } from 'react';
import { useTranslation } from 'react-i18next';

import { FioriField, FioriFormGroup, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import { TwoLineListItem } from '@/components/two-line-list-item';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';

import { MasterFormPage } from '../master-crud';
import styles from './create.module.css';

interface FamilyRef {
    id: number;
    code: string;
    name: string | null;
}

interface GroupRow {
    id: number;
    code: string;
    name: string;
    subcategory_name: string | null;
    category_name: string | null;
    /** families already generated for this group */
    generated_families: FamilyRef[];
}

interface GroupPage {
    data: GroupRow[];
    current_page: number;
    last_page: number;
    total: number;
}

interface Props {
    templateFamilies: FamilyRef[];
}

const LIST_URL = '/catalog/product-group-families';
const PICKER_URL = '/catalog/attributeFamilies/product-groups-for-bulk-generate';
const PER_PAGE = 50;
const DEFAULT_PATTERN = 'สเปค-{name}';

const groupPath = (g: GroupRow) => [g.category_name, g.subcategory_name].filter(Boolean).join(' › ') || '—';
const familyLabel = (f: FamilyRef) => (f.name && f.name !== f.code ? `${f.name} (${f.code})` : f.code);

/**
 * "สร้างตระกูลแอตทริบิวต์ตามกลุ่มสินค้า" — one attribute family per chosen product group, named from a
 * pattern ("{name}" = the group's name), optionally starting from another family's groups / attributes.
 * Posts to AttributeFamilyController::bulkGenerate, which lands back on the list.
 */
export default function ProductGroupFamilyCreate({ templateFamilies }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog'), href: '#' },
        { title: t('productGroupFamilies.title'), href: LIST_URL },
        { title: t('generateFromProductGroupsDialogTitle'), href: `${LIST_URL}/create` },
    ];

    const { data, setData, post, processing, errors, setError, clearErrors, isDirty } = useForm({
        name_pattern: DEFAULT_PATTERN,
        template_family_id: null as number | null,
        category_ids: [] as number[],
    });
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    // the product group picker — sap.ui.table + MultiSelectionPlugin: a grid table that loads the next
    // page as it scrolls (server-side search), a selection column with a header selector, and a
    // selection kept across searches (the chosen ids live in the form, not in the table)
    const [search, setSearch] = useState('');
    const [withoutGenerated, setWithoutGenerated] = useState(false);
    const [rows, setRows] = useState<GroupRow[]>([]);
    const [total, setTotal] = useState(0);
    const [lastPage, setLastPage] = useState(1);
    const [loadedPage, setLoadedPage] = useState(0);
    const [loading, setLoading] = useState(false);
    const [selectingAll, setSelectingAll] = useState(false);
    // names of the chosen groups seen so far — for the preview, which can't fetch every page
    const [knownNames, setKnownNames] = useState<Record<number, string>>({});
    const requestRef = useRef<AbortController | null>(null);

    const query = useCallback(
        (extra: Record<string, string>) => {
            const params = new URLSearchParams(extra);
            if (search.trim()) params.set('search', search.trim());
            if (withoutGenerated) params.set('without_generated', '1');
            return params;
        },
        [search, withoutGenerated],
    );

    const loadPage = useCallback(
        (page: number) => {
            requestRef.current?.abort();
            const controller = new AbortController();
            requestRef.current = controller;
            setLoading(true);
            fetch(`${PICKER_URL}?${query({ page: String(page), per_page: String(PER_PAGE) })}`, {
                headers: { Accept: 'application/json' },
                signal: controller.signal,
            })
                .then((res) => res.json())
                .then((json: GroupPage) => {
                    // page 1 = a new search: start over; later pages append (infinite scroll)
                    setRows((prev) => (page === 1 ? json.data : [...prev, ...json.data.filter((g) => !prev.some((p) => p.id === g.id))]));
                    setTotal(json.total);
                    setLastPage(json.last_page);
                    setLoadedPage(page);
                    setKnownNames((prev) => ({ ...prev, ...Object.fromEntries(json.data.map((g) => [g.id, g.name])) }));
                })
                .catch((err) => {
                    if (err.name !== 'AbortError') setRows((prev) => (page === 1 ? [] : prev));
                })
                .finally(() => {
                    if (requestRef.current === controller) setLoading(false);
                });
        },
        [query],
    );

    // a new search / filter: back to the first page (debounced while typing)
    useEffect(() => {
        const timer = window.setTimeout(() => loadPage(1), 250);
        return () => window.clearTimeout(timer);
    }, [loadPage]);
    useEffect(() => () => requestRef.current?.abort(), []);

    const loadMore = () => {
        if (!loading && loadedPage < lastPage) loadPage(loadedPage + 1);
    };

    const setSelected = (ids: number[]) => {
        setData('category_ids', ids);
        if (ids.length > 0) clearErrors('category_ids');
    };

    // the table's selection = the chosen ids it has rows for (a memoized map, as AnalyticalTable wants)
    const selectedRowIds = useMemo(() => Object.fromEntries(data.category_ids.map((id) => [String(id), true])), [data.category_ids]);

    const onRowSelect: AnalyticalTablePropTypes['onRowSelect'] = (e) => {
        const { row, isSelected, allRowsSelected } = e.detail;
        if (row) {
            const id = (row.original as GroupRow).id;
            setSelected(isSelected ? [...new Set([...data.category_ids, id])] : data.category_ids.filter((x) => x !== id));
            return;
        }
        // the header selector: every loaded row on / off — choices outside them stay as they are
        const loadedIds = rows.map((g) => g.id);
        setSelected(allRowsSelected ? [...new Set([...data.category_ids, ...loadedIds])] : data.category_ids.filter((x) => !loadedIds.includes(x)));
    };

    // every group matching the current search, on every page — added to what is already chosen
    const selectAllMatching = () => {
        if (selectingAll) return;
        setSelectingAll(true);
        fetch(`${PICKER_URL}/ids?${query({})}`, { headers: { Accept: 'application/json' } })
            .then((res) => res.json())
            .then((json: { ids: number[] }) => setSelected([...new Set([...data.category_ids, ...json.ids])]))
            .finally(() => setSelectingAll(false));
    };

    const columns = useMemo<AnalyticalTableColumnDefinition[]>(
        () => [
            {
                id: 'group',
                Header: t('familyBindings.productGroup'),
                accessor: 'name',
                minWidth: 200,
                Cell: ({ row }: AnalyticalTableCellInstance) => (
                    <div className={styles.groupCell} data-column-id-cell-text>
                        <span className={styles.groupName}>{(row.original as GroupRow).name}</span>
                        <span className={styles.muted}>{(row.original as GroupRow).code}</span>
                    </div>
                ),
            },
            {
                id: 'path',
                Header: `${t('category')} › ${t('subcategory')}`,
                accessor: (original: Record<string, unknown>) => groupPath(original as unknown as GroupRow),
                minWidth: 200,
            },
            {
                id: 'generated',
                Header: t('productGroupFamilies.generatedFamilies'),
                accessor: (original: Record<string, unknown>) =>
                    (original as unknown as GroupRow).generated_families.map((f) => f.name || f.code).join(', '),
                minWidth: 200,
                Cell: ({ row }: AnalyticalTableCellInstance) =>
                    (row.original as GroupRow).generated_families.length === 0 ? (
                        <span className={styles.muted}>—</span>
                    ) : (
                        <div className={styles.chips} data-column-id-cell-text>
                            {(row.original as GroupRow).generated_families.map((f) => (
                                <Tag key={f.id} design="Critical" hideStateIcon title={familyLabel(f)}>
                                    {f.name || f.code}
                                </Tag>
                            ))}
                        </div>
                    ),
            },
        ],
        [t],
    );
    const reactTableOptions = useMemo(() => ({ getRowId: (g: GroupRow) => String(g.id), autoResetSelectedRows: false }), []);
    const patternError = errors.name_pattern;
    const previewNames = data.category_ids
        .map((id) => knownNames[id])
        .filter(Boolean)
        .slice(0, 5)
        .map((name) => data.name_pattern.replace('{name}', name));

    const submit = (event: FormEvent) => {
        event.preventDefault();
        // Enter in the group search submits the form (UI5 Input) — that's a search, not "create"
        if (document.activeElement?.id === 'pgf-group-search') return;
        let invalid = false;
        if (!data.name_pattern.includes('{name}')) {
            setError('name_pattern', t('namePatternHelp'));
            invalid = true;
        }
        if (data.category_ids.length === 0) {
            setError('category_ids', t('productGroupFamilies.groupsRequired'));
            invalid = true;
        }
        if (invalid) return;
        skipNavigationGuardRef.current = true;
        post('/catalog/attributeFamilies/bulk-generate', {
            onError: () => {
                skipNavigationGuardRef.current = false;
            },
        });
    };

    const selectedTemplate = templateFamilies.find((f) => f.id === data.template_family_id) ?? null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('generateFromProductGroupsDialogTitle')} />
            <MasterFormPage
                title={t('generateFromProductGroupsDialogTitle')}
                backHref={LIST_URL}
                processing={processing}
                onSubmit={submit}
                errors={errors}
                maxWidth={1080}
                hideSave
                actions={
                    <Button type="Submit" design="Emphasized" icon="add" disabled={processing} loading={processing} loadingDelay={0}>
                        {t('productGroupFamilies.submit', { count: data.category_ids.length })}
                    </Button>
                }
            >
                <FioriFormGroup title={t('productGroupFamilies.stepSettings')} description={t('generateFromProductGroupsHelp')}>
                    <FioriField
                        label={t('namePatternLabel')}
                        htmlFor="pgf-name-pattern"
                        required
                        valueState={valueStateOf(patternError)}
                        message={patternError}
                        hint={t('namePatternHelp')}
                        fieldMaxWidth={480}
                    >
                        <Input
                            id="pgf-name-pattern"
                            style={{ width: '100%' }}
                            value={data.name_pattern}
                            valueState={ui5ValueState(valueStateOf(patternError))}
                            onInput={(e) => {
                                setData('name_pattern', e.target.value);
                                if (e.target.value.includes('{name}')) clearErrors('name_pattern');
                            }}
                        />
                    </FioriField>
                    <FioriField
                        label={t('startFromTemplateLabel')}
                        fieldMaxWidth={480}
                        hint={selectedTemplate ? undefined : t('startFromTemplateEmpty')}
                    >
                        <ComboBox
                            style={{ width: '100%' }}
                            filter="Contains"
                            showClearIcon
                            placeholder={t('startFromTemplateEmpty')}
                            selectedValue={selectedTemplate ? String(selectedTemplate.id) : undefined}
                            value={selectedTemplate ? familyLabel(selectedTemplate) : ''}
                            onInput={(e) => {
                                if ((e.target.value ?? '') === '' && data.template_family_id !== null) setData('template_family_id', null);
                            }}
                            onSelectionChange={(e) => {
                                const id = e.detail.item?.value;
                                setData('template_family_id', id ? Number(id) : null);
                            }}
                        >
                            {templateFamilies.map((f) => (
                                <ComboBoxItemCustom key={f.id} value={String(f.id)} text={familyLabel(f)}>
                                    <TwoLineListItem title={f.name || f.code} description={f.name && f.name !== f.code ? f.code : null} />
                                </ComboBoxItemCustom>
                            ))}
                        </ComboBox>
                    </FioriField>
                </FioriFormGroup>

                <FioriFormGroup title={t('productGroupFamilies.preview')}>
                    <FioriField label="">
                        <div className={styles.chips}>
                            {previewNames.length === 0 ? (
                                <span className={styles.muted}>{t('productGroupFamilies.previewEmpty')}</span>
                            ) : (
                                previewNames.map((name, index) => (
                                    <Tag key={`${name}-${index}`} design="Information" hideStateIcon>
                                        {name}
                                    </Tag>
                                ))
                            )}
                            {data.category_ids.length > previewNames.length && previewNames.length > 0 && (
                                <Tag design="Neutral" hideStateIcon>{`+${data.category_ids.length - previewNames.length}`}</Tag>
                            )}
                        </div>
                    </FioriField>
                </FioriFormGroup>

                <FioriFormGroup
                    wide
                    title={t('productGroupFamilies.stepGroups')}
                    description={t('productGroupFamilies.stepGroupsHelp')}
                    actions={
                        data.category_ids.length > 0 && (
                            <Tag design="Information" hideStateIcon>
                                {t('selectedGroupsCount', { count: data.category_ids.length })}
                            </Tag>
                        )
                    }
                >
                    {errors.category_ids && <span className={styles.error}>{errors.category_ids}</span>}
                    <AnalyticalTable
                        className={styles.table}
                        columns={columns}
                        data={rows}
                        loading={loading}
                        loadingDelay={300}
                        noDataText={t('noProductGroupsFound')}
                        NoDataComponent={loading ? undefined : AnalyticalTableNoData}
                        rowHeight={48}
                        visibleRows={12}
                        minRows={12}
                        visibleRowCountMode="Fixed"
                        scaleWidthMode="Smart"
                        selectionMode="Multiple"
                        selectionBehavior="Row"
                        selectedRowIds={selectedRowIds}
                        onRowSelect={onRowSelect}
                        reactTableOptions={reactTableOptions}
                        infiniteScroll
                        infiniteScrollThreshold={10}
                        onLoadMore={loadMore}
                        header={
                            <Toolbar design="Transparent" className={styles.toolbar}>
                                <Title level="H6" size="H6">
                                    {t('productGroupFamilies.groupsTitle', { count: total })}
                                </Title>
                                <ToolbarSpacer />
                                <Input
                                    id="pgf-group-search"
                                    className={styles.search}
                                    value={search}
                                    onInput={(e) => setSearch(e.target.value)}
                                    placeholder={t('search')}
                                    icon={<Icon name="search" />}
                                />
                                <CheckBox
                                    text={t('productGroupFamilies.hideGenerated')}
                                    checked={withoutGenerated}
                                    onChange={(e) => setWithoutGenerated(e.target.checked)}
                                />
                                <ToolbarSeparator />
                                <Button
                                    design="Transparent"
                                    onClick={selectAllMatching}
                                    loading={selectingAll}
                                    disabled={selectingAll || total === 0}
                                >
                                    {t('selectAllMatching', { count: total })}
                                </Button>
                                <Button design="Transparent" disabled={data.category_ids.length === 0} onClick={() => setSelected([])}>
                                    {t('clearSelection')}
                                </Button>
                            </Toolbar>
                        }
                    />
                    <span className={styles.muted}>{t('productGroupFamilies.loadedOf', { loaded: rows.length, total })}</span>
                </FioriFormGroup>
            </MasterFormPage>
        </AppLayout>
    );
}
