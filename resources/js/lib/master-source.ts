/**
 * The page that manages each catalog Master an attribute can mirror (attributes.master_source,
 * MasterAttributeOptionSync::SOURCES) — a bound attribute's options are edited there only.
 */
export const MASTER_SOURCE_URL: Record<string, string> = {
    categories: '/catalog/categories',
    subcategories: '/catalog/subcategories',
    product_groups: '/catalog/product-groups',
    points: '/catalog/points',
    commission_groups: '/catalog/commission-groups',
    business_types: '/catalog/business-types',
    vendors: '/catalog/vendors',
    currencies: '/catalog/currencies',
    product_types: '/catalog/product-types',
    base_units: '/catalog/base-units',
    brands: '/catalog/brands',
    product_grades: '/catalog/product-grades',
};

export const masterSourceUrl = (key: string | null | undefined): string | null => (key ? (MASTER_SOURCE_URL[key] ?? null) : null);
