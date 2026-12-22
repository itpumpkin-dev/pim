import { formatDateTime } from '@/lib/format';
import { router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/decline.js';
import '@ui5/webcomponents-icons/dist/search.js';
import {
    Bar,
    BusyIndicator,
    Button,
    Dialog,
    Icon,
    Input,
    Label,
    Link,
    MessageStrip,
    Option,
    SegmentedButton,
    SegmentedButtonItem,
    Select,
    SuggestionItem,
    Tag,
    Text,
} from '@ui5/webcomponents-react';
import '@ui5/webcomponents/dist/features/InputSuggestions.js';
import { useEffect, useState } from 'react';
import { useTranslation } from 'react-i18next';

import { PlatformBadge, type Platform } from '../marketplace/listing-sync-ui';

const BASE = '/catalog/online-products/new';

interface Shop {
    id: number;
    name: string;
    platform: Platform;
    platform_label: string;
}
interface Draft {
    id: number;
    sku: string | null;
    name: string | null;
    platform: Platform;
    platform_label: string;
    shop: string | null;
    updated_by: string | null;
    updated_at: string | null;
}
interface Pick {
    id: number;
    code: string;
    name: string;
    listed?: boolean;
    draft_id?: number | null;
    configurable?: boolean;
    disabled?: boolean;
}
interface Options {
    shops: Shop[];
    drafts: Draft[];
}

function useOptions(open: boolean) {
    const [options, setOptions] = useState<Options | null>(null);
    useEffect(() => {
        if (!open) return;
        fetch(`${BASE}/options`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : { shops: [], drafts: [] }))
            .then(setOptions)
            .catch(() => setOptions({ shops: [], drafts: [] }));
    }, [open]);
    return options;
}

const pickLabel = (p: Pick) => (p.code ? `${p.code} — ${p.name}` : p.name);

/**
 * One searched pick (lookup endpoint): suggestions while typing, the pick shown with a clear button.
 * Categories / brands list even before typing (on focus).
 */
function SearchPick({
    id,
    label,
    type,
    shopId,
    value,
    onChange,
    minChars,
    error,
    note,
}: {
    id: string;
    label: string;
    type: 'product' | 'category' | 'brand';
    shopId: number | null;
    value: Pick | null;
    onChange: (p: Pick | null) => void;
    minChars: number;
    error?: string;
    note?: (p: Pick) => string | null;
}) {
    const { t } = useTranslation('catalog');
    const [query, setQuery] = useState('');
    const [focused, setFocused] = useState(false);
    const [results, setResults] = useState<Pick[]>([]);
    const [loading, setLoading] = useState(false);

    useEffect(() => {
        if (!shopId || !focused || query.trim().length < minChars) {
            setResults([]);
            return;
        }
        setLoading(true);
        const timer = setTimeout(() => {
            const params = new URLSearchParams({ type, shop_id: String(shopId), q: query });
            fetch(`${BASE}/lookup?${params}`, { headers: { Accept: 'application/json' } })
                .then((r) => (r.ok ? r.json() : []))
                .then((d: Pick[]) => setResults(d))
                .catch(() => setResults([]))
                .finally(() => setLoading(false));
        }, 250);
        return () => clearTimeout(timer);
    }, [query, focused, shopId, type, minChars]);

    return (
        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
            <Label required for={id}>
                {label}
            </Label>
            {value ? (
                <div
                    style={{
                        display: 'flex',
                        alignItems: 'center',
                        justifyContent: 'space-between',
                        gap: '0.5rem',
                        border: '1px solid var(--sapField_BorderColor)',
                        borderRadius: 'var(--sapField_BorderCornerRadius)',
                        padding: '0.25rem 0.25rem 0.25rem 0.75rem',
                        minHeight: '2.25rem',
                    }}
                >
                    <Text>{pickLabel(value)}</Text>
                    <Button
                        design="Transparent"
                        icon="decline"
                        tooltip={t('onlineProduct.new.clear')}
                        accessibleName={t('onlineProduct.new.clear')}
                        onClick={() => onChange(null)}
                    />
                </div>
            ) : (
                <Input
                    id={id}
                    style={{ width: '100%' }}
                    showSuggestions
                    disabled={!shopId}
                    value={query}
                    valueState={error ? 'Negative' : 'None'}
                    placeholder={t(type === 'product' ? 'onlineProduct.new.searchProduct' : 'onlineProduct.new.search')}
                    icon={loading ? <BusyIndicator active size="S" delay={0} /> : <Icon name="search" />}
                    onFocus={() => setFocused(true)}
                    onInput={(e) => setQuery(e.target.value ?? '')}
                    onChange={(e) => {
                        const picked = results.find((r) => pickLabel(r) === e.target.value);
                        if (picked && !picked.listed) {
                            onChange(picked);
                            setQuery('');
                            setResults([]);
                        }
                    }}
                >
                    {results.map((r) => (
                        <SuggestionItem key={r.id} text={pickLabel(r)} additionalText={note?.(r) ?? undefined} />
                    ))}
                </Input>
            )}
            {error && <Text style={{ color: 'var(--sapNegativeTextColor)', fontSize: 'var(--sapFontSmallSize)' }}>{error}</Text>}
        </div>
    );
}

/**
 * The E-Commerce work grid's "สร้างสินค้า": a product not on a shop yet — shop, รหัสสินค้า (a PIM
 * product), หมวดหมู่ and แบรนด์ (PIM ones bound to the shop's platform) — kept as a draft, then
 * its edit page (OnlineProductCreateController).
 */
export function CreateListingDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
    const { t } = useTranslation('catalog');
    const options = useOptions(open);
    const [platform, setPlatform] = useState<Platform | null>(null);
    const [shopId, setShopId] = useState<number | null>(null);
    const [product, setProduct] = useState<Pick | null>(null);
    const [category, setCategory] = useState<Pick | null>(null);
    const [brand, setBrand] = useState<Pick | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [saving, setSaving] = useState(false);
    const [boundOpen, setBoundOpen] = useState(false);
    const shop = options?.shops.find((s) => s.id === shopId) ?? null;
    // the platforms the user may create on, in the order the shops come
    const platforms = Array.from(new Map((options?.shops ?? []).map((s) => [s.platform, s.platform_label])).entries());
    const platformShops = (options?.shops ?? []).filter((s) => s.platform === platform);

    // a new shop: what was picked for the last one may not hold there
    const resetPicks = () => {
        setProduct(null);
        setCategory(null);
        setBrand(null);
        setErrors({});
    };
    const choosePlatform = (next: Platform | null) => {
        setPlatform(next);
        const shops = (options?.shops ?? []).filter((s) => s.platform === next);
        // one shop on the platform: it is the one
        setShopId(shops.length === 1 ? shops[0].id : null);
        resetPicks();
    };

    // only one platform to create on: picked already
    useEffect(() => {
        if (open && options && !platform && platforms.length === 1) choosePlatform(platforms[0][0]);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [open, options]);

    useEffect(() => {
        if (open) return;
        setPlatform(null);
        setShopId(null);
        setProduct(null);
        setCategory(null);
        setBrand(null);
        setErrors({});
    }, [open]);

    // the product's own category / brand, where bound to the shop's platform
    const pickProduct = (p: Pick | null) => {
        setProduct(p);
        if (!p || !shopId) return;
        if (p.draft_id) {
            router.visit(`${BASE}/${p.draft_id}/edit`);
            return;
        }
        fetch(`${BASE}/suggest?${new URLSearchParams({ shop_id: String(shopId), product_id: String(p.id) })}`, {
            headers: { Accept: 'application/json' },
        })
            .then((r) => (r.ok ? r.json() : null))
            .then((s: { category: Pick | null; brand: Pick | null } | null) => {
                if (s?.category) setCategory((c) => c ?? s.category);
                if (s?.brand) setBrand((b) => b ?? s.brand);
            })
            .catch(() => undefined);
    };

    const save = () => {
        if (!shopId || !product || !category || !brand) return;
        setSaving(true);
        router.post(
            BASE,
            { shop_id: shopId, product_id: product.id, category_id: category.id, brand_id: brand.id },
            {
                onError: (e) => setErrors(e),
                onFinish: () => setSaving(false),
            },
        );
    };

    const productNote = (p: Pick) =>
        p.listed
            ? t('onlineProduct.new.listed')
            : p.draft_id
              ? t('onlineProduct.new.hasDraft')
              : p.configurable
                ? t('onlineProduct.new.configurable')
                : p.disabled
                  ? t('onlineProduct.new.disabled')
                  : null;

    return (
        <>
            <Dialog
                open={open}
                headerText={t('onlineProduct.new.title')}
                onClose={onClose}
                style={{ width: '36rem' }}
                footer={
                    <Bar
                        design="Footer"
                        endContent={
                            <>
                                <Button
                                    design="Emphasized"
                                    onClick={save}
                                    disabled={saving || !shopId || !product || !category || !brand}
                                    loading={saving}
                                    loadingDelay={0}
                                >
                                    {t('onlineProduct.new.create')}
                                </Button>
                                <Button design="Transparent" onClick={onClose}>
                                    {t('onlineProduct.cancel')}
                                </Button>
                            </>
                        }
                    />
                }
            >
                {!options ? (
                    <BusyIndicator active style={{ width: '100%', padding: '2rem 0' }} />
                ) : options.shops.length === 0 ? (
                    <MessageStrip design="Information" hideCloseButton>
                        {t('onlineProduct.new.noShops')}
                    </MessageStrip>
                ) : (
                    <div style={{ display: 'flex', flexDirection: 'column', gap: '1rem', padding: '0.5rem 0' }}>
                        <Text style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                            {t('onlineProduct.new.help')}
                        </Text>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                            <Label required for="new-listing-platform">
                                {t('onlineProduct.platform')}
                            </Label>
                            <Select
                                id="new-listing-platform"
                                style={{ width: '100%' }}
                                value={platform ?? ''}
                                onChange={(e) => choosePlatform((e.detail.selectedOption.value as Platform) || null)}
                            >
                                {!platform && <Option value="">{t('onlineProduct.new.pickPlatform')}</Option>}
                                {platforms.map(([key, label]) => (
                                    <Option key={key} value={key}>
                                        {label}
                                    </Option>
                                ))}
                            </Select>
                        </div>
                        <div style={{ display: 'flex', flexDirection: 'column', gap: '0.25rem' }}>
                            <Label required for="new-listing-shop">
                                {t('onlineProduct.shop')}
                            </Label>
                            <Select
                                id="new-listing-shop"
                                style={{ width: '100%' }}
                                disabled={!platform}
                                value={shopId ? String(shopId) : ''}
                                onChange={(e) => {
                                    setShopId(Number(e.detail.selectedOption.value) || null);
                                    resetPicks();
                                }}
                            >
                                {!shopId && (
                                    <Option value="">{t(platform ? 'onlineProduct.new.pickShop' : 'onlineProduct.new.pickPlatformFirst')}</Option>
                                )}
                                {platformShops.map((s) => (
                                    <Option key={s.id} value={String(s.id)}>
                                        {s.name}
                                    </Option>
                                ))}
                            </Select>
                            {errors.shop_id && <Text style={{ color: 'var(--sapNegativeTextColor)' }}>{errors.shop_id}</Text>}
                        </div>
                        <SearchPick
                            id="new-listing-product"
                            label={t('onlineProduct.new.product')}
                            type="product"
                            shopId={shopId}
                            value={product}
                            onChange={pickProduct}
                            minChars={2}
                            error={errors.product_id}
                            note={productNote}
                        />
                        <SearchPick
                            id="new-listing-category"
                            label={t('onlineProduct.new.category')}
                            type="category"
                            shopId={shopId}
                            value={category}
                            onChange={setCategory}
                            minChars={0}
                            error={errors.category_id}
                        />
                        <SearchPick
                            id="new-listing-brand"
                            label={t('onlineProduct.new.brand')}
                            type="brand"
                            shopId={shopId}
                            value={brand}
                            onChange={setBrand}
                            minChars={0}
                            error={errors.brand_id}
                        />
                        {shop && (
                            <div style={{ display: 'flex', alignItems: 'baseline', gap: '0.5rem', flexWrap: 'wrap' }}>
                                <Text style={{ color: 'var(--sapContent_LabelColor)', fontSize: 'var(--sapFontSmallSize)' }}>
                                    {t('onlineProduct.new.boundOnly', { platform: shop.platform_label })}
                                </Text>
                                <Link style={{ fontSize: 'var(--sapFontSmallSize)' }} onClick={() => setBoundOpen(true)}>
                                    {t('onlineProduct.new.boundLink')}
                                </Link>
                            </div>
                        )}
                    </div>
                )}
            </Dialog>
            <BoundInfoDialog shop={boundOpen ? shop : null} onClose={() => setBoundOpen(false)} />
        </>
    );
}

/** the new products' drafts not sent yet, on the shops the user may create on */
export function NewDraftsDialog({ open, onClose }: { open: boolean; onClose: () => void }) {
    const { t } = useTranslation('catalog');
    const options = useOptions(open);
    return (
        <Dialog
            open={open}
            headerText={t('onlineProduct.new.draftsTitle')}
            onClose={onClose}
            style={{ width: '44rem' }}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <Button design="Transparent" onClick={onClose}>
                            {t('onlineProduct.new.close')}
                        </Button>
                    }
                />
            }
        >
            {!options ? (
                <BusyIndicator active style={{ width: '100%', padding: '2rem 0' }} />
            ) : options.drafts.length === 0 ? (
                <Text style={{ color: 'var(--sapContent_LabelColor)', padding: '1rem 0', display: 'block' }}>{t('onlineProduct.new.noDrafts')}</Text>
            ) : (
                <div style={{ display: 'flex', flexDirection: 'column' }}>
                    {options.drafts.map((d) => (
                        <div
                            key={d.id}
                            style={{
                                display: 'flex',
                                alignItems: 'center',
                                gap: '0.75rem',
                                padding: '0.625rem 0',
                                borderBottom: '1px solid var(--sapList_BorderColor)',
                            }}
                        >
                            <PlatformBadge platform={d.platform} label={d.platform_label} />
                            <div style={{ display: 'flex', flexDirection: 'column', minWidth: 0, flex: 1 }}>
                                <Link href={`${BASE}/${d.id}/edit`} onClick={(e) => (e.preventDefault(), router.visit(`${BASE}/${d.id}/edit`))}>
                                    {d.sku ?? '-'}
                                </Link>
                                <Text style={{ fontSize: 'var(--sapFontSmallSize)' }} maxLines={1}>
                                    {d.name ?? ''}
                                </Text>
                            </div>
                            <Tag design="Neutral" hideStateIcon>
                                {d.shop ?? '-'}
                            </Tag>
                            <Text style={{ fontSize: 'var(--sapFontSmallSize)', color: 'var(--sapContent_LabelColor)', whiteSpace: 'nowrap' }}>
                                {d.updated_at ? formatDateTime(d.updated_at) : ''}
                                {d.updated_by ? ` · ${d.updated_by}` : ''}
                            </Text>
                        </div>
                    ))}
                </div>
            )}
        </Dialog>
    );
}

interface BoundRow {
    code: string;
    name: string;
    platform: string;
}

/** the create dialog's "which are bound": every PIM category / brand bound to the shop's platform, and what to there */
function BoundInfoDialog({ shop, onClose }: { shop: Shop | null; onClose: () => void }) {
    const { t } = useTranslation('catalog');
    const [data, setData] = useState<{ categories: BoundRow[]; brands: BoundRow[] } | null>(null);
    const [tab, setTab] = useState<'categories' | 'brands'>('categories');
    const [query, setQuery] = useState('');
    const shopId = shop?.id;

    useEffect(() => {
        if (!shopId) return;
        setData(null);
        setQuery('');
        fetch(`${BASE}/bound?${new URLSearchParams({ shop_id: String(shopId) })}`, { headers: { Accept: 'application/json' } })
            .then((r) => (r.ok ? r.json() : { categories: [], brands: [] }))
            .then(setData)
            .catch(() => setData({ categories: [], brands: [] }));
    }, [shopId]);

    const q = query.trim().toLowerCase();
    const rows = (data?.[tab] ?? []).filter((r) => q === '' || `${r.code} ${r.name} ${r.platform}`.toLowerCase().includes(q));
    const cell = { padding: '0.5rem 0.75rem', borderBottom: '1px solid var(--sapList_BorderColor)', verticalAlign: 'top' } as const;

    return (
        <Dialog
            open={!!shop}
            headerText={t('onlineProduct.new.boundTitle', { platform: shop?.platform_label ?? '' })}
            onClose={onClose}
            style={{ width: '48rem' }}
            footer={
                <Bar
                    design="Footer"
                    endContent={
                        <Button design="Transparent" onClick={onClose}>
                            {t('onlineProduct.new.close')}
                        </Button>
                    }
                />
            }
        >
            <div style={{ display: 'flex', flexDirection: 'column', gap: '0.75rem', padding: '0.5rem 0' }}>
                <MessageStrip design="Information" hideCloseButton>
                    {t('onlineProduct.new.boundHelp', { platform: shop?.platform_label ?? '' })}
                </MessageStrip>
                <div style={{ display: 'flex', gap: '0.75rem', alignItems: 'center', flexWrap: 'wrap' }}>
                    <SegmentedButton
                        accessibleName={t('onlineProduct.new.boundTitle', { platform: shop?.platform_label ?? '' })}
                        onSelectionChange={(e) => {
                            const v = (e.detail.selectedItems[0] as HTMLElement | undefined)?.dataset.value;
                            if (v === 'categories' || v === 'brands') setTab(v);
                        }}
                    >
                        <SegmentedButtonItem data-value="categories" selected={tab === 'categories'}>
                            {t('onlineProduct.new.boundCategories', { count: data?.categories.length ?? 0 })}
                        </SegmentedButtonItem>
                        <SegmentedButtonItem data-value="brands" selected={tab === 'brands'}>
                            {t('onlineProduct.new.boundBrands', { count: data?.brands.length ?? 0 })}
                        </SegmentedButtonItem>
                    </SegmentedButton>
                    <Input
                        style={{ flex: 1, minWidth: '12rem' }}
                        value={query}
                        placeholder={t('onlineProduct.new.search')}
                        icon={<Icon name="search" />}
                        onInput={(e) => setQuery(e.target.value ?? '')}
                    />
                </div>
                {!data ? (
                    <BusyIndicator active style={{ width: '100%', padding: '2rem 0' }} />
                ) : rows.length === 0 ? (
                    <Text style={{ color: 'var(--sapContent_LabelColor)', padding: '1rem 0', display: 'block' }}>
                        {t('onlineProduct.new.boundNone')}
                    </Text>
                ) : (
                    <div style={{ maxHeight: '24rem', overflowY: 'auto', border: '1px solid var(--sapList_BorderColor)' }}>
                        <table style={{ width: '100%', borderCollapse: 'collapse', fontSize: 'var(--sapFontSize)' }}>
                            <thead style={{ position: 'sticky', top: 0, background: 'var(--sapList_HeaderBackground)' }}>
                                <tr>
                                    <th style={{ ...cell, textAlign: 'start', width: '9rem' }}>{t('onlineProduct.new.boundCode')}</th>
                                    <th style={{ ...cell, textAlign: 'start' }}>{t('onlineProduct.new.boundPim')}</th>
                                    <th style={{ ...cell, textAlign: 'start' }}>
                                        {t('onlineProduct.new.boundOn', { platform: shop?.platform_label ?? '' })}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map((r) => (
                                    <tr key={`${r.code}-${r.platform}`}>
                                        <td style={cell}>{r.code}</td>
                                        <td style={cell}>{r.name}</td>
                                        <td style={cell}>{r.platform}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
            </div>
        </Dialog>
    );
}
