import { type NavItem } from '@/types';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';

/**
 * The full sidebar nav tree (unfiltered by permission) — moved out of
 * app-sidebar.tsx so resources/js/components/shell-search.tsx can build its
 * "App suggestions" (jump straight to a menu page) from the exact same data
 * the sidebar itself renders (app-sidebar.tsx), instead of maintaining a second copy of this
 * tree that would drift out of sync with it.
 */
export function useMainNavItems(): NavItem[] {
    const { t } = useTranslation('nav');

    // Must be stable across renders that don't actually change translations:
    // filteredMainNavItems (useMemo below) depends on this array's identity,
    // and a second effect depends on filteredMainNavItems and unconditionally
    // calls setSelectedGroup — an unmemoized array here (a fresh literal every
    // render) makes that chain recompute and re-set state on every single
    // render, which is an unbounded render loop (surfaced as React's "Maximum
    // update depth exceeded", most visibly under the product edit page's
    // useTransition-driven re-render churn, but not actually specific to it).
    return useMemo(
        () => [
            {
                // Reachable by every signed-in user — the dashboard page
                // itself hides whatever the viewer has no permission for.
                title: t('dashboard'),
                url: '/dashboard',
                icon: 'home',
            },
            {
                title: t('catalog'),
                icon: 'course-book',
                items: [
                    {
                        title: t('products'),
                        items: [
                            {
                                title: t('products'),
                                url: '/catalog/products',
                                permission: ['products.list_products', 'work_grids.view_products'],
                                // ไม่ใช่แค่ item เฉยๆ — group นี้มีลูกตัวเดียวชื่อซ้ำกับตัวเอง
                                // เลยโดน unwrap() ใน app-sidebar.tsx ยุบทิ้ง เหลือแค่ item
                                // ตัวในนี้ตัวเดียวที่ render จริงที่ depth 0 — icon เลย
                                // ต้องมาอยู่ตรงนี้ ไม่ใช่ที่ wrapper ข้างบน (ซึ่งจะถูกทิ้งไป)
                                icon: 'product',
                            },
                        ],
                    },
                    {
                        title: t('workGrids'),
                        items: [
                            {
                                title: t('workGrids'),
                                url: '/catalog/work-grids',
                                permission: 'work_grids.list_work_grids',
                                // a one-child group like the one above: unwrapped, so the icon sits here
                                icon: 'task',
                            },
                        ],
                    },
                    {
                        title: t('master'),
                        // group นี้มีลูกหลายตัว (ไม่ได้โดน unwrap()) เลยยัง render เป็น
                        // node ของตัวเองที่ depth 0 จริงๆ — icon ใส่ตรงนี้ได้เลย
                        icon: 'database',
                        items: [
                            {
                                title: t('categories'),
                                url: '/catalog/categories',
                                permission: 'categories.list_categories',
                                // Otherwise these prefix-match this item too
                                // (they're routed under the Categories CRUD
                                // prefix) and both this item and the relevant
                                // มาร์เก็ตเพลส/จัดการ item would highlight as
                                // active at once — the per-platform mapping
                                // pages belong to มาสเตอร์ > มาร์เก็ตเพลส >
                                // {platform} now (its matchUrls claims them),
                                // marketplace-sync still belongs to จัดการ.
                                excludeUrls: [
                                    '/catalog/categories/marketplace-sync',
                                    '/catalog/categories/lazada-mapping',
                                    '/catalog/categories/shopee-mapping',
                                    '/catalog/categories/tiktok-mapping',
                                    '/catalog/categories/woocommerce-mapping',
                                ],
                            },
                            {
                                title: t('subCategories'),
                                url: '/catalog/subcategories',
                                permission: 'subcategories.list_subcategories',
                            },
                            {
                                title: t('productGroups'),
                                url: '/catalog/product-groups',
                                permission: 'product_groups.list_product_groups',
                            },
                            {
                                title: t('brands'),
                                url: '/catalog/brands',
                                permission: 'brands.list_brands',
                            },
                            {
                                title: t('unitsSellBuy'),
                                url: '/catalog/base-units',
                                permission: 'base_units.list_base_units',
                            },
                            {
                                title: t('points'),
                                url: '/catalog/points',
                                permission: 'points.list_points',
                            },
                            {
                                title: t('commissionGroups'),
                                url: '/catalog/commission-groups',
                                permission: 'commission_groups.list_commission_groups',
                            },
                            // {
                            //     title: t('rawMaterials'),
                            //     url: '/catalog/raw-materials',
                            //     permission: 'raw_materials.list_raw_materials',
                            // },
                            {
                                title: t('bom'),
                                url: '/catalog/bom',
                                permission: 'bom.list_bom',
                            },
                            {
                                title: t('businessTypes'),
                                url: '/catalog/business-types',
                                permission: 'business_types.list_business_types',
                            },
                            {
                                title: t('productGrades'),
                                url: '/catalog/product-grades',
                                permission: 'product_grades.list_product_grades',
                            },
                            {
                                // งานตั้งค่าข้อมูลด้านเวนเดอร์ — a group nested in มาสเตอร์: app-sidebar lifts it to its own
                                // item (SideNavigation has only 2 levels), shown indented and only while มาสเตอร์ is open
                                title: t('vendorGroup'),
                                icon: 'supplier', // the collapsed rail shows only icons
                                items: [
                                    {
                                        title: t('vendorCreate'),
                                        url: '/catalog/vendors',
                                        permission: 'vendors.list_vendors',
                                    },
                                    {
                                        title: t('vendorPaymentTypes'),
                                        url: '/catalog/vendor-payment-types',
                                        permission: 'vendor_payment_types.list_vendor_payment_types',
                                    },
                                    {
                                        title: t('vendorBusinessTypes'),
                                        url: '/catalog/vendor-business-types',
                                        permission: 'vendor_business_types.list_vendor_business_types',
                                    },
                                ],
                            },
                            {
                                title: t('currencies'),
                                url: '/catalog/currencies',
                                permission: 'currencies.list_currencies',
                            },
                            {
                                title: t('productTypes'),
                                url: '/catalog/product-types',
                                permission: 'product_types.list_product_types',
                            },
                        ],
                    },
                    {
                        // มาร์เก็ตเพลส — กลุ่มของตัวเอง (เดิมเป็นเมนูเดียวใต้มาสเตอร์ พาไปหน้ารวม /catalog/marketplace)
                        // หน้ารวม (/catalog/marketplace) / hub ต่อ platform ไม่มีเมนูของตัวเอง — ไฮไลต์
                        // "รายการสินค้า" (product master) ผ่าน matchUrls (prefix ที่สั้นที่สุด เมนูอื่นที่ยาวกว่าชนะเสมอ)
                        title: t('marketplace'),
                        icon: 'retail-store',
                        items: [
                            {
                                // "Marketplace Product Master" — every shop's listings, read-only (MarketplaceProductMasterController).
                                // ค้นหารายการสินค้า (listing-search: the binding list, the search of one product number
                                // and the drafts) has no menu item of its own — a button of this page opens it, so it
                                // highlights this item; so do the จับคู่สินค้า (product-matching) and จับคู่หมวดหมู่สินค้า
                                // (product-mapping) pages and the per-platform pages they open
                                title: t('marketplaceProductMaster'),
                                url: '/catalog/marketplace/product-master',
                                permission: 'marketplace.list_marketplace',
                                matchUrls: [
                                    '/catalog/marketplace',
                                    '/catalog/marketplace/listing-search',
                                    ...['shopee', 'lazada', 'tiktok', 'woocommerce'].flatMap((platform) => [
                                        `/catalog/marketplace/${platform}/products`,
                                        `/catalog/categories/${platform}-mapping`,
                                    ]),
                                ],
                            },
                            {
                                // ผูกหมวดหมู่สินค้า: every PIM product group with its category on each marketplace
                                // (MarketplaceCategoryBindingController)
                                title: t('marketplaceCategoryBinding'),
                                url: '/catalog/marketplace/category-binding',
                                permission: 'marketplace.list_marketplace',
                            },
                            {
                                // ผูกแอตทริบิวต์สินค้า: every PIM attribute with what it feeds on each marketplace
                                // (MarketplaceAttributeBindingController)
                                title: t('marketplaceAttributeBinding'),
                                url: '/catalog/marketplace/attribute-binding',
                                permission: 'marketplace.list_marketplace',
                            },
                            {
                                // the shops' sync state and the sync history (/listing-sync/history, matched by
                                // prefix) are tabs of one menu item — ListingSyncTabs
                                title: t('listingSync'),
                                url: '/catalog/marketplace/listing-sync',
                                permission: 'marketplace.list_marketplace',
                            },
                            {
                                // every push / deactivate / delete to a marketplace shop (MarketplacePushHistoryController)
                                title: t('pushHistory'),
                                url: '/catalog/marketplace/push-history',
                                permission: 'marketplace.list_marketplace',
                            },
                            {
                                // a shop's live products as the platform's own export file (MarketplaceExportController)
                                title: t('marketplaceExport'),
                                url: '/catalog/marketplace/export',
                                permission: 'marketplace.list_marketplace',
                            },
                            {
                                // shops and their marketplace connections, every platform (SalesPlatformController::connectionSettings —
                                // it shows only the platforms the user has marketplace_{platform}.list_marketplace_{platform} for)
                                title: t('marketplaceConnect'),
                                url: '/catalog/marketplace/connect',
                                permission: ['shopee', 'lazada', 'tiktok', 'woocommerce'].map(
                                    (platform) => `marketplace_${platform}.list_marketplace_${platform}`,
                                ),
                            },
                        ],
                    },
                    {
                        title: t('attributes'),
                        // 3 ลูก ไม่โดน unwrap() (ดูคอมเมนต์ที่ "หมวดหมู่หลัก" ด้านบน) —
                        // ยัง render เป็น node ของตัวเองที่ depth 0 จริง
                        icon: 'tag',
                        items: [
                            {
                                title: t('attributes'),
                                url: '/catalog/attributes',
                                // api-sources lives under /catalog/attributes/ but is its own nav entry
                                excludeUrls: ['/catalog/attributes/api-sources'],
                                permission: 'attributes.list_attributes',
                            },
                            {
                                title: t('attributeGroups'),
                                url: '/catalog/attributeGroups',
                                permission: 'attribute_groups.list_attribute_groups',
                            },
                            {
                                title: t('attributeFamilies'),
                                url: '/catalog/attributeFamilies',
                                permission: 'attribute_families.list_attribute_families',
                            },
                            {
                                title: t('productGroupFamilies'),
                                url: '/catalog/product-group-families',
                                permission: 'attribute_families.list_attribute_families',
                            },
                            {
                                title: t('familyBindings'),
                                url: '/catalog/family-bindings',
                                permission: 'attribute_families.list_attribute_families',
                            },
                            {
                                title: t('attributeApiSources'),
                                url: '/catalog/attributes/api-sources',
                                permission: 'attribute_api_sources.list_attribute_api_sources',
                            },
                        ],
                    },
                    {
                        title: t('management'),
                        items: [
                            {
                                // No single permission gates this hub — it's a
                                // launcher for missing-translations + the
                                // Categories/Brands marketplace-sync pages, each
                                // behind its own permission, and the page itself
                                // hides whichever tiles the user can't reach.
                                // The hub itself has its own permission
                                // (management.view_management), apart from
                                // products.list_products.
                                title: t('management'),
                                url: '/catalog/management',
                                permission: 'management.view_management',
                                // ลูกตัวเดียวชื่อซ้ำ wrapper — โดน unwrap() เหมือน "สินค้า"
                                // ด้านบน icon เลยต้องมาอยู่ตรงนี้แทน
                                icon: 'action-settings',
                                // Neither of these has its own sidebar/tab entry
                                // (product-translations is a Management-hub card;
                                // marketplace-sync is only reachable via the
                                // back-link on each platform's มาสเตอร์ > มาร์เก็ตเพลส
                                // > {platform} mapping page now) — without this,
                                // visiting one directly leaves no sidebar item
                                // matching its URL, so findActiveGroup falls back
                                // to Dashboard and the whole secondary sidebar
                                // collapses instead of staying on "จัดการ".
                                matchUrls: ['/catalog/product-translations', '/catalog/categories/marketplace-sync'],
                            },
                        ],
                    },
                ],
            },
            {
                title: t('importExport'),
                icon: 'direction-arrows',
                items: [
                    {
                        title: t('imports'),
                        url: '/import-export/imports',
                        permission: 'import_configs.list_import_configs',
                        icon: 'download-from-cloud',
                    },
                    {
                        title: t('exports'),
                        url: '/import-export/exports',
                        permission: 'export_configs.list_export_configs',
                        icon: 'upload-to-cloud',
                    },
                    {
                        title: t('jobTracker'),
                        url: '/import-export/jobs',
                        permission: 'job_trackers.list_job_trackers',
                        icon: 'task',
                    },
                ],
            },
            {
                title: t('system'),
                icon: 'settings',
                items: [
                    {
                        // One entry for the Channels / Sales Platforms pages and
                        // the Shopee / Lazada / TikTok Access Token + WooCommerce
                        // Connection pages — a card page that links to each.
                        title: t('marketplaceSettings'),
                        url: '/catalog/marketplace-settings',
                        matchUrls: ['/catalog/channels', '/catalog/sales-platforms', '/catalog/marketplace-connections'],
                        permission: ['channels.list_channels', 'marketplace_connections.list_marketplace_connections'],
                        icon: 'retail-store',
                    },
                    {
                        title: t('users'),
                        url: '/system/user',
                        permission: 'users.list_users',
                        icon: 'employee',
                    },
                    {
                        title: t('userGroups'),
                        url: '/system/userGroup',
                        permission: 'user_groups.list_user_groups',
                        icon: 'group',
                    },
                    // {
                    //     title: t('departments'),
                    //     url: '/system/department',
                    //     permission: 'departments.list_departments',
                    //     icon: 'building',
                    // },
                    // {
                    //     title: t('jobPositions'),
                    //     url: '/system/jobPosition',
                    //     permission: 'job_positions.list_job_positions',
                    //     icon: 'badge',
                    // },
                    {
                        title: t('roles'),
                        url: '/system/roles',
                        permission: 'roles.list_roles',
                        icon: 'role',
                    },
                    {
                        title: t('locales'),
                        url: '/system/locales',
                        permission: 'locales.list_locales',
                        icon: 'globe',
                    },
                    {
                        title: t('translationProviders'),
                        url: '/system/translationProviders',
                        permission: 'translation_providers.list_translation_providers',
                        icon: 'translate',
                    },
                    {
                        title: t('activityLogs'),
                        url: '/system/activity-logs',
                        permission: 'activity_logs.list_activity_logs',
                        icon: 'history',
                    },
                    {
                        title: t('queueMonitor'),
                        url: '/system/queue',
                        permission: 'queue_jobs.list_queue_jobs',
                        icon: 'process',
                    },
                ],
            },
        ],
        [t],
    );
}

/**
 * Same permission filter AppSidebar's `filteredMainNavItems` applies — pulled
 * out so shell-search.tsx's "App suggestions" only ever offer pages the
 * viewer can actually reach (it never renders a page it filtered out).
 */
export function filterNavItemsByPermission(items: NavItem[], permissions: string[]): NavItem[] {
    return items
        .filter(
            (item) =>
                !item.permission ||
                (Array.isArray(item.permission) ? item.permission.some((p) => permissions.includes(p)) : permissions.includes(item.permission)),
        )
        .map((item) => ({
            ...item,
            items: item.items ? filterNavItemsByPermission(item.items, permissions) : undefined,
        }))
        .filter((item) => !item.items || item.items.length > 0);
}

/** One reachable page, flattened out of the nav tree for shell-search.tsx. */
export interface FlatNavItem {
    title: string;
    url: string;
    /** breadcrumb of the group titles above this page, e.g. ["Catalog", "Master"] */
    path: string[];
}

/**
 * Flattens the (already permission-filtered) nav tree down to just its leaf
 * pages (nodes with a `url`) — group-only nodes (Catalog, Master, ...) don't
 * have a page of their own to jump to, so they're dropped, but their titles
 * still ride along as each leaf's `path` for the suggestion list to show
 * ("หมวดหมู่ — Catalog > Master").
 */
export function flattenNavItems(items: NavItem[], path: string[] = []): FlatNavItem[] {
    return items.flatMap((item) => {
        const children = item.items ?? [];
        if (children.length === 0) {
            return item.url ? [{ title: item.title, url: item.url, path }] : [];
        }
        return flattenNavItems(children, [...path, item.title]);
    });
}
