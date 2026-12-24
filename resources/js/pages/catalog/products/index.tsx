import AppLink from '@/components/app-link';
import { NewProductSkuField, useSkuAvailability } from '@/components/catalog/new-product-sku-field';
import { type CategoryNode } from '@/components/category-cascade-select';
import { queueFile } from '@/components/file-export-dialog';
import { FioriField } from '@/components/fiori-form';
import { FioriMessageBox } from '@/components/fiori-message-box';
import { type FioriColumnPriority } from '@/components/fiori-responsive-table';
import { FLOATING_STRIP_STYLE } from '@/components/flash-toast';
import { ClickableThumbnail, ImagePreviewProvider } from '@/components/image-preview';
import { ListPager } from '@/components/list-report/list-pager';
import { ListReportPage } from '@/components/list-report/list-report-page';
import { SearchFilterBar } from '@/components/list-report/search-filter-bar';
import { SmartTable, type SmartTableColumn, type SmartTableColumnFilter } from '@/components/list-report/smart-table';
import { ManageColumnsDialog, type ManageColumnOption } from '@/components/manage-columns-dialog';
import { ProductFilterDrawer, type AttributeFilterRow, type ProductFamilyOption, type ProductFilters } from '@/components/product-filter-drawer';
import { allLeafIds, ProductGroupMultiPicker } from '@/components/product-group-multi-picker';
import AppLayout from '@/layouts/app-layout';
import { FioriStatus, percentToneFiori } from '@/lib/fiori-style';
import { isProductStatus, PRODUCT_STATUS_LABEL_KEYS, PRODUCT_STATUS_TONES, PRODUCT_STATUSES } from '@/lib/product-status';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/arrow-bottom.js';
import '@ui5/webcomponents-icons/dist/copy.js';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/delete.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/filter.js';
import '@ui5/webcomponents-icons/dist/inspection.js';
import '@ui5/webcomponents-icons/dist/product.js';
import {
    Bar,
    Button,
    Dialog,
    FilterGroupItem,
    Icon,
    Input,
    MessageStrip,
    Option,
    RadioButton,
    Select,
    Title,
    Link as Ui5Link,
} from '@ui5/webcomponents-react';
import { useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './index.module.css';

interface GridColumn {
    label: string;
    type: string;
    sortable?: boolean;
    filterable?: boolean;
}
interface GridAction {
    icon: string;
    label: string;
}
interface GridConfig {
    columns: Record<string, GridColumn>;
    actions?: Record<string, GridAction>;
    default_sort?: { field: string; dir?: 'asc' | 'desc' };
}
interface ProductRow {
    id: number;
    sku: string;
    type: string;
    enabled: boolean;
    status?: string | null;
    parent_id?: number | null;
    parent_sku?: string | null;
    created_at?: string | null;
    updated_at?: string | null;
    family_code?: string;
    family?: { id: number; code: string };
    name?: string | null;
    image_url?: string | null;
    completeness?: number | null;
    translation_completeness?: number | null;
    /** ผู้ใช้ของ audit log รายการล่าสุด (ProductController::index()) */
    updated_by_name?: string | null;
    attribute_values?: Record<string, unknown>;
    sales_channels?: { total: number; platforms: Record<string, number> };
    published_shop_ids?: number[];
    [key: string]: unknown;
}
interface GridData {
    data: ProductRow[];
    total: number;
    current_page?: number;
    last_page?: number;
    per_page?: number;
}
interface AttributeMeta {
    id: number;
    code: string;
    label: string;
    type: string;
    is_filterable?: boolean;
}
interface SalesChannelGroup {
    platform: string;
    shops: { id: number; name: string }[];
}

interface Props {
    gridConfig: GridConfig;
    gridData: GridData;
    filters: {
        search?: string;
        sort?: string;
        dir?: string;
        filters?: ProductFilters;
        attribute_filters?: AttributeFilterRow[];
        category_id?: string | number;
        category_name?: string;
        /** the column header filters that apply (f[key]=value; PHP sends [] when none) */
        f?: Record<string, string> | unknown[];
    };
    attributes: AttributeMeta[];
    families: ProductFamilyOption[];
    salesChannels: SalesChannelGroup[];
}

// v2: เปลี่ยนชุดคอลัมน์ตั้งต้น — bump key ให้ทุกคนได้ชุดใหม่ครั้งหนึ่ง (ชุดเดิมที่เคยเก็บไว้ใน v1 ไม่ถูกใช้แล้ว)
const PRODUCT_COLUMNS_STORAGE_KEY = 'pim.products.columns.v2';
/**
 * คอลัมน์ตั้งต้นตามลำดับที่แสดง — attribute อ้างด้วย "attr:{code}" (id ของ attribute ต่างกันได้
 * ระหว่าง environment) แล้วแปลงเป็น key จริง `attr_{id}` ใน defaultColumnKeys()
 * สถานะ, รหัสสินค้า, ชื่อสินค้า, ประเภทสินค้า, หน่วย, ชื่อหมวดสินค้า, ชื่อหมวดย่อย, กลุ่มสินค้า,
 * ชื่อแบรนด์, แก้ไขล่าสุดเมื่อ, แก้ไขล่าสุดโดย
 */
const DEFAULT_COLUMN_SPEC = [
    'product_status',
    'sku',
    'name',
    'attr:producttype',
    'attr:pbaseunit',
    'attr:pcatname',
    'attr:psubcatname',
    'attr:productgroupname',
    'attr:pbrand',
    'updated_at',
    'updated_by',
];

function defaultColumnKeys(attributes: { id: number; code: string }[]): string[] {
    const idByCode = new Map(attributes.map((a) => [a.code, a.id]));
    return DEFAULT_COLUMN_SPEC.flatMap((spec) => {
        if (!spec.startsWith('attr:')) return [spec];
        const id = idByCode.get(spec.slice(5));
        return id === undefined ? [] : [`attr_${id}`];
    });
}

/** map key คอลัมน์ที่โชว์ใน UI -> คอลัมน์จริงในตาราง `products` ที่ sort ได้ (อ้างอิงจาก resources/grids/product_grid.yml) */
const SORTABLE_FIELDS: Record<string, string> = {
    sku: 'sku',
    status: 'enabled',
    product_status: 'status',
    type: 'type',
    created_at: 'created_at',
    updated_at: 'updated_at',
};

/** drop empty fields — what the server expects and what saved views compare */
function cleanProductFilters(values: ProductFilters): ProductFilters {
    return Object.fromEntries(
        Object.entries(values)
            .filter(([, v]) => v !== undefined && v !== null && v !== '')
            .sort(([a], [b]) => a.localeCompare(b)),
    ) as ProductFilters;
}

function formatAttributeCellValue(value: unknown): string {
    if (value === null || value === undefined || value === '') return '-';
    if (Array.isArray(value)) return value.length ? value.join(', ') : '-';
    if (typeof value === 'boolean') return value ? 'Yes' : 'No';
    return String(value);
}

function AttributeThumbnail({ src, alt }: { src: string; alt: string }) {
    return <ClickableThumbnail src={src} alt={alt} />;
}

function renderAttributeCellValue(attrType: string, value: unknown, alt: string): ReactNode {
    if (attrType === 'image') {
        return typeof value === 'string' && value ? <AttributeThumbnail src={value} alt={alt} /> : <span className={styles.disabledText}>-</span>;
    }

    if (attrType === 'gallery') {
        const urls = Array.isArray(value) ? value.filter((v): v is string => typeof v === 'string') : [];
        if (urls.length === 0) return <span className={styles.disabledText}>-</span>;
        return (
            <span className={styles.inlineRow}>
                <AttributeThumbnail src={urls[0]} alt={alt} />
                {urls.length > 1 && <span className={styles.caption}>+{urls.length - 1}</span>}
            </span>
        );
    }

    return formatAttributeCellValue(value);
}

function formatDateTime(value: string | null | undefined): string {
    if (!value) return '-';
    try {
        return new Date(value).toLocaleString();
    } catch {
        return value;
    }
}

interface ColumnDef {
    key: string;
    label: string;
    render: (row: ProductRow) => ReactNode;
    headerRender?: () => ReactNode;
    /** ส่งต่อไป FioriResponsiveColumn.minWidth */
    minWidth?: number | string;
}

/**
 * ลำดับการซ่อน/แสดงคอลัมน์เมื่อจอเล็กลง (ตามสไตล์ SAP Fiori responsive table) สำหรับตาราง products
 * เนื่องจากคอลัมน์ในหน้านี้ผู้ใช้ปรับเองได้ (ดูที่ ManageColumnsDialog) ไม่ได้ตายตัว
 * เลยต้องคำนวณ priority จาก key ของคอลัมน์แทนตำแหน่ง:
 * image/name เป็นตัวระบุแถวเลยปักหมุดไว้ตลอด, sku/family เป็นข้อมูลที่มีประโยชน์รองลงมา,
 * status/type/completeness เป็นสถานะรอง ส่วนที่เหลือ (id, วันที่, ความสมบูรณ์ของคำแปล,
 * ช่องทางขาย, คอลัมน์ attribute ต่างๆ) มีประโยชน์น้อยสุดตอนจอแคบเลยซ่อนก่อนเพื่อน
 */
function productColumnPriority(key: string): FioriColumnPriority {
    if (key === 'image' || key === 'name') return 'always';
    if (key === 'sku' || key === 'family') return 'high';
    if (key === 'status' || key === 'type' || key === 'complete') return 'medium';
    return 'low';
}

export default function ProductIndex({ gridConfig, gridData, filters, attributes, families }: Props) {
    const { t } = useTranslation('catalog');
    const { t: tNav } = useTranslation('nav');
    const { t: tGrid } = useTranslation('grid');
    const { auth } = usePage<SharedData>().props;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: tNav('catalog').toUpperCase(), href: '#' },
        { title: tNav('products').toUpperCase(), href: '/catalog/products' },
    ];
    const permissions = auth.permissions || [];
    // or a work grids custom role's Record permissions (Can add / delete records)
    const canCreate = permissions.includes('products.create_products') || permissions.includes('work_grids.create_products');
    const canEdit = permissions.includes('products.edit_products');
    // a work grids custom role opens the list and the edit page only — no export, no live check
    const canList = permissions.includes('products.list_products');
    const canOpenEdit = canEdit || permissions.includes('work_grids.edit_products');
    const canDelete = permissions.includes('products.delete_products') || permissions.includes('work_grids.delete_products');

    const [search, setSearch] = useState(filters.search ?? '');
    const [perPage, setPerPage] = useState<number>(gridData.per_page ?? 10);
    const [selectedIds, setSelectedIds] = useState<number[]>([]);
    // "select all X matching the filter" (Fiori): the export takes every product the list's search /
    // filters show, not only the ticked page
    const [allMatching, setAllMatching] = useState(false);
    const [deleteProductId, setDeleteProductId] = useState<number | null>(null);
    const [deleting, setDeleting] = useState(false);
    // ต้อง confirm ก่อนถึงจะทำงานจริง เหมือนแพทเทิร์น deleteProductId/deleting ด้านบน —
    // เพราะ dialog เป็น modal ทำให้ทำการ duplicate ได้ทีละอันเท่านั้น เลยใช้แค่ id เดี่ยวๆ
    // (ไม่ต้องเป็น Set) ก็พอ
    const [duplicateProductId, setDuplicateProductId] = useState<number | null>(null);
    const [duplicating, setDuplicating] = useState(false);
    // SKU ของสินค้าใหม่ — บังคับกรอกเองและต้องไม่ซ้ำก่อนถึงจะกดทำสำเนาได้
    const [duplicateSku, setDuplicateSku] = useState('');
    const [duplicateSkuError, setDuplicateSkuError] = useState<string | null>(null);
    const duplicateSkuStatus = useSkuAvailability(duplicateSku, duplicateProductId !== null);

    const openDuplicateDialog = (id: number) => {
        setDuplicateSku('');
        setDuplicateSkuError(null);
        setDuplicateProductId(id);
    };

    const duplicateProduct = () => {
        if (duplicateProductId === null) return;
        setDuplicating(true);
        router.post(
            `/catalog/products/${duplicateProductId}/duplicate`,
            { sku: duplicateSku.trim() },
            {
                onSuccess: () => setDuplicateProductId(null),
                onError: (errs) =>
                    setDuplicateSkuError(
                        (errs.sku as string | undefined) ?? (Object.values(errs)[0] as string | undefined) ?? t('duplicateProductError'),
                    ),
                onFinish: () => setDuplicating(false),
            },
        );
    };

    // ปุ่ม "Share" (push / ปิดการขายหลายรายการ) ถูกเอาออกแล้ว — การเขียนขึ้น marketplace
    // ทำได้ที่ step "Push" ของหน้า Map สินค้าทีละสินค้าเท่านั้น (ดู PlatformPushController)

    // "Check Live Status" — ยิงถาม marketplace แต่ละที่ตรงๆ (เรียก API จริงผ่าน
    // ProductController::checkLiveStatus()) ไม่ใช้ router.post() เพราะ endpoint นี้
    // คืนค่าเป็น JSON ธรรมดา ไม่ใช่ Inertia response ใช้แพทเทิร์น Set(...) แบบเดียวกับ
    // duplicatingIds ด้านบน ด้วยเหตุผลเดียวกัน: หลายแถวเช็คสถานะพร้อมกันได้
    // โดยไม่ทับ spinner/disabled ของกันและกัน ผลลัพธ์เก็บไว้ใน map แยกต่างหาก
    // (override) แทนที่จะโหลด grid ใหม่ทั้งหมด เพื่อไม่ให้กระทบส่วนอื่นของลิสต์
    // (ตำแหน่ง scroll, แถวอื่นๆ)
    const [checkingLiveIds, setCheckingLiveIds] = useState<Set<number>>(new Set());
    const [liveStatusOverrides, setLiveStatusOverrides] = useState<Record<number, { total: number; platforms: Record<string, number> }>>({});
    const [liveStatusError, setLiveStatusError] = useState<string | null>(null);
    // เช็คแล้วไม่ live ที่ไหนเลย (total === 0) แถวในตารางจะยังโชว์ป้าย "ยังไม่ Live"
    // เหมือนก่อนกด เลยดูจากภายนอกเหมือนกดแล้วไม่มีอะไรเกิดขึ้น — โชว์ toast ยืนยันว่า
    // เช็คจริงแล้ว แค่ผลลัพธ์คือไม่มีช่องทางไหน live (ตามที่ user ขอ)
    const [liveStatusInfo, setLiveStatusInfo] = useState<string | null>(null);

    const checkLiveStatus = (productId: number) => {
        setCheckingLiveIds((prev) => new Set(prev).add(productId));

        // แอปนี้ไม่มี <meta name="csrf-token">; แต่ VerifyCsrfToken ของ Laravel
        // ก็รับ cookie XSRF-TOKEN ที่มันเซ็ตมาให้ทุก response อยู่แล้ว (ส่งกลับมาเป็น
        // header ด้วย) เลยอ่านจากตรงนั้นแทน
        const xsrfToken = decodeURIComponent(
            document.cookie
                .split('; ')
                .find((row) => row.startsWith('XSRF-TOKEN='))
                ?.split('=')[1] ?? '',
        );

        fetch(`/catalog/products/${productId}/check-live-status`, {
            method: 'POST',
            headers: { 'X-XSRF-TOKEN': xsrfToken, Accept: 'application/json' },
        })
            .then(async (res) => {
                const body = await res.json();
                if (!res.ok) {
                    setLiveStatusError(body.message ?? t('checkLiveStatusFailed'));
                    return;
                }
                setLiveStatusOverrides((prev) => ({ ...prev, [productId]: body.sales_channels }));
                if (Array.isArray(body.errors) && body.errors.length > 0) {
                    setLiveStatusError(body.errors.join('; '));
                } else if (!body.sales_channels?.total) {
                    setLiveStatusInfo(t('checkLiveStatusNotLive'));
                }
            })
            .catch(() => setLiveStatusError(t('checkLiveStatusFailed')))
            .finally(() =>
                setCheckingLiveIds((prev) => {
                    const next = new Set(prev);
                    next.delete(productId);
                    return next;
                }),
            );
    };
    const [columnsDialogOpen, setColumnsDialogOpen] = useState(false);
    const [quickExportOpen, setQuickExportOpen] = useState(false);
    // ส่งออก = ไฟล์เดียวกับ "ไฟล์ตัวอย่างพร้อมข้อมูล" ของหน้านำเข้า — เลือกได้แค่กลุ่มสินค้า
    const [exportScope, setExportScope] = useState<'selection' | 'all_groups' | 'groups'>('all_groups');
    const [exportGroupIds, setExportGroupIds] = useState<number[]>([]);
    const [exportTree, setExportTree] = useState<CategoryNode[]>([]);
    const [activeFilters, setActiveFilters] = useState<ProductFilters>(filters.filters ?? {});
    const [activeAttributeFilters, setActiveAttributeFilters] = useState<AttributeFilterRow[]>(filters.attribute_filters ?? []);
    // มาจากการคลิกตัวเลขจำนวนสินค้าในหน้า Categories list (ดู
    // resources/js/pages/catalog/categories/index.tsx) — ไม่ได้เป็นส่วนหนึ่งของ
    // activeFilters/ProductFilterDrawer เพราะเป็นแค่ลิงก์เข้ามาครั้งเดียว ไม่ใช่
    // filter ที่ผู้ใช้ตั้งเองผ่าน UI ของ drawer
    const [categoryId, setCategoryId] = useState(filters.category_id ? String(filters.category_id) : '');
    const [categoryName] = useState(filters.category_name ?? '');
    const [filterDrawerOpen, setFilterDrawerOpen] = useState(false);
    // filters.sort/dir จะมีค่าก็ต่อเมื่อผู้ใช้คลิกที่คอลัมน์เองแล้วเท่านั้น — ฝั่ง backend
    // จะใช้ ORDER BY ค่า default ของตัวเอง (gridConfig.default_sort เช่น
    // "updated_at desc" สำหรับ products) เมื่อไม่ได้ตั้งค่าไว้ทั้งคู่ แต่ไม่ได้ส่งค่านั้น
    // กลับมาใน filters ด้วย เลยต้อง fallback มาใช้ config ตัวเดียวกันตรงนี้ เพื่อให้
    // header ของคอลัมน์ที่ sort อยู่โชว์สถานะ active/ทิศทางที่ถูกต้องตั้งแต่โหลดครั้งแรก
    // แทนที่จะไม่มีคอลัมน์ไหนโชว์ว่ากำลัง sort อยู่เลย
    const requestedSort = typeof filters.sort === 'string' ? filters.sort : '';
    const defaultSort = gridConfig.default_sort;
    const [sortField, setSortField] = useState(requestedSort || defaultSort?.field || '');
    const [sortDir, setSortDir] = useState<'asc' | 'desc'>(
        requestedSort ? (filters.dir === 'desc' ? 'desc' : 'asc') : defaultSort?.dir === 'desc' ? 'desc' : 'asc',
    );
    const [exportFormat, setExportFormat] = useState<'csv' | 'xlsx'>('xlsx');
    const firstRender = useRef(true);

    const allColumns: ColumnDef[] = useMemo(() => {
        const systemColumns: ColumnDef[] = [
            { key: 'id', label: t('id'), render: (row) => row.id },
            { key: 'parent', label: t('parent'), render: (row) => row.parent_sku || '-' },
            {
                key: 'sku',
                label: t('sku'),
                // SKU เช่น "SP50446-10" เคยถูกตัดเป็น 2 บรรทัดที่ขีด — กว้างขั้นต่ำ + ไม่ขึ้นบรรทัดใหม่
                minWidth: 140,
                // ลิงก์ไปหน้าดูสินค้า (catalog/products/{id}) — เป็น <a> จริง จะได้ ctrl/กลางคลิกเปิดแท็บใหม่ได้
                render: (row) => (
                    <AppLink href={`/catalog/products/${row.id}`} wrappingType="None" style={{ fontWeight: 600 }}>
                        {row.sku}
                    </AppLink>
                ),
            },
            {
                key: 'image',
                label: t('image'),
                render: (row) => (
                    <ClickableThumbnail
                        src={row.image_url}
                        alt={row.name || row.sku}
                        fallback={<Icon name="product" style={{ color: 'var(--sapContent_IconColor)', width: 20, height: 20 }} />}
                    />
                ),
            },
            { key: 'name', label: t('name'), render: (row) => (typeof row.name === 'string' && row.name ? row.name : '-') },
            {
                key: 'family',
                label: t('attributeFamily'),
                render: (row) => row.family_code || row.family?.code || t('defaultFamily'),
                headerRender: () => (
                    <span className={styles.inlineRow}>
                        <span>{t('attributeFamily')}</span>
                        <Icon name="arrow-bottom" style={{ width: 14, height: 14 }} />
                    </span>
                ),
            },
            {
                key: 'status',
                label: t('publishing'),
                render: (row) => <FioriStatus label={row.enabled ? t('published') : t('unpublished')} tone={row.enabled ? 'success' : 'neutral'} />,
            },
            {
                key: 'product_status',
                label: t('productStatus'),
                render: (row) =>
                    isProductStatus(row.status) ? (
                        <FioriStatus label={t(PRODUCT_STATUS_LABEL_KEYS[row.status])} tone={PRODUCT_STATUS_TONES[row.status]} />
                    ) : (
                        '-'
                    ),
            },
            {
                key: 'type',
                label: t('type'),
                render: (row) => (row.type === 'configurable' ? t('configurable') : t('simple')),
            },
            {
                key: 'complete',
                label: t('complete'),
                render: (row) => {
                    const completeness = row.completeness;
                    if (completeness === null || completeness === undefined) {
                        return <FioriStatus label={t('notApplicable')} tone="neutral" />;
                    }
                    return <FioriStatus label={`${completeness}%`} tone={percentToneFiori(completeness)} />;
                },
            },
            {
                key: 'translation_complete',
                label: t('translationComplete'),
                render: (row) => {
                    const completeness = row.translation_completeness;
                    if (completeness === null || completeness === undefined) {
                        return <FioriStatus label={t('notApplicable')} tone="neutral" />;
                    }
                    return <FioriStatus label={`${completeness}%`} tone={percentToneFiori(completeness)} />;
                },
            },
            {
                key: 'sales_channels',
                label: t('salesChannels'),
                render: (row) => {
                    const channels = liveStatusOverrides[row.id] ?? row.sales_channels;
                    const total = channels?.total ?? 0;
                    if (total === 0) {
                        return <FioriStatus label={t('notLive')} tone="neutral" />;
                    }
                    const platforms = channels?.platforms ?? {};
                    const tooltip = Object.entries(platforms)
                        .map(([platform, count]) => `${platform}: ${count}`)
                        .join(', ');
                    return <FioriStatus label={t('liveOnCount', { count: total })} tone="information" title={tooltip} />;
                },
            },
            { key: 'created_at', label: t('createdAt'), render: (row) => formatDateTime(row.created_at) },
            { key: 'updated_at', label: t('updatedAt'), render: (row) => formatDateTime(row.updated_at) },
            { key: 'updated_by', label: t('updatedBy'), render: (row) => row.updated_by_name || '-' },
        ];

        const attributeColumns: ColumnDef[] = attributes
            .filter((attr) => attr.code !== 'name')
            .map((attr) => ({
                key: `attr_${attr.id}`,
                // producttype: ชื่อของ attribute ใน DB เป็น "หมวดหมู่สินค้า" ซึ่งชนกับหมวดหมู่ (pcatname) —
                // ใช้ข้อความเดียวกับหน้าแก้ไขสินค้า ("ประเภทสินค้า") แทน
                label: attr.code === 'producttype' ? t('masterProductTypeFieldLabel') : attr.label,
                render: (row) => renderAttributeCellValue(attr.type, row.attribute_values?.[attr.id], row.name || row.sku),
            }));

        return [...systemColumns, ...attributeColumns];
    }, [attributes, t, liveStatusOverrides]);

    const columnsCatalog: ManageColumnOption[] = useMemo(() => allColumns.map((col) => ({ key: col.key, label: col.label })), [allColumns]);

    const defaultSelectedColumns = useMemo(() => defaultColumnKeys(attributes), [attributes]);
    const [selectedColumnKeys, setSelectedColumnKeys] = useState<string[]>(() => {
        if (typeof window === 'undefined') return defaultSelectedColumns;
        try {
            const stored = window.localStorage.getItem(PRODUCT_COLUMNS_STORAGE_KEY);
            if (stored) {
                const parsed = JSON.parse(stored);
                if (Array.isArray(parsed) && parsed.every((k) => typeof k === 'string')) return parsed;
            }
        } catch {
            // ข้อมูลใน storage เพี้ยน ก็ข้ามไปเลย
        }
        return defaultSelectedColumns;
    });

    useEffect(() => {
        const validKeys = new Set(allColumns.map((c) => c.key));
        const filtered = selectedColumnKeys.filter((k) => validKeys.has(k));
        if (filtered.length !== selectedColumnKeys.length) {
            setSelectedColumnKeys(filtered.length > 0 ? filtered : defaultSelectedColumns);
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [allColumns]);

    useEffect(() => {
        if (!quickExportOpen || exportTree.length > 0) {
            return;
        }
        fetch('/catalog/products/export-category-tree', { headers: { Accept: 'application/json' } })
            .then((res) => (res.ok ? res.json() : []))
            .then((data: CategoryNode[]) => setExportTree(data));
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [quickExportOpen]);

    const handleApplyColumns = (keys: string[]) => {
        setSelectedColumnKeys(keys);
        if (typeof window !== 'undefined') {
            window.localStorage.setItem(PRODUCT_COLUMNS_STORAGE_KEY, JSON.stringify(keys));
        }
    };

    const columnsByKey = new Map(allColumns.map((col) => [col.key, col]));
    const visibleColumns = selectedColumnKeys.map((key) => columnsByKey.get(key)).filter((c): c is ColumnDef => !!c);

    // การค้นหา/กรอง/เรียง/เปลี่ยนหน้า โหลดแค่ gridData + filters (ที่เหลือฝั่ง server เป็น lazy prop ไม่ถูกคำนวณซ้ำ)
    // และโชว์ busy state ของตารางระหว่างรอ — visit ที่ถูก visit ใหม่ขัดจังหวะ (พิมพ์ค้นหาต่อเนื่อง) ไม่ปิด
    // loading เพราะตัวใหม่ยังวิ่งอยู่
    const [gridLoading, setGridLoading] = useState(false);
    // the column header filters (f[key]): kept on every reload unless the call sets them
    const columnFilters: Record<string, string> = filters.f && !Array.isArray(filters.f) ? filters.f : {};
    const reloadGrid = (params: Record<string, unknown>, options: { replace?: boolean } = {}) => {
        // the rows per page the pager shows, unless the call sets them
        const withPerPage = 'per_page' in params ? params : { ...params, per_page: perPage };
        const withFilters = 'f' in withPerPage ? withPerPage : { ...withPerPage, f: Object.keys(columnFilters).length ? columnFilters : undefined };
        router.get('/catalog/products', withFilters as Parameters<typeof router.get>[1], {
            preserveState: true,
            replace: options.replace,
            only: ['gridData', 'filters'],
            onStart: () => setGridLoading(true),
            onFinish: (visit) => {
                if (!visit.interrupted) setGridLoading(false);
            },
        });
    };

    useEffect(() => {
        if (firstRender.current) {
            firstRender.current = false;
            return;
        }

        // โชว์ loading ตั้งแต่เริ่มพิมพ์ ไม่ต้องรอ debounce ครบ ผู้ใช้จะรู้ทันทีว่ากำลังค้นหา
        setGridLoading(true);
        const timeout = setTimeout(() => {
            reloadGrid(
                { search, sort: sortField, dir: sortDir, filters: activeFilters, attribute_filters: activeAttributeFilters, category_id: categoryId },
                { replace: true },
            );
        }, 300);

        return () => clearTimeout(timeout);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [search]);

    const goToPage = (page: number) => {
        reloadGrid({
            search,
            page,
            per_page: perPage,
            sort: sortField,
            dir: sortDir,
            filters: activeFilters,
            attribute_filters: activeAttributeFilters,
            category_id: categoryId,
        });
    };

    const handlePerPageChange = (value: number) => {
        setPerPage(value);
        reloadGrid({
            search,
            page: 1,
            per_page: value,
            sort: sortField,
            dir: sortDir,
            filters: activeFilters,
            attribute_filters: activeAttributeFilters,
            category_id: categoryId,
        });
    };

    const handleSort = (field: string) => {
        const nextDir: 'asc' | 'desc' = sortField === field && sortDir === 'asc' ? 'desc' : 'asc';
        setSortField(field);
        setSortDir(nextDir);
        reloadGrid({ search, sort: field, dir: nextDir, filters: activeFilters, attribute_filters: activeAttributeFilters, category_id: categoryId });
    };

    const applyFilters = (next: ProductFilters, nextAttributeFilters: AttributeFilterRow[]) => {
        setActiveFilters(next);
        setActiveAttributeFilters(nextAttributeFilters);
        reloadGrid({ search, sort: sortField, dir: sortDir, filters: next, attribute_filters: nextAttributeFilters, category_id: categoryId });
    };

    const clearCategoryFilter = () => {
        setCategoryId('');
        reloadGrid({ search, sort: sortField, dir: sortDir, filters: activeFilters, attribute_filters: activeAttributeFilters, category_id: '' });
    };

    // เข้าคิว (BuildImportSampleDataJob) — dialog "กำลังสร้างไฟล์" (file-export-dialog) poll
    // สถานะแล้วดาวน์โหลดให้เองเมื่อเสร็จ; ถ้าปิด dialog ไปก่อน กระดิ่งยังแจ้งลิงก์ดาวน์โหลดเหมือนเดิม
    const allExportGroupsSelected = exportTree.length > 0 && exportGroupIds.length === allLeafIds(exportTree).length;
    // a search / filter / category / column header filter narrows the list: with nothing ticked, Export takes what the list
    // shows (every page), not every product group
    const listFiltered =
        search.trim() !== '' ||
        Object.keys(cleanProductFilters(activeFilters)).length > 0 ||
        activeAttributeFilters.length > 0 ||
        !!categoryId ||
        Object.keys(columnFilters).length > 0;
    const filterExport = allMatching || (selectedIds.length === 0 && listFiltered);
    // what the ticked rows ask to export: every product the list shows ("select all matching", or a
    // filtered list with nothing ticked), the ticked ones, or nothing chosen (= by product group, as before)
    const selectionExport: Record<string, unknown> | null = filterExport
        ? {
              scope: 'filter',
              search,
              filters: activeFilters,
              attribute_filters: activeAttributeFilters,
              category_id: categoryId || null,
              f: columnFilters,
          }
        : selectedIds.length > 0
          ? { scope: 'products', products: selectedIds }
          : null;
    const selectionCount = filterExport ? gridData.total : selectedIds.length;
    const canExport = exportScope === 'all_groups' || (exportScope === 'selection' ? selectionExport !== null : exportGroupIds.length > 0);
    const openExportAs = () => {
        // ticked rows: the dialog starts on them
        setExportScope(selectionExport ? 'selection' : exportScope === 'selection' ? 'all_groups' : exportScope);
        setQuickExportOpen(true);
    };
    const handleQuickExport = () => {
        if (!canExport) return;
        setQuickExportOpen(false);
        if (exportScope === 'selection' && selectionExport) {
            queueFile('/catalog/products/export-data', { format: exportFormat, ...selectionExport });
            return;
        }
        const scope = exportScope === 'groups' && !allExportGroupsSelected ? 'groups' : 'all_groups';
        queueFile('/catalog/products/export-data', {
            format: exportFormat,
            scope,
            ...(scope === 'groups' ? { categories: exportGroupIds } : {}),
        });
    };

    // a new search / filter is a different set of products — "all matching" no longer means the same
    const filterKey = JSON.stringify([search, activeFilters, activeAttributeFilters, categoryId]);
    const filterKeyRef = useRef(filterKey);
    useEffect(() => {
        if (filterKeyRef.current === filterKey) return;
        filterKeyRef.current = filterKey;
        setAllMatching(false);
    }, [filterKey]);

    const pageRows = gridData.data ?? [];
    const pageAllSelected = pageRows.length > 0 && pageRows.every((row) => selectedIds.includes(row.id));
    const clearSelection = () => {
        setSelectedIds([]);
        setAllMatching(false);
    };
    const selectionStrip = allMatching ? (
        <MessageStrip design="Information" hideCloseButton className={styles.selectionStrip}>
            {t('exportSelectionAllMatching', { count: gridData.total })} <Ui5Link onClick={clearSelection}>{t('exportSelectionClear')}</Ui5Link>
        </MessageStrip>
    ) : selectedIds.length > 0 ? (
        <MessageStrip design="Information" hideCloseButton className={styles.selectionStrip}>
            {t('exportSelectionSome', { count: selectedIds.length })}{' '}
            {pageAllSelected && gridData.total > selectedIds.length ? (
                <Ui5Link onClick={() => setAllMatching(true)}>{t('exportSelectionSelectAll', { count: gridData.total })}</Ui5Link>
            ) : (
                <Ui5Link onClick={clearSelection}>{t('exportSelectionClear')}</Ui5Link>
            )}
        </MessageStrip>
    ) : null;

    const currentPage = gridData.current_page ?? 1;
    const lastPage = gridData.last_page ?? 1;

    // Snackbar เดิม (MUI autoHideDuration) — ปิดแถบแจ้งเตือนเองหลัง 10 วิ (error) / 6 วิ (info)
    useEffect(() => {
        if (!liveStatusError) return;
        const timer = setTimeout(() => setLiveStatusError(null), 10000);
        return () => clearTimeout(timer);
    }, [liveStatusError]);

    useEffect(() => {
        if (!liveStatusInfo) return;
        const timer = setTimeout(() => setLiveStatusInfo(null), 6000);
        return () => clearTimeout(timer);
    }, [liveStatusInfo]);

    const activeFilterCount = Object.keys(cleanProductFilters(activeFilters)).length + activeAttributeFilters.length;

    // FilterBar fields edit a draft — applied on Go / Enter (the drawer applies its own copy)
    const [draftFilters, setDraftFilters] = useState<ProductFilters>(activeFilters);
    const activeFiltersSig = JSON.stringify(cleanProductFilters(activeFilters));
    useEffect(() => setDraftFilters(activeFilters), [activeFiltersSig]); // eslint-disable-line react-hooks/exhaustive-deps
    const setDraftField = (key: keyof ProductFilters, value: string | number) => setDraftFilters((prev) => ({ ...prev, [key]: value }));

    const goFilters = () => {
        const next = cleanProductFilters(draftFilters);
        if (JSON.stringify(next) !== activeFiltersSig) applyFilters(next, activeAttributeFilters);
    };

    const clearAllFilters = () => {
        setDraftFilters({});
        setActiveFilters({});
        setActiveAttributeFilters([]);
        setCategoryId('');
        // a search change reloads by itself (debounced) with the cleared filters
        if (search) setSearch('');
        else reloadGrid({ sort: sortField, dir: sortDir, filters: {}, attribute_filters: [], category_id: '', f: undefined });
    };

    // a select attribute column's header filter options: fetched as its filter opens, once per column
    const attributeOptions = useRef(new Map<number, Promise<{ value: string; label: string }[]>>());
    const loadAttributeOptions = (attributeId: number) => {
        let options = attributeOptions.current.get(attributeId);
        if (!options) {
            options = fetch(`/catalog/products/filter-options/${attributeId}`, { headers: { Accept: 'application/json' } }).then((res) =>
                res.ok ? res.json() : Promise.reject(new Error(String(res.status))),
            );
            // a failed fetch is tried again next time
            options.catch(() => attributeOptions.current.delete(attributeId));
            attributeOptions.current.set(attributeId, options);
        }
        return options;
    };
    const attributeById = new Map(attributes.map((a) => [a.id, a]));
    // the header filter of a column: the server field (f[field]) and its widget — ProductController::index()
    const headerFilterSpec = (
        key: string,
    ): {
        field: string;
        type: SmartTableColumnFilter['type'];
        options?: SmartTableColumnFilter['options'];
        loadOptions?: SmartTableColumnFilter['loadOptions'];
    } | null => {
        switch (key) {
            case 'sku':
            case 'name':
            case 'parent':
                return { field: key, type: 'text' };
            case 'status':
                return { field: 'enabled', type: 'boolean' };
            case 'product_status':
                return {
                    field: 'status',
                    type: 'option',
                    options: PRODUCT_STATUSES.map((s) => ({ value: s, label: t(PRODUCT_STATUS_LABEL_KEYS[s]) })),
                };
            case 'type':
                return {
                    field: 'type',
                    type: 'option',
                    options: [
                        { value: 'simple', label: t('simple') },
                        { value: 'configurable', label: t('configurable') },
                    ],
                };
            case 'family':
                return { field: 'family', type: 'option', options: families.map((f) => ({ value: String(f.id), label: f.name || f.code })) };
            case 'created_at':
            case 'updated_at':
                return { field: key, type: 'date' };
        }
        const attribute = key.startsWith('attr_') ? attributeById.get(Number(key.slice(5))) : undefined;
        if (!attribute) return null;
        switch (attribute.type) {
            case 'select':
            case 'multiselect':
                return { field: key, type: 'option', loadOptions: () => loadAttributeOptions(attribute.id) };
            case 'boolean':
                return { field: key, type: 'boolean' };
            case 'image':
            case 'file':
            case 'gallery':
            case 'video':
                return { field: key, type: 'presence' };
            default:
                return { field: key, type: 'text' };
        }
    };
    const headerFilterFor = (key: string): SmartTableColumnFilter | undefined => {
        const spec = headerFilterSpec(key);
        if (!spec) return undefined;
        return {
            type: spec.type,
            value: columnFilters[spec.field] ?? null,
            options: spec.options,
            loadOptions: spec.loadOptions,
            onChange: (value) => {
                if ((value ?? null) === (columnFilters[spec.field] ?? null)) return;
                const next = { ...columnFilters };
                if (value) next[spec.field] = value;
                else delete next[spec.field];
                reloadGrid({
                    search,
                    sort: sortField,
                    dir: sortDir,
                    filters: activeFilters,
                    attribute_filters: activeAttributeFilters,
                    category_id: categoryId,
                    f: Object.keys(next).length ? next : undefined,
                });
            },
        };
    };

    // the column chooser is ManageColumnsDialog (searchable — there are many attribute columns),
    // so every shown column counts as required in the SmartTable
    const tableColumns: SmartTableColumn<ProductRow>[] = [
        ...visibleColumns.map((col): SmartTableColumn<ProductRow> => {
            const sortKey = SORTABLE_FIELDS[col.key];
            return {
                key: col.key,
                header: col.headerRender ? col.headerRender() : col.label,
                sort:
                    !col.headerRender && sortKey
                        ? { active: sortField === sortKey, direction: sortDir, onSort: () => handleSort(sortKey) }
                        : undefined,
                filter: col.headerRender ? undefined : headerFilterFor(col.key),
                popinText: col.label,
                settingsLabel: col.label,
                required: true,
                priority: productColumnPriority(col.key),
                minWidth: col.minWidth,
                render: col.render,
            };
        }),
        {
            key: 'actions',
            header: t('actions'),
            priority: 'always',
            align: 'right',
            render: (row: ProductRow) => (
                <div className={styles.rowActions}>
                    {canOpenEdit && (
                        <Button
                            design="Transparent"
                            icon="edit"
                            tooltip={tGrid('rowActions.edit')}
                            accessibleName={tGrid('rowActions.edit')}
                            onClick={() => router.visit(`/catalog/products/${row.id}/edit`)}
                        />
                    )}
                    {canCreate && (
                        <Button
                            design="Transparent"
                            icon="copy"
                            tooltip={t('duplicateProduct')}
                            accessibleName={t('duplicateProduct')}
                            onClick={() => openDuplicateDialog(row.id)}
                        />
                    )}
                    {canEdit && (
                        <Button
                            design="Transparent"
                            icon="inspection"
                            tooltip={t('checkLiveStatus')}
                            accessibleName={t('checkLiveStatus')}
                            loading={checkingLiveIds.has(row.id)}
                            loadingDelay={0}
                            disabled={checkingLiveIds.has(row.id)}
                            onClick={() => checkLiveStatus(row.id)}
                        />
                    )}
                    {canDelete && (
                        <Button
                            design="Transparent"
                            icon="delete"
                            tooltip={tGrid('rowActions.delete')}
                            accessibleName={tGrid('rowActions.delete')}
                            onClick={() => setDeleteProductId(row.id)}
                        />
                    )}
                </div>
            ),
        },
    ];

    return (
        <ImagePreviewProvider>
            <AppLayout breadcrumbs={breadcrumbs}>
                <Head title={t('products')} />
                <ListReportPage
                    title={t('products')}
                    actions={
                        <>
                            {canCreate && (
                                <Button design="Emphasized" onClick={() => router.visit('/catalog/products/create')}>
                                    {t('createProduct')}
                                </Button>
                            )}
                        </>
                    }
                    filterBar={
                        <SearchFilterBar
                            id="catalog-products"
                            search={search}
                            onSearchChange={setSearch}
                            searchPlaceholder={t('search')}
                            activeCount={activeFilterCount + (categoryId ? 1 : 0)}
                            onGo={goFilters}
                            onClear={clearAllFilters}
                            variantValue={{ filters: cleanProductFilters(draftFilters), attribute_filters: activeAttributeFilters }}
                            variantStandard={{ filters: {}, attribute_filters: [] }}
                            onApplyVariant={(v) => {
                                const next = cleanProductFilters((v.filters ?? {}) as ProductFilters);
                                setDraftFilters(next);
                                applyFilters(next, Array.isArray(v.attribute_filters) ? (v.attribute_filters as AttributeFilterRow[]) : []);
                            }}
                            filters={
                                <>
                                    <FilterGroupItem filterKey="sku" label="SKU" active={Boolean(draftFilters.sku)}>
                                        <Input
                                            accessibleName="SKU"
                                            value={String(draftFilters.sku ?? '')}
                                            showClearIcon
                                            onInput={(e) => setDraftField('sku', e.target.value)}
                                            onKeyDown={(e) => e.key === 'Enter' && goFilters()}
                                        />
                                    </FilterGroupItem>
                                    <FilterGroupItem filterKey="name" label={tGrid('filterDrawerName')} active={Boolean(draftFilters.name)}>
                                        <Input
                                            accessibleName={tGrid('filterDrawerName')}
                                            value={String(draftFilters.name ?? '')}
                                            showClearIcon
                                            onInput={(e) => setDraftField('name', e.target.value)}
                                            onKeyDown={(e) => e.key === 'Enter' && goFilters()}
                                        />
                                    </FilterGroupItem>
                                    <FilterGroupItem
                                        filterKey="family_id"
                                        label={tGrid('filterDrawerAttributeFamily')}
                                        active={draftFilters.family_id !== undefined && draftFilters.family_id !== ''}
                                    >
                                        <Select
                                            accessibleName={tGrid('filterDrawerAttributeFamily')}
                                            value={draftFilters.family_id === undefined ? '' : String(draftFilters.family_id)}
                                            onChange={(e) => {
                                                const value = e.detail.selectedOption.value ?? '';
                                                setDraftField('family_id', value === '' ? '' : Number(value));
                                            }}
                                        >
                                            <Option value="">{tGrid('filterDrawerSelectOption')}</Option>
                                            {families.map((family) => (
                                                <Option key={family.id} value={String(family.id)}>
                                                    {family.name || family.code}
                                                </Option>
                                            ))}
                                        </Select>
                                    </FilterGroupItem>
                                    <FilterGroupItem filterKey="enabled" label={t('publishing')} active={Boolean(draftFilters.enabled)}>
                                        <Select
                                            accessibleName={t('publishing')}
                                            value={draftFilters.enabled ?? ''}
                                            onChange={(e) => setDraftField('enabled', e.detail.selectedOption.value ?? '')}
                                        >
                                            <Option value="">{tGrid('filterDrawerSelect')}</Option>
                                            <Option value="1">{t('published')}</Option>
                                            <Option value="0">{t('unpublished')}</Option>
                                        </Select>
                                    </FilterGroupItem>
                                    <FilterGroupItem filterKey="status" label={t('productStatus')} active={Boolean(draftFilters.status)}>
                                        <Select
                                            accessibleName={t('productStatus')}
                                            value={draftFilters.status ?? ''}
                                            onChange={(e) => setDraftField('status', e.detail.selectedOption.value ?? '')}
                                        >
                                            <Option value="">{tGrid('filterDrawerSelect')}</Option>
                                            {PRODUCT_STATUSES.map((status) => (
                                                <Option key={status} value={status}>
                                                    {t(PRODUCT_STATUS_LABEL_KEYS[status])}
                                                </Option>
                                            ))}
                                        </Select>
                                    </FilterGroupItem>
                                    <FilterGroupItem filterKey="type" label={tGrid('filterDrawerType')} active={Boolean(draftFilters.type)}>
                                        <Select
                                            accessibleName={tGrid('filterDrawerType')}
                                            value={draftFilters.type ?? ''}
                                            onChange={(e) => setDraftField('type', e.detail.selectedOption.value ?? '')}
                                        >
                                            <Option value="">{tGrid('filterDrawerSelect')}</Option>
                                            <Option value="simple">{tGrid('filterDrawerSimple')}</Option>
                                            <Option value="configurable">{tGrid('filterDrawerConfigurable')}</Option>
                                        </Select>
                                    </FilterGroupItem>
                                    <FilterGroupItem
                                        filterKey="attribute_filters"
                                        label="ตัวกรองแอตทริบิวต์"
                                        active={activeAttributeFilters.length > 0}
                                    >
                                        <Button icon="filter" onClick={() => setFilterDrawerOpen(true)}>
                                            {activeAttributeFilters.length > 0
                                                ? `${activeAttributeFilters.length} เงื่อนไข`
                                                : tGrid('filterDrawerAddFilter')}
                                        </Button>
                                    </FilterGroupItem>
                                    {categoryId && (
                                        <FilterGroupItem filterKey="category_id" label={t('category')} active>
                                            <span className={styles.categoryFilter}>
                                                {categoryName || categoryId}
                                                <Button
                                                    design="Transparent"
                                                    icon="decline"
                                                    tooltip={t('close')}
                                                    accessibleName={t('close')}
                                                    onClick={clearCategoryFilter}
                                                />
                                            </span>
                                        </FilterGroupItem>
                                    )}
                                </>
                            }
                        />
                    }
                >
                    <SmartTable<ProductRow>
                        animateRows
                        tableId="catalog-products"
                        export={
                            canList
                                ? {
                                      formats: ['xlsx', 'csv'],
                                      tooltip: selectionExport
                                          ? t(filterExport ? 'exportFilteredTooltip' : 'exportSelectedTooltip', { count: selectionCount })
                                          : t('quickExport'),
                                      // "Export" = the ticked rows (or every one the list shows), else every product group;
                                      // "Export As…" = the dialog (format + what goes in)
                                      onExport: (format) =>
                                          queueFile('/catalog/products/export-data', { format, ...(selectionExport ?? { scope: 'all_groups' }) }),
                                      onExportAs: openExportAs,
                                  }
                                : undefined
                        }
                        header={selectionStrip}
                        title={t('products')}
                        count={gridData.total}
                        columns={tableColumns}
                        rows={gridData.data}
                        getRowKey={(row) => row.id}
                        selectedKeys={selectedIds}
                        onSelectionChange={(keys) => {
                            setSelectedIds(keys.map(Number));
                            // changing the ticks ends "all matching"
                            setAllMatching(false);
                        }}
                        loading={gridLoading}
                        onSettings={() => setColumnsDialogOpen(true)}
                        toolbarEnd={
                            <ListPager
                                currentPage={currentPage}
                                lastPage={lastPage}
                                onPageChange={goToPage}
                                perPage={perPage}
                                perPageOptions={[10, 25, 50]}
                                onPerPageChange={handlePerPageChange}
                            />
                        }
                        emptyMessage={t('noProductsFound')}
                    />
                </ListReportPage>

                {/* Dialog สำหรับ Export แบบด่วน */}
                <Dialog
                    open={quickExportOpen}
                    className={styles.dialog}
                    onClose={() => setQuickExportOpen(false)}
                    header={
                        <Bar
                            startContent={<Title level="H5">{t('quickExport')}</Title>}
                            endContent={
                                <Button
                                    design="Transparent"
                                    icon="decline"
                                    tooltip={t('close')}
                                    accessibleName={t('close')}
                                    onClick={() => setQuickExportOpen(false)}
                                />
                            }
                        />
                    }
                    footer={
                        <Bar
                            design="Footer"
                            endContent={
                                <>
                                    <Button design="Transparent" onClick={() => setQuickExportOpen(false)}>
                                        {t('cancel')}
                                    </Button>
                                    <Button design="Emphasized" onClick={handleQuickExport} disabled={!canExport}>
                                        {t('download')}
                                    </Button>
                                </>
                            }
                        />
                    }
                >
                    <div className={styles.dialogBody}>
                        <span style={{ color: 'var(--sapContent_LabelColor)' }}>{t('exportDataIntro')}</span>

                        <FioriField label={t('exportFileFormat')} htmlFor="quick-export-format" labelWidth={160} fullWidth>
                            <Select
                                id="quick-export-format"
                                className={styles.fullWidth}
                                value={exportFormat}
                                onChange={(e) => setExportFormat(e.detail.selectedOption.value === 'csv' ? 'csv' : 'xlsx')}
                            >
                                <Option value="xlsx">XLSX</Option>
                                <Option value="csv">CSV</Option>
                            </Select>
                        </FioriField>

                        <FioriField label={t(selectionExport ? 'exportScopeLabel' : 'exportProductGroups')} labelWidth={160} fullWidth>
                            <div role="radiogroup" aria-label={t('exportProductGroups')} style={{ display: 'flex', flexWrap: 'wrap', gap: '0 1rem' }}>
                                {selectionExport && (
                                    <RadioButton
                                        name="product-export-scope"
                                        text={t(filterExport ? 'exportScopeAllMatching' : 'exportScopeSelected', { count: selectionCount })}
                                        checked={exportScope === 'selection'}
                                        onChange={() => setExportScope('selection')}
                                    />
                                )}
                                <RadioButton
                                    name="product-export-scope"
                                    text={t('exportAllProductGroups')}
                                    checked={exportScope === 'all_groups'}
                                    onChange={() => setExportScope('all_groups')}
                                />
                                <RadioButton
                                    name="product-export-scope"
                                    text={t('exportChosenProductGroups')}
                                    checked={exportScope === 'groups'}
                                    onChange={() => setExportScope('groups')}
                                />
                            </div>
                        </FioriField>

                        {exportScope === 'groups' && (
                            <ProductGroupMultiPicker
                                tree={exportTree}
                                value={exportGroupIds}
                                onChange={setExportGroupIds}
                                title={t('exportProductGroups')}
                                placeholder={t('exportPickProductGroups')}
                            />
                        )}
                    </div>
                </Dialog>

                <ManageColumnsDialog
                    open={columnsDialogOpen}
                    onClose={() => setColumnsDialogOpen(false)}
                    columns={columnsCatalog}
                    selected={selectedColumnKeys}
                    onApply={handleApplyColumns}
                />

                {/* Dialog ยืนยันการลบ */}
                <FioriMessageBox
                    open={deleteProductId !== null}
                    onCancel={() => setDeleteProductId(null)}
                    onConfirm={() => {
                        if (deleteProductId !== null) {
                            setDeleting(true);
                            router.delete(`/catalog/products/${deleteProductId}`, {
                                onSuccess: () => setDeleteProductId(null),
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
                    {t('confirmDeleteMessage')}
                </FioriMessageBox>

                {/* Dialog ยืนยันการทำสำเนา (Duplicate) */}
                <FioriMessageBox
                    open={duplicateProductId !== null}
                    onCancel={() => setDuplicateProductId(null)}
                    onConfirm={duplicateProduct}
                    title={t('confirmDuplication')}
                    severity="confirm"
                    confirmLabel={t('duplicateProduct')}
                    cancelLabel={t('cancel')}
                    confirmLoading={duplicating}
                    confirmDisabled={duplicateSkuStatus !== 'available'}
                >
                    {t('confirmDuplicateMessage')}
                    <div style={{ marginTop: '1rem' }}>
                        <NewProductSkuField
                            value={duplicateSku}
                            onChange={(value) => {
                                setDuplicateSku(value);
                                setDuplicateSkuError(null);
                            }}
                            status={duplicateSkuStatus}
                            serverError={duplicateSkuError}
                        />
                    </div>
                </FioriMessageBox>
                <ProductFilterDrawer
                    open={filterDrawerOpen}
                    onClose={() => setFilterDrawerOpen(false)}
                    families={families}
                    attributes={attributes}
                    filters={activeFilters}
                    attributeFilters={activeAttributeFilters}
                    onApply={applyFilters}
                />

                {liveStatusError && (
                    <MessageStrip design="Negative" onClose={() => setLiveStatusError(null)} style={FLOATING_STRIP_STYLE}>
                        {liveStatusError}
                    </MessageStrip>
                )}

                {liveStatusInfo && (
                    <MessageStrip design="Information" onClose={() => setLiveStatusInfo(null)} style={FLOATING_STRIP_STYLE}>
                        {liveStatusInfo}
                    </MessageStrip>
                )}
            </AppLayout>
        </ImagePreviewProvider>
    );
}
