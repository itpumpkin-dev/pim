import { type Product } from '@/data/products';
import { trackEvent } from '@/lib/track-event';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/database.js';
import '@ui5/webcomponents-icons/dist/product.js';
import { SearchItem, SearchItemGroup, SearchMessageArea, ShellBarSearch } from '@ui5/webcomponents-react';
import { useMemo } from 'react';
import { useTranslation } from 'react-i18next';

import styles from './storefront-search.module.css';

// Most suggestions per group in the popup.
const SEARCH_MAX_CATEGORIES = 5;
const SEARCH_MAX_PRODUCTS = 8;

/** The fields the storefront search looks at — the product page gets only these (StorefrontController::searchIndex). */
export type SearchableProduct = Pick<Product, 'id' | 'sku' | 'name' | 'brand' | 'category'>;

/** Does a product match the (lower-cased, trimmed) search text? Name, SKU, brand, category. */
export function productMatchesSearch(product: SearchableProduct, query: string): boolean {
    return (
        product.name.toLowerCase().includes(query) ||
        product.sku.toLowerCase().includes(query) ||
        String(product.brand ?? '')
            .toLowerCase()
            .includes(query) ||
        product.category.toLowerCase().includes(query)
    );
}

interface StorefrontSearchProps {
    value: string;
    onChange: (value: string) => void;
    /** what Home shows — nothing else is searched, and nothing is fetched */
    products: SearchableProduct[];
    /** category suggestions — leave out to suggest products only */
    categories?: string[];
    /** a category suggestion was picked */
    onPickCategory?: (category: string) => void;
    /** Enter with no suggestion picked — leave out to open the first matching product */
    onSubmit?: (query: string) => void;
}

/**
 * Storefront shell-bar search (Fiori ShellBarSearch) for Home and the product
 * page. It only looks through the products / categories Home shows. A product
 * suggestion opens that product; a category suggestion is up to the page, and so
 * is Enter when `onSubmit` is given (otherwise Enter opens the first match).
 */
export function StorefrontSearch({ value, onChange, products, categories = [], onPickCategory, onSubmit }: StorefrontSearchProps) {
    const { t } = useTranslation('home');
    const query = value.trim().toLowerCase();

    const categoryHits = useMemo(
        () => (query ? categories.filter((c) => c.toLowerCase().includes(query)).slice(0, SEARCH_MAX_CATEGORIES) : []),
        [categories, query],
    );
    const productHits = useMemo(
        () => (query ? products.filter((p) => productMatchesSearch(p, query)).slice(0, SEARCH_MAX_PRODUCTS) : []),
        [products, query],
    );

    const showNoResults = query.length > 0 && categoryHits.length === 0 && productHits.length === 0;

    return (
        <div className={styles.slot}>
            <ShellBarSearch
                className={styles.search}
                value={value}
                noTypeahead
                showClearIcon
                placeholder={t('searchPlaceholder')}
                accessibleName={t('searchPlaceholder')}
                onInput={(e) => onChange(e.target.value)}
                onSearch={(e) => {
                    const item = (e.detail as { item?: HTMLElement } | undefined)?.item;
                    const category = item?.dataset.category;
                    const productId = item?.dataset.productId;
                    const openProduct = (id: number, productCategory: string | null) => {
                        trackEvent({ eventType: 'click', productId: id, category: productCategory });
                        onChange('');
                        router.visit(`/products/${id}`);
                    };
                    if (category) {
                        onPickCategory?.(category);
                    } else if (productId) {
                        openProduct(Number(productId), item?.dataset.productCategory ?? null);
                    } else if (onSubmit) {
                        onSubmit(value.trim());
                    } else if (productHits.length > 0) {
                        // no suggestion picked — straight to the best (first) match
                        openProduct(productHits[0].id, productHits[0].category);
                    }
                }}
                messageArea={showNoResults ? <SearchMessageArea text={t('noResults')} /> : undefined}
            >
                {categoryHits.length > 0 && (
                    <SearchItemGroup headerText={t('searchGroupCategories')}>
                        {categoryHits.map((category) => (
                            <SearchItem key={`c-${category}`} data-category={category} icon="database" text={category} />
                        ))}
                    </SearchItemGroup>
                )}
                {productHits.length > 0 && (
                    <SearchItemGroup headerText={t('searchGroupProducts')}>
                        {productHits.map((product) => (
                            <SearchItem
                                key={`p-${product.id}`}
                                data-product-id={String(product.id)}
                                data-product-category={product.category}
                                icon="product"
                                text={product.name}
                                description={[product.sku, product.category].filter(Boolean).join(' · ')}
                            />
                        ))}
                    </SearchItemGroup>
                )}
            </ShellBarSearch>
        </div>
    );
}
