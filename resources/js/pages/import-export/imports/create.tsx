import { type CategoryNode } from '@/components/category-cascade-select';
import { downloadFile, queueFile } from '@/components/file-export-dialog';
import { FioriFileUploader } from '@/components/fiori-file-uploader';
import { FioriField, FioriFormErrorSummary, FioriMessageStrip, ui5ValueState, valueStateOf } from '@/components/fiori-form';
import ImportPreflight, { type PreflightSchema } from '@/components/import-export/import-preflight';
import WizardSteps, { type WizardStep } from '@/components/import-export/wizard-steps';
import { ImportTips } from '@/components/import-tips';
import { ProductGroupMultiPicker, allLeafIds } from '@/components/product-group-multi-picker';
import { ColumnResizer, useColumnWidths } from '@/components/table-column-resize';
import { useUnsavedChangesGuard } from '@/hooks/use-unsaved-changes-guard';
import AppLayout from '@/layouts/app-layout';
import { xsrfToken } from '@/lib/csrf';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/accept.js';
import '@ui5/webcomponents-icons/dist/building.js';
import '@ui5/webcomponents-icons/dist/checklist-item.js';
import '@ui5/webcomponents-icons/dist/commission-check.js';
import '@ui5/webcomponents-icons/dist/competitor.js';
import '@ui5/webcomponents-icons/dist/currency.js';
import '@ui5/webcomponents-icons/dist/database.js';
import '@ui5/webcomponents-icons/dist/detail-view.js';
import '@ui5/webcomponents-icons/dist/document.js';
import '@ui5/webcomponents-icons/dist/download.js';
import '@ui5/webcomponents-icons/dist/favorite.js';
import '@ui5/webcomponents-icons/dist/folder-blank.js';
import '@ui5/webcomponents-icons/dist/group-2.js';
import '@ui5/webcomponents-icons/dist/list.js';
import '@ui5/webcomponents-icons/dist/measure.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/navigation-right-arrow.js';
import '@ui5/webcomponents-icons/dist/org-chart.js';
import '@ui5/webcomponents-icons/dist/play.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/quality-issue.js';
import '@ui5/webcomponents-icons/dist/save.js';
import '@ui5/webcomponents-icons/dist/slim-arrow-down.js';
import '@ui5/webcomponents-icons/dist/supplier.js';
import '@ui5/webcomponents-icons/dist/tags.js';
import '@ui5/webcomponents-icons/dist/tree.js';
import {
    BusyIndicator,
    Button,
    CheckBox,
    Icon,
    Input,
    Label,
    Menu,
    MenuItem,
    MenuSeparator,
    Option,
    Panel,
    Select,
    Table,
    TableCell,
    TableHeaderCell,
    TableHeaderRow,
    TableRow,
    Tag,
    Text,
    Title,
} from '@ui5/webcomponents-react';
import { FormEvent, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';
import styles from '../import-export.module.css';

interface Props {
    types: string[];
    requiredColumnsByType: Record<string, string[]>;
    columnLabelsByType: Record<string, Record<string, string>>;
    /** "แบบง่าย": the Attribute Family most product groups share ("พื้นฐาน") — its columns, no category to pick */
    basicFamily: { code: string; name: string; attributes: number } | null;
}

type SchemaResponse = PreflightSchema & { sample: { columns: string[]; rows: Record<string, string>[] } };
type ResolvedFamily = { code: string; name: string };
type MissingBasicGroup = { id: number; code: string; name: string };
type CategoryFamiliesResponse = { families: ResolvedFamily[]; basic: { code: string; name: string } | null; missing_basic: MissingBasicGroup[] };
// How a products import picks its columns: "simple" — the basic family every
// product shares, no category to pick; "detailed" — the families bound to the
// product groups picked on the family step. Neither sets the imported
// products' family: that always comes from each row's own category columns.
type ProductMode = 'simple' | 'detailed';

const cx = (...names: Array<string | false | null | undefined>) => names.filter(Boolean).join(' ');

/** UI5 icon per import type (fallback: database). */
const TYPE_ICONS: Record<string, string> = {
    products: 'product',
    categories: 'tree',
    main_categories: 'folder-blank',
    subcategories: 'org-chart',
    product_groups: 'product',
    attributes: 'tags',
    attribute_families: 'group-2',
    attribute_options: 'list',
    brands: 'competitor',
    base_units: 'measure',
    points: 'favorite',
    commission_groups: 'commission-check',
    business_types: 'building',
    vendors: 'supplier',
    currencies: 'currency',
    product_grades: 'quality-issue',
    product_types: 'checklist-item',
};

/** Master types grouped into sections on the type step; anything not listed lands in "other". */
const MASTER_GROUPS: Array<{ key: string; types: string[] }> = [
    { key: 'Categories', types: ['categories', 'main_categories', 'subcategories', 'product_groups'] },
    { key: 'Attributes', types: ['attributes', 'attribute_families', 'attribute_options'] },
];

/**
 * Fiori-style selectable tile (radio semantics): icon avatar, title,
 * description and a check badge when selected. Arrow keys move between the
 * tiles of the same radiogroup.
 */
function TypeTile({
    selected,
    icon,
    title,
    description,
    onSelect,
    large,
}: {
    selected: boolean;
    icon: string;
    title: string;
    description?: string;
    onSelect: () => void;
    large?: boolean;
}) {
    const onKeyDown = (e: React.KeyboardEvent<HTMLDivElement>) => {
        if (e.key === ' ' || e.key === 'Enter') {
            e.preventDefault();
            onSelect();
            return;
        }
        const step = { ArrowRight: 1, ArrowDown: 1, ArrowLeft: -1, ArrowUp: -1 }[e.key];
        if (!step) return;
        e.preventDefault();
        const group = e.currentTarget.closest('[role="radiogroup"]');
        const tiles = group ? Array.from(group.querySelectorAll<HTMLElement>('[role="radio"]')) : [];
        const next = tiles[(tiles.indexOf(e.currentTarget) + step + tiles.length) % tiles.length];
        next?.focus();
        next?.click();
    };

    return (
        <div
            role="radio"
            aria-checked={selected}
            tabIndex={selected ? 0 : -1}
            className={cx(styles.typeTile, large && styles.typeTileLarge, selected && styles.typeTileSelected)}
            onClick={onSelect}
            onKeyDown={onKeyDown}
            title={description}
        >
            <span className={styles.typeTileIcon}>
                <Icon name={icon} />
            </span>
            <span className={styles.typeTileText}>
                <span className={styles.typeTileTitle}>{title}</span>
                {description && <span className={styles.typeTileDescription}>{description}</span>}
            </span>
            {selected && (
                <span className={styles.typeTileCheck} aria-hidden>
                    <Icon name="accept" />
                </span>
            )}
        </div>
    );
}

/** Keeps one tile tabbable when nothing in the group is selected yet. */
function TileGroup({ label, children, kind }: { label: string; children: ReactNode; kind?: 'kind' }) {
    const ref = useRef<HTMLDivElement>(null);
    useEffect(() => {
        const tiles = ref.current?.querySelectorAll<HTMLElement>('[role="radio"]');
        if (tiles && tiles.length && !Array.from(tiles).some((t) => t.tabIndex === 0)) tiles[0].tabIndex = 0;
    });
    return (
        <div ref={ref} role="radiogroup" aria-label={label} className={kind ? styles.kindTileGrid : styles.typeTileGrid}>
            {children}
        </div>
    );
}

/** Label stacked above its control at every width — for the side-by-side category cascade. */
function StackedField({ label, htmlFor, children }: { label: ReactNode; htmlFor: string; children: ReactNode }) {
    return (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem', minWidth: 0 }}>
            <Label for={htmlFor} showColon={false} wrappingType="Normal">
                {label}
            </Label>
            {children}
        </div>
    );
}

/** Step heading + subtitle. */
function StepHeading({ title, subtitle }: { title: ReactNode; subtitle: ReactNode }) {
    return (
        <div>
            <Title level="H4" size="H5" wrappingType="Normal" className={styles.sectionHeading}>
                {title}
            </Title>
            <span className={styles.secondaryText}>{subtitle}</span>
        </div>
    );
}

/** Above this many resolved families the import isn't narrowed by family at all (see the families effect). */
const FAMILY_FILTER_LIMIT = 100;

export default function ImportCreate({ types, requiredColumnsByType, columnLabelsByType, basicFamily }: Props) {
    const { t } = useTranslation('import_export');
    const { t: tCatalog } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { locales } = usePage<SharedData>().props;
    const { widths: sampleWidths, setWidth: setSampleWidth } = useColumnWidths();

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('importExport'), href: '#' },
        { title: t('importsTitle'), href: '/import-export/imports' },
        { title: t('createImport'), href: '/import-export/imports/create' },
    ];

    const { data, setData, post, processing, errors, transform, isDirty, setDefaults } = useForm({
        type: types[0] ?? 'products',
        file_format: 'csv',
        field_separator: ',',
        action: 'create_update',
        validation_strategy: 'skip_errors',
        ai_translate: Boolean(false),
        source_locale: locales.find((l) => l.code === 'th')?.code ?? locales[0]?.code ?? 'th',
        // starts as "simple" (the basic family) for a products import
        family_code: (types[0] ?? 'products') === 'products' ? (basicFamily?.code ?? '') : '',
        // a "simple" products import follows the basic family whenever it runs (BasicImportFamily)
        use_basic_family: (types[0] ?? 'products') === 'products' && basicFamily !== null,
        allowed_errors: 10,
        image_directory_path: '',
        file: null as File | null,
    });
    const skipNavigationGuardRef = useUnsavedChangesGuard(isDirty);

    const typeLabel = (type: string) => {
        const key = 'type' + type.replace(/(^|_)([a-z])/g, (_m, _p, c) => c.toUpperCase());
        const translated = t(key);
        return translated === key ? type : translated;
    };
    // optional one-liner under a type's card (e.g. how categories' 3 levels work)
    const typeDescription = (type: string) => {
        const key = 'type' + type.replace(/(^|_)([a-z])/g, (_m, _p, c) => c.toUpperCase()) + 'Description';
        const translated = t(key);
        return translated === key ? undefined : translated;
    };

    const isProducts = data.type === 'products';

    // "มาสเตอร์" ในที่นี้คือทุก type ที่ไม่ใช่ products (categories/attributes/
    // attribute_families/attribute_options) — ผู้ใช้อยากให้ขั้นตอนแรกถามก่อนว่า
    // จะนำเข้า "ข้อมูลมาสเตอร์" หรือ "ข้อมูลสินค้า" แล้วค่อยให้เลือกมาสเตอร์ตัว
    // ที่ต้องการอีกที (เดิมโชว์ปนกันเป็นลิสต์เดียวหมด) ไม่ได้เปลี่ยน schema/
    // preview ใดๆ เลย แค่จัดกลุ่ม UI ของขั้นตอน "type" ใหม่เท่านั้น
    const masterTypes = types.filter((type) => type !== 'products');
    const masterSections = useMemo(() => {
        const grouped = new Set(MASTER_GROUPS.flatMap((g) => g.types));
        return [
            ...MASTER_GROUPS.map((g) => ({ key: g.key, types: g.types.filter((type) => masterTypes.includes(type)) })),
            { key: 'Other', types: masterTypes.filter((type) => !grouped.has(type)) },
        ].filter((g) => g.types.length > 0);
        // masterTypes is derived from the `types` prop
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [types]);
    const hasProductType = types.includes('products');
    const [importKind, setImportKind] = useState<'master' | 'product'>(isProducts ? 'product' : 'master');
    const [productMode, setProductMode] = useState<ProductMode>(basicFamily ? 'simple' : 'detailed');
    const isDetailed = isProducts && productMode === 'detailed';
    const stepKeys = useMemo(
        () =>
            !isProducts
                ? ['type', 'review', 'upload']
                : isDetailed
                  ? ['type', 'language', 'family', 'review', 'upload']
                  : ['type', 'language', 'review', 'upload'],
        [isProducts, isDetailed],
    );
    const steps: WizardStep[] = stepKeys.map((key) => ({
        key,
        label: t('wizardStep' + key.charAt(0).toUpperCase() + key.slice(1)),
    }));

    const [activeStep, setActiveStep] = useState(0);
    const [furthest, setFurthest] = useState(0);
    const [activeAction, setActiveAction] = useState<'save' | 'run' | null>(null);
    const [schema, setSchema] = useState<SchemaResponse | null>(null);
    const [schemaLoading, setSchemaLoading] = useState(false);

    // Category/Subcategory/Product Group cascade — replaces a flat Attribute
    // Family picker so the user says *what the data is* instead of having to
    // already know which family that maps to; the family/families that
    // narrow the review step's columns are then resolved from the chosen
    // Product Group (a leaf category) via category_attribute_family.
    const [categoryTree, setCategoryTree] = useState<CategoryNode[]>([]);
    const [categoryTreeLoading, setCategoryTreeLoading] = useState(false);
    const [categoryTreeError, setCategoryTreeError] = useState(false);
    // A ref, not state, gates the one-time fetch below — putting
    // categoryTreeLoading *state* in that effect's own dependency array (an
    // earlier version of this code did) made it self-retrigger: setting
    // loading=true reruns the effect, whose cleanup marks the in-flight
    // fetch's closure stale before it resolves, so its `finally` then skips
    // clearing loading — stuck at loading=true forever. A ref sidesteps that
    // because writing to it doesn't cause a re-render.
    const categoryTreeFetchStarted = useRef(false);
    // Ticked Product Groups (leaf categories) — one or many.
    const [groupIds, setGroupIds] = useState<number[]>([]);
    const [resolvedFamilies, setResolvedFamilies] = useState<ResolvedFamily[]>([]);
    const [familiesLoading, setFamiliesLoading] = useState(false);
    // picked groups not bound to the basic family — "แบบละเอียด" can't go on until they are
    const [missingBasic, setMissingBasic] = useState<MissingBasicGroup[]>([]);
    // bumped when the tab regains focus while groups are missing, so binding them in the other tab re-checks
    const [familiesCheck, setFamiliesCheck] = useState(0);
    useEffect(() => {
        if (missingBasic.length === 0) return;
        const recheck = () => setFamiliesCheck((n) => n + 1);
        window.addEventListener('focus', recheck);
        return () => window.removeEventListener('focus', recheck);
    }, [missingBasic.length]);

    const [advancedOpen, setAdvancedOpen] = useState(false);

    const currentKey = stepKeys[Math.min(activeStep, stepKeys.length - 1)];

    // Column schema for the review/upload steps — refetched whenever the type
    // or the chosen family changes so "required fields" and the sample always
    // match the current choices.
    useEffect(() => {
        let active = true;
        const controller = new AbortController();
        const params = new URLSearchParams();
        if (isProducts && data.family_code) params.set('family', data.family_code);
        setSchemaLoading(true);
        fetch(`/import-export/imports/schema/${data.type}?${params.toString()}`, {
            headers: { Accept: 'application/json' },
            signal: controller.signal,
        })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error('schema fetch failed'))))
            .then((json: SchemaResponse) => {
                if (active) setSchema(json);
            })
            .catch(() => {
                if (active) setSchema(null);
            })
            .finally(() => {
                if (active) setSchemaLoading(false);
            });
        return () => {
            active = false;
            controller.abort();
        };
    }, [data.type, data.family_code, isProducts]);

    // Fetched once, lazily — only products need the category cascade.
    // The ref makes it a one-shot fetch, so its result must always land: an
    // earlier version dropped it (and left loading=true, i.e. a permanently
    // disabled Category select) when the effect re-ran mid-request — e.g. the
    // import type flipping, or a dev hot reload. Setting state after unmount is
    // a no-op in React 18+, so there's nothing to guard against here.
    useEffect(() => {
        if (!isDetailed || categoryTreeFetchStarted.current) return;
        categoryTreeFetchStarted.current = true;
        setCategoryTreeLoading(true);
        fetch('/import-export/imports/category-tree', { headers: { Accept: 'application/json' } })
            .then((res) => (res.ok ? res.json() : Promise.reject(new Error(`category-tree fetch failed: ${res.status}`))))
            .then((tree: CategoryNode[]) => {
                setCategoryTree(tree);
                setCategoryTreeError(false);
            })
            .catch((err) => {
                console.error(err);
                setCategoryTreeError(true);
                // let a later visit to this step try again
                categoryTreeFetchStarted.current = false;
            })
            .finally(() => setCategoryTreeLoading(false));
    }, [isDetailed]);

    // Resolves the Attribute Families bound to the ticked Product Groups
    // (leaf categories) — each group can bind more than one, so family_code
    // carries the comma-separated union of all their codes.
    const groupIdsKey = groupIds.join(',');
    useEffect(() => {
        if (groupIds.length === 0) {
            setResolvedFamilies([]);
            setMissingBasic([]);
            // "simple" keeps the basic family (set by the effect below)
            if (productMode === 'detailed') setData('family_code', '');
            return;
        }
        let active = true;
        setFamiliesLoading(true);
        // one request for any number of groups (up to all ~900 of them)
        fetch('/import-export/imports/category-families', {
            method: 'POST',
            headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-XSRF-TOKEN': xsrfToken() },
            body: JSON.stringify({ ids: groupIds }),
        })
            .then((res) => (res.ok ? (res.json() as Promise<CategoryFamiliesResponse>) : null))
            .then((body) => {
                if (!active) return;
                const union = body?.families ?? [];
                setResolvedFamilies(union);
                setMissingBasic(body?.missing_basic ?? []);
                // Past ~100 families the union already covers nearly every
                // attribute, and the comma list (going into the schema/sample
                // URLs) gets too long for a GET — so leave the columns
                // un-narrowed, same as the "all attributes" mode.
                setData('family_code', union.length > FAMILY_FILTER_LIMIT ? '' : union.map((f) => f.code).join(','));
            })
            .finally(() => {
                if (active) setFamiliesLoading(false);
            });
        return () => {
            active = false;
        };
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [groupIdsKey, familiesCheck]);

    // "simple": the basic family's columns; "detailed": the picked groups' (the effect above)
    useEffect(() => {
        const simple = isProducts && productMode === 'simple';
        if (data.use_basic_family !== simple) setData('use_basic_family', simple);
        if (!isProducts) return;
        if (productMode === 'simple') {
            setGroupIds([]);
            setResolvedFamilies([]);
            if (data.family_code !== (basicFamily?.code ?? '')) setData('family_code', basicFamily?.code ?? '');
        } else if (groupIds.length === 0 && data.family_code !== '') {
            setData('family_code', '');
        }
        // runs when the mode (or the import type) changes, not on every keystroke
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [productMode, isProducts]);

    const goNext = () => {
        setActiveStep((step) => {
            const next = Math.min(step + 1, stepKeys.length - 1);
            setFurthest((f) => Math.max(f, next));
            return next;
        });
    };
    const goBack = () => setActiveStep((step) => Math.max(0, step - 1));
    const goToStep = (index: number) => {
        if (index <= furthest) setActiveStep(index);
    };

    const changeType = (type: string) => {
        setData('type', type);
        // Downstream choices no longer apply to the new type.
        setFurthest(0);
        setSchema(null);
        setGroupIds([]);
        setResolvedFamilies([]);
        setData('family_code', type === 'products' && productMode === 'simple' ? (basicFamily?.code ?? '') : '');
    };

    const changeKind = (kind: 'master' | 'product') => {
        setImportKind(kind);
        if (kind === 'product') {
            if (hasProductType) changeType('products');
        } else if (!masterTypes.includes(data.type)) {
            changeType(masterTypes[0] ?? '');
        }
    };

    // "With this group's data" is offered once the products scope is narrowed
    // to a Product Group or to chosen Attribute Families — the file then comes
    // pre-filled with those products' current values (editable, importable back).
    const allGroupsSelected = useMemo(() => {
        const all = allLeafIds(categoryTree);
        return all.length > 0 && groupIds.length === all.length;
    }, [categoryTree, groupIds]);
    // master types: every existing record (small tables — direct download);
    // products: the chosen groups / families (queued, see queueSampleWithData)
    const canSampleWithData = !isDetailed || groupIds.length > 0;
    const sampleWithDataLabel = isProducts ? t('sampleWithGroupData') : t('sampleWithExistingData');
    const [sampleMenuOpen, setSampleMenuOpen] = useState(false);

    const sampleHref = (format: 'csv' | 'xlsx', withData = false) => {
        const params = new URLSearchParams({ format });
        if (isProducts && data.family_code) params.set('family', data.family_code);
        if (withData) params.set('with_data', '1');
        return `/import-export/imports/sample/${data.type}?${params.toString()}`;
    };

    // "With this group's data" is built in the background (a wide scope can
    // be ~all products) — queue it, the server flashes "you'll be notified"
    // and the bell gets the download link when the file is ready.
    const queueSampleWithData = (format: 'csv' | 'xlsx') => {
        // "simple": every product, in the basic family's columns
        const scope = !isDetailed || allGroupsSelected ? { scope: 'all_groups' } : { scope: 'groups', categories: groupIds };
        queueFile('/import-export/imports/sample-data', { format, family: data.family_code, ...scope });
    };

    const requiredCodes = schema?.required ?? requiredColumnsByType[data.type] ?? [];
    const labelFor = (code: string) => schema?.labels[code] ?? columnLabelsByType[data.type]?.[code] ?? code;

    const submitForm = (run: boolean) => {
        setActiveAction(run ? 'run' : 'save');
        if (run) transform((formData) => ({ ...formData, run: true }));
        skipNavigationGuardRef.current = true;
        post('/import-export/imports', {
            onSuccess: () => {
                if (run) setDefaults();
                else router.visit('/import-export/imports', { replace: true });
            },
            onFinish: () => {
                transform((formData) => formData);
                skipNavigationGuardRef.current = false;
                setActiveAction(null);
            },
        });
    };

    const onSubmit = (e: FormEvent) => {
        e.preventDefault();
        if (currentKey === 'upload') submitForm(false);
    };

    const isLastStep = activeStep === stepKeys.length - 1;
    // Block "Next" while the schema is still loading (if the fetch failed
    // outright, let the user proceed and rely on server-side validation when
    // the import runs) — and, on the family step, until the chosen mode has
    // what it needs: a Product Group ("group") or at least one Attribute
    // Family ("family"). "all" deliberately narrows nothing, so it never blocks.
    const nextDisabled =
        (currentKey === 'review' && schemaLoading) ||
        (currentKey === 'family' && isDetailed && (groupIds.length === 0 || familiesLoading || missingBasic.length > 0));

    const changeProductMode = (mode: ProductMode) => {
        if (mode === productMode) return;
        setProductMode(mode);
        setFurthest(0);
        setSchema(null);
    };

    const errorFor = (field: keyof typeof errors) => errors[field];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('createImport')} />
            <form onSubmit={onSubmit} className={styles.page}>
                <div className={styles.header}>
                    <Title level="H3" size="H3" wrappingType="Normal">
                        {t('createImport')}
                    </Title>
                    <Button icon="nav-back" onClick={() => router.visit('/import-export/imports')}>
                        {tCatalog('back')}
                    </Button>
                </div>

                <div className={styles.cardPadded} style={{ marginBottom: '1rem' }}>
                    <WizardSteps steps={steps} active={activeStep} furthest={furthest} onStepClick={goToStep} />
                </div>

                <div className={importKind === 'product' ? styles.withTips : undefined}>
                    <div className={styles.cardPadded}>
                        {currentKey === 'type' && (
                            <div className={styles.stack} style={{ gap: '1.5rem' }}>
                                <div className={styles.stack}>
                                    <StepHeading title={t('wizardTypeKindHeading')} subtitle={t('wizardTypeKindSubtitle')} />
                                    <TileGroup label={t('wizardTypeKindHeading')} kind="kind">
                                        {masterTypes.length > 0 && (
                                            <TypeTile
                                                large
                                                icon="database"
                                                selected={importKind === 'master'}
                                                title={t('importKindMaster')}
                                                description={t('importKindMasterDescription')}
                                                onSelect={() => changeKind('master')}
                                            />
                                        )}
                                        {hasProductType && (
                                            <TypeTile
                                                large
                                                icon="product"
                                                selected={importKind === 'product'}
                                                title={t('importKindProduct')}
                                                description={t('importKindProductDescription')}
                                                onSelect={() => changeKind('product')}
                                            />
                                        )}
                                    </TileGroup>
                                </div>

                                {importKind === 'product' && hasProductType && (
                                    <div className={styles.stack}>
                                        <StepHeading title={t('productModeHeading')} subtitle={t('productModeSubtitle')} />
                                        <TileGroup label={t('productModeHeading')}>
                                            {basicFamily && (
                                                <TypeTile
                                                    icon="document"
                                                    selected={productMode === 'simple'}
                                                    title={t('productModeSimple')}
                                                    description={t('productModeSimpleDescription', {
                                                        family: basicFamily.name,
                                                        count: basicFamily.attributes,
                                                    })}
                                                    onSelect={() => changeProductMode('simple')}
                                                />
                                            )}
                                            <TypeTile
                                                icon="detail-view"
                                                selected={productMode === 'detailed'}
                                                title={t('productModeDetailed')}
                                                description={t('productModeDetailedDescription')}
                                                onSelect={() => changeProductMode('detailed')}
                                            />
                                        </TileGroup>
                                    </div>
                                )}

                                {importKind === 'master' && masterTypes.length > 0 && (
                                    <div className={styles.stack}>
                                        <StepHeading title={t('wizardMasterTypeHeading')} subtitle={t('wizardMasterTypeSubtitle')} />
                                        {masterSections.map((section) => (
                                            <section key={section.key} className={styles.tileSection}>
                                                <Title level="H5" size="H6" wrappingType="Normal" className={styles.tileSectionTitle}>
                                                    {t('masterGroup' + section.key)}
                                                </Title>
                                                <TileGroup label={t('masterGroup' + section.key)}>
                                                    {section.types.map((type) => (
                                                        <TypeTile
                                                            key={type}
                                                            icon={TYPE_ICONS[type] ?? 'database'}
                                                            selected={data.type === type}
                                                            title={typeLabel(type)}
                                                            description={typeDescription(type)}
                                                            onSelect={() => changeType(type)}
                                                        />
                                                    ))}
                                                </TileGroup>
                                            </section>
                                        ))}
                                    </div>
                                )}
                            </div>
                        )}

                        {currentKey === 'language' && (
                            <div className={styles.stack}>
                                <StepHeading title={t('wizardLanguageHeading')} subtitle={t('wizardLanguageSubtitle')} />
                                <FioriField label={t('sourceLocaleLabel')} htmlFor="import-source-locale" hint={t('sourceLocaleHelp')} fullWidth>
                                    <Select
                                        id="import-source-locale"
                                        className={styles.fullWidth}
                                        value={data.source_locale}
                                        onChange={(e) => setData('source_locale', e.detail.selectedOption.value ?? data.source_locale)}
                                    >
                                        {locales.map((l) => (
                                            <Option key={l.code} value={l.code}>
                                                {l.display_name ?? l.code}
                                            </Option>
                                        ))}
                                    </Select>
                                </FioriField>
                            </div>
                        )}

                        {currentKey === 'family' && (
                            <div className={styles.stack}>
                                <StepHeading title={t('wizardFamilyHeading')} subtitle={t('wizardFamilySubtitle')} />

                                {categoryTreeError && <FioriMessageStrip severity="error">{t('categoryTreeLoadError')}</FioriMessageStrip>}

                                <StackedField label={t('categoryStepProductGroupLabel')} htmlFor="import-group">
                                    {categoryTreeLoading ? (
                                        <div className={styles.row} style={{ gap: '0.5rem' }}>
                                            <BusyIndicator active delay={0} size="S" />
                                            <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{t('previewLoading')}</Text>
                                        </div>
                                    ) : (
                                        <ProductGroupMultiPicker
                                            tree={categoryTree}
                                            value={groupIds}
                                            onChange={setGroupIds}
                                            title={t('selectProductGroupDialogTitle')}
                                            placeholder={t('selectProductGroupPlaceholder')}
                                        />
                                    )}
                                </StackedField>

                                <div>
                                    <span className={styles.subHeading} style={{ marginBottom: '0.25rem' }}>
                                        {t('resolvedFamiliesLabel')}
                                    </span>
                                    {familiesLoading ? (
                                        <div className={styles.row} style={{ gap: '0.5rem' }}>
                                            <BusyIndicator active delay={0} size="S" />
                                            <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{t('previewLoading')}</Text>
                                        </div>
                                    ) : groupIds.length === 0 ? (
                                        <div className={styles.warningText}>{t('selectProductGroupFirst')}</div>
                                    ) : resolvedFamilies.length === 0 ? (
                                        <div className={styles.mutedItalic}>{t('noFamilyBoundToProductGroup')}</div>
                                    ) : (
                                        <div className={styles.row}>
                                            {resolvedFamilies.slice(0, 20).map((f) => (
                                                <Tag key={f.code} design="Information" hideStateIcon>
                                                    {`${f.name} (${f.code})`}
                                                </Tag>
                                            ))}
                                            {resolvedFamilies.length > 20 && (
                                                <Text style={{ color: 'var(--sapContent_LabelColor)' }}>+{resolvedFamilies.length - 20}</Text>
                                            )}
                                        </div>
                                    )}
                                    <span className={styles.hint}>{t('wizardFamilyHelp')}</span>
                                </div>

                                {!familiesLoading && missingBasic.length > 0 && (
                                    <FioriMessageStrip severity="error">
                                        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                                            <span>{t('missingBasicFamily', { name: basicFamily?.name ?? '', count: missingBasic.length })}</span>
                                            <ul style={{ margin: 0, paddingLeft: '1.25rem' }}>
                                                {missingBasic.slice(0, 20).map((g) => (
                                                    <li key={g.id}>
                                                        {`${g.name} (${g.code}) — `}
                                                        <a href={`/catalog/family-bindings/${g.id}/edit`} target="_blank" rel="noreferrer">
                                                            {t('missingBasicFamilyBind')}
                                                        </a>
                                                    </li>
                                                ))}
                                            </ul>
                                            {missingBasic.length > 20 && <span>+{missingBasic.length - 20}</span>}
                                            <span>{t('missingBasicFamilyAfter')}</span>
                                        </div>
                                    </FioriMessageStrip>
                                )}
                            </div>
                        )}

                        {currentKey === 'review' && (
                            <div className={styles.stack} style={{ gap: '1.25rem' }}>
                                <StepHeading title={t('wizardReviewHeading')} subtitle={t('wizardReviewSubtitle')} />

                                {schemaLoading && !schema ? (
                                    <div className={styles.row} style={{ gap: '0.5rem' }}>
                                        <BusyIndicator active delay={0} size="S" />
                                        <Text style={{ color: 'var(--sapContent_LabelColor)' }}>{t('previewLoading')}</Text>
                                    </div>
                                ) : (
                                    <>
                                        <div>
                                            <span className={styles.subHeading}>{t('wizardRequiredAttributes')}</span>
                                            {requiredCodes.length === 0 ? (
                                                <span className={styles.secondaryText}>{t('wizardNoRequired')}</span>
                                            ) : (
                                                <div className={styles.row}>
                                                    {requiredCodes.map((code) => (
                                                        <Tag key={code} design="Information" hideStateIcon>
                                                            {labelFor(code)}
                                                        </Tag>
                                                    ))}
                                                </div>
                                            )}
                                        </div>

                                        {schema && schema.columns.length > 0 && (
                                            <div>
                                                <span className={styles.subHeading}>{t('wizardAllColumns')}</span>
                                                <div className={styles.row}>
                                                    {schema.columns.map((code) => (
                                                        <Tag
                                                            key={code}
                                                            design={requiredCodes.includes(code) ? 'Information' : 'Neutral'}
                                                            hideStateIcon
                                                        >
                                                            {labelFor(code)}
                                                        </Tag>
                                                    ))}
                                                </div>
                                            </div>
                                        )}

                                        {schema && schema.sample.columns.length > 0 && (
                                            <div>
                                                <span className={styles.subHeading}>{t('filePreview')}</span>
                                                {/* overflowMode Scroll (not Popin) — a file can have dozens of columns; scroll sideways like a spreadsheet */}
                                                <Table
                                                    className={styles.sampleTable}
                                                    overflowMode="Scroll"
                                                    headerRow={
                                                        <TableHeaderRow>
                                                            {schema.sample.columns.map((col) => (
                                                                <TableHeaderCell key={col} minWidth="8rem" width={sampleWidths[col]}>
                                                                    {col}
                                                                    <ColumnResizer onResize={(width, done) => setSampleWidth(col, width, done)} />
                                                                </TableHeaderCell>
                                                            ))}
                                                        </TableHeaderRow>
                                                    }
                                                >
                                                    {schema.sample.rows.slice(0, 5).map((row, i) => (
                                                        <TableRow key={i} rowKey={String(i)}>
                                                            {schema.sample.columns.map((col) => (
                                                                <TableCell key={col}>{row[col] ?? ''}</TableCell>
                                                            ))}
                                                        </TableRow>
                                                    ))}
                                                </Table>
                                            </div>
                                        )}

                                        <div className={styles.actions}>
                                            <Button
                                                id="import-create-sample-menu-opener"
                                                icon="download"
                                                endIcon="slim-arrow-down"
                                                onClick={() => setSampleMenuOpen((open) => !open)}
                                            >
                                                {t('downloadSample')}
                                            </Button>
                                            <Menu
                                                opener="import-create-sample-menu-opener"
                                                open={sampleMenuOpen}
                                                onClose={() => setSampleMenuOpen(false)}
                                                onItemClick={(e) => {
                                                    const item = e.detail.item as HTMLElement;
                                                    const format = item.dataset.format === 'xlsx' ? 'xlsx' : 'csv';
                                                    setSampleMenuOpen(false);
                                                    if (item.dataset.withData !== '1') downloadFile(sampleHref(format));
                                                    else if (isProducts) queueSampleWithData(format);
                                                    else downloadFile(sampleHref(format, true));
                                                }}
                                            >
                                                {canSampleWithData && (
                                                    <>
                                                        <MenuItem
                                                            icon="download"
                                                            text={`${sampleWithDataLabel} · CSV`}
                                                            data-format="csv"
                                                            data-with-data="1"
                                                        />
                                                        <MenuItem
                                                            icon="download"
                                                            text={`${sampleWithDataLabel} · XLSX`}
                                                            data-format="xlsx"
                                                            data-with-data="1"
                                                        />
                                                        <MenuSeparator />
                                                    </>
                                                )}
                                                <MenuItem text={`${t('sampleBlank')} · CSV`} data-format="csv" />
                                                <MenuItem text={`${t('sampleBlank')} · XLSX`} data-format="xlsx" />
                                            </Menu>
                                        </div>
                                    </>
                                )}
                            </div>
                        )}

                        {currentKey === 'upload' && (
                            <div className={styles.stack} style={{ gap: '1.25rem' }}>
                                <StepHeading title={t('wizardUploadHeading')} subtitle={t('wizardUploadSubtitle')} />

                                <FioriFileUploader
                                    files={data.file ? [data.file] : []}
                                    onFilesChange={(files) => {
                                        const next = files[0] ?? null;
                                        setData('file', next);
                                        if (next) {
                                            const ext = next.name.toLowerCase().split('.').pop();
                                            setData('file_format', ext === 'xlsx' ? 'xlsx' : ext === 'xls' ? 'xls' : 'csv');
                                        }
                                    }}
                                    placeholder={t('chooseFile')}
                                    accept=".csv,.xls,.xlsx"
                                    error={errors.file}
                                />

                                <ImportPreflight
                                    file={data.file}
                                    fileFormat={data.file_format}
                                    fieldSeparator={data.field_separator}
                                    schema={schema}
                                />

                                <Panel
                                    headerText={t('wizardAdvancedOptions')}
                                    collapsed={!advancedOpen}
                                    onToggle={() => setAdvancedOpen((open) => !open)}
                                    style={{
                                        border: '1px solid var(--sapGroup_ContentBorderColor)',
                                        borderRadius: 'var(--sapElement_BorderCornerRadius)',
                                        overflow: 'hidden',
                                    }}
                                >
                                    <div className={styles.stack} style={{ gap: '0.875rem', padding: '0.5rem 0' }}>
                                        <FioriField label={t('action')} htmlFor="import-action">
                                            <Select
                                                id="import-action"
                                                className={styles.fullWidth}
                                                value={data.action}
                                                onChange={(e) => setData('action', e.detail.selectedOption.value ?? data.action)}
                                            >
                                                <Option value="create_update">{t('actionCreateUpdate')}</Option>
                                                <Option value="delete">{t('actionDelete')}</Option>
                                            </Select>
                                        </FioriField>

                                        <FioriField label={t('validationStrategy')} htmlFor="import-validation">
                                            <Select
                                                id="import-validation"
                                                className={styles.fullWidth}
                                                value={data.validation_strategy}
                                                onChange={(e) =>
                                                    setData('validation_strategy', e.detail.selectedOption.value ?? data.validation_strategy)
                                                }
                                            >
                                                <Option value="skip_errors">{t('validationStrategySkip')}</Option>
                                                <Option value="stop_on_errors">{t('validationStrategyStop')}</Option>
                                            </Select>
                                        </FioriField>

                                        {isProducts && (
                                            <FioriField label={t('aiTranslate')} htmlFor="import-ai-translate" hint={t('aiTranslateHelp')}>
                                                <CheckBox
                                                    id="import-ai-translate"
                                                    accessibleName={t('aiTranslate')}
                                                    checked={data.ai_translate}
                                                    onChange={(e) => setData('ai_translate', e.target.checked)}
                                                />
                                            </FioriField>
                                        )}

                                        <FioriField
                                            label={t('allowedErrors')}
                                            htmlFor="import-allowed-errors"
                                            valueState={valueStateOf(errorFor('allowed_errors'))}
                                            message={errorFor('allowed_errors')}
                                        >
                                            <Input
                                                id="import-allowed-errors"
                                                type="Number"
                                                className={styles.fullWidth}
                                                value={String(data.allowed_errors)}
                                                valueState={ui5ValueState(valueStateOf(errorFor('allowed_errors')))}
                                                onInput={(e) => setData('allowed_errors', Number(e.target.value))}
                                            />
                                        </FioriField>

                                        <FioriField label={t('fileFormat')} htmlFor="import-format">
                                            <Select
                                                id="import-format"
                                                className={styles.fullWidth}
                                                value={data.file_format}
                                                onChange={(e) => setData('file_format', e.detail.selectedOption.value ?? data.file_format)}
                                            >
                                                <Option value="csv">CSV</Option>
                                                <Option value="xls">XLS</Option>
                                                <Option value="xlsx">XLSX</Option>
                                            </Select>
                                        </FioriField>

                                        <FioriField
                                            label={t('fieldSeparator')}
                                            htmlFor="import-field-separator"
                                            valueState={valueStateOf(errorFor('field_separator'))}
                                            message={errorFor('field_separator')}
                                        >
                                            <Input
                                                id="import-field-separator"
                                                className={styles.fullWidth}
                                                value={data.field_separator}
                                                valueState={ui5ValueState(valueStateOf(errorFor('field_separator')))}
                                                onInput={(e) => setData('field_separator', e.target.value)}
                                            />
                                        </FioriField>

                                        {isProducts && (
                                            <FioriField
                                                label={t('imageDirectoryPath')}
                                                htmlFor="import-image-dir"
                                                valueState={valueStateOf(errorFor('image_directory_path'))}
                                                message={errorFor('image_directory_path')}
                                            >
                                                <Input
                                                    id="import-image-dir"
                                                    className={styles.fullWidth}
                                                    value={data.image_directory_path}
                                                    valueState={ui5ValueState(valueStateOf(errorFor('image_directory_path')))}
                                                    onInput={(e) => setData('image_directory_path', e.target.value)}
                                                />
                                            </FioriField>
                                        )}
                                    </div>
                                </Panel>
                            </div>
                        )}

                        <FioriFormErrorSummary errors={errors} message={tCatalog('correctHighlightedFields')} style={{ marginTop: '1rem' }} />

                        <div className={styles.footerNav}>
                            <Button icon="nav-back" onClick={goBack} disabled={activeStep === 0}>
                                {tCatalog('back')}
                            </Button>

                            {isLastStep ? (
                                <div className={styles.actions}>
                                    <Button
                                        icon="save"
                                        disabled={processing || !data.file}
                                        loading={activeAction === 'save'}
                                        loadingDelay={0}
                                        onClick={() => submitForm(false)}
                                    >
                                        {activeAction === 'save' ? tCatalog('saving') : tCatalog('save')}
                                    </Button>
                                    <Button
                                        design="Emphasized"
                                        icon="play"
                                        disabled={processing || !data.file}
                                        loading={activeAction === 'run'}
                                        loadingDelay={0}
                                        onClick={() => submitForm(true)}
                                    >
                                        {t('importNow')}
                                    </Button>
                                </div>
                            ) : (
                                <Button design="Emphasized" endIcon="navigation-right-arrow" onClick={goNext} disabled={nextDisabled}>
                                    {t('wizardNext')}
                                </Button>
                            )}
                        </div>
                    </div>
                    {importKind === 'product' && <ImportTips className={styles.tips} />}
                </div>
            </form>
        </AppLayout>
    );
}
