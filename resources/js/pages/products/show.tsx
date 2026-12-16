import { LocaleSwitchOverlay } from '@/components/locale-switch-overlay';
import { PRODUCT_STATUS_TAG_DESIGN, PRODUCT_TAG_DESIGN, ProductCard } from '@/components/product-card';
import { RouteTopProgressBar } from '@/components/route-top-progress-bar';
import { StorefrontSearch, type SearchableProduct } from '@/components/storefront-search';
import { StorefrontShellBar } from '@/components/storefront-shell-bar';
import { currency, productImageUrl, type IconType, type Product } from '@/data/products';
import { useResolvedAppearance } from '@/hooks/use-appearance';
import { useElementWidth } from '@/hooks/use-element-width';
import { useStorefrontWatcher } from '@/hooks/use-storefront-watcher';
import {
    absorbBentoGaps,
    assignBentoTones,
    computeBentoLayout,
    findBentoGaps,
    gridArea,
    packBento,
    scaleBentoItems,
    type BentoItem,
} from '@/lib/bento';
import { getCategoryIconName } from '@/lib/category-icon';
import { isProductStatus, PRODUCT_STATUS_CHIP_COLORS, PRODUCT_STATUS_LABEL_KEYS } from '@/lib/product-status';
import { useProductTagLabel } from '@/lib/product-tag';
import { sapIcon } from '@/lib/sap-icon';
import { youtubeEmbedUrl } from '@/lib/youtube';
import { Head, router } from '@inertiajs/react';
import '@ui5/webcomponents-icons/dist/customize.js';
import '@ui5/webcomponents-icons/dist/edit.js';
import '@ui5/webcomponents-icons/dist/money-bills.js';
import '@ui5/webcomponents-icons/dist/nav-back.js';
import '@ui5/webcomponents-icons/dist/palette.js';
import '@ui5/webcomponents-icons/dist/print.js';
import '@ui5/webcomponents-icons/dist/product.js';
import '@ui5/webcomponents-icons/dist/retail-store.js';
import '@ui5/webcomponents-icons/dist/sys-enter-2.js';
import '@ui5/webcomponents-icons/dist/tag.js';
import { Button, Tag, Icon as Ui5Icon } from '@ui5/webcomponents-react';
import { cloneElement, useLayoutEffect, useRef, useState, type CSSProperties } from 'react';
import { useTranslation } from 'react-i18next';
import styles from './show.module.css';

// The page-enter keyframe animation (plays once whenever this page mounts,
// i.e. every time Inertia navigates here) lives in show.module.css (.content).

type GridArea = { gridColumn: string; gridRow: string };
type CellType = 'hero' | 'spec' | 'product' | 'stat' | 'info' | 'feature' | 'highlights' | 'discount' | 'video';
type CellDef = { key: string; type: CellType; render: (area: GridArea) => React.ReactElement };

const cx = (...classes: Array<string | false | null | undefined>) => classes.filter(Boolean).join(' ');

const StorefrontIcon = sapIcon('retail-store');
const PaletteIcon = sapIcon('palette');
const TuneIcon = sapIcon('customize');

/** feature-highlight badge accents (was MUI success / info / secondary / warning) */
const FEATURE_ACCENTS = ['var(--sapPositiveColor)', 'var(--sapInformativeColor)', 'var(--sapAccentColor9)', 'var(--sapCriticalColor)'];

/** up to this many highlights get a tile each; more go into one list tile (a wall of one-line tiles otherwise) */
const MAX_SEPARATE_HIGHLIGHTS = 3;
/** above this many, the highlights list tile is wider and lists them in two columns */
const TWO_COLUMN_HIGHLIGHTS = 8;
/** spec values longer than this don't make good gap fillers (they'd only show a truncated sentence) */
const MAX_FILLER_VALUE_LENGTH = 40;

/** gives a tile its grey tone (.toneA / .toneB) and its React key */
function withTone(tile: React.ReactElement, tone: 0 | 1, key: string) {
    const el = tile as React.ReactElement<{ className?: string }>;
    return cloneElement(el, { key, className: cx(el.props.className, tone ? styles.toneB : styles.toneA) });
}

/** small icon + value + label tile, used both for real facts (brand/category/color) and for filling leftover grid gaps */
function factCell(area: GridArea, FactIcon: IconType, value: string, label: string, h = 2) {
    const compact = h <= 1;

    if (compact) {
        return (
            <div style={area} className={cx(styles.cell, styles.factCompact)}>
                <FactIcon fontSize="small" className={styles.factIcon} />
                <span className={cx(styles.factCompactValue, styles.noWrap)}>{value}</span>
            </div>
        );
    }

    return (
        <div style={area} className={cx(styles.cell, styles.fact)}>
            <FactIcon fontSize="medium" className={styles.factIcon} />
            <span className={cx(styles.factValue, styles.noWrap)}>{value}</span>
            <span className={cx(styles.factLabel, styles.noWrap)}>{label}</span>
        </div>
    );
}

export default function ProductShow({
    product,
    related,
    searchProducts = [],
}: {
    product: Product | null;
    related: Product[];
    /** Home's products — the shell-bar search looks only through these */
    searchProducts?: SearchableProduct[];
}) {
    const tagLabel = useProductTagLabel();
    const { t } = useTranslation();
    const { resolved: mode } = useResolvedAppearance();
    const [imageFailed, setImageFailed] = useState(false);
    const [search, setSearch] = useState('');
    const { ref: bentoRef, width: bentoWidth } = useElementWidth<HTMLDivElement>();
    // the highlights tile's natural height (px), measured from the rendered list: the text's real
    // wrapping is what sizes the tile — an estimate from character counts is way off for Thai
    const highlightsListRef = useRef<HTMLUListElement>(null);
    const [highlightsPx, setHighlightsPx] = useState<number | null>(null);
    useLayoutEffect(() => {
        const measure = () => {
            const list = highlightsListRef.current;
            const tile = list?.parentElement;
            const last = list?.lastElementChild;
            if (!list || !tile || !last) return;
            // from the tile's top to the last item's bottom (independent of the tile's current height:
            // the items pack at the top of the list), plus the bottom padding
            const bottom = last.getBoundingClientRect().bottom + list.scrollTop;
            const px = Math.ceil(bottom - tile.getBoundingClientRect().top + parseFloat(getComputedStyle(tile).paddingBottom));
            setHighlightsPx((prev) => (prev !== null && Math.abs(prev - px) <= 1 ? prev : px));
        };
        measure();
        document.fonts?.ready.then(measure);
    });

    useStorefrontWatcher(({ id, enabled }) => {
        if (id !== product?.id) return;
        if (!enabled) {
            router.visit('/');
        } else {
            router.reload({ only: ['product', 'related'] });
        }
    });

    // the same UI5 ShellBar as Home and the system's own header; search: products only —
    // a hit (or Enter → the first match) opens that product page directly
    const appBar = (
        <div className={styles.appBar}>
            <StorefrontShellBar searchField={<StorefrontSearch value={search} onChange={setSearch} products={searchProducts} />} />
        </div>
    );

    if (!product) {
        return (
            <div className={styles.root} data-mode={mode}>
                <Head title="ไม่พบสินค้า" />
                {appBar}

                <div className={styles.notFound}>
                    <span className={styles.notFoundTitle}>ไม่พบสินค้าที่คุณต้องการ</span>
                    <Button design="Transparent" icon="nav-back" onClick={() => router.visit('/')}>
                        {t('productDetail.backToHome')}
                    </Button>
                </div>

                <RouteTopProgressBar />
            </div>
        );
    }

    const Icon = product.icon ?? sapIcon(getCategoryIconName(product.category));

    const heroRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.hero)}>
            {!imageFailed && (
                <img src={productImageUrl(product)} alt="" aria-hidden="true" onError={() => setImageFailed(true)} className={styles.heroImage} />
            )}
            <div className={styles.heroBody}>
                <span className={styles.heroEyebrow}>
                    {product.brand} · {product.category}
                </span>
                <h1 className={cx(styles.heroTitle, styles.clamp2)}>{product.name}</h1>
                <p className={cx(styles.heroDescription, styles.clamp3)}>{product.description}</p>
                <div className={styles.heroChips}>
                    <span className={styles.glassChip}>{`SKU ${product.sku}`}</span>
                    {product.color && <span className={styles.glassChip}>{product.color}</span>}
                    {product.tag && (
                        <Tag className={styles.boldTag} design={product.tagColor ? PRODUCT_TAG_DESIGN[product.tagColor] : 'Neutral'} hideStateIcon>
                            {tagLabel(product)}
                        </Tag>
                    )}
                    {isProductStatus(product.status) && (
                        <Tag className={styles.boldTag} design={PRODUCT_STATUS_TAG_DESIGN[PRODUCT_STATUS_CHIP_COLORS[product.status]]} hideStateIcon>
                            {t(`catalog:${PRODUCT_STATUS_LABEL_KEYS[product.status]}`)}
                        </Tag>
                    )}
                </div>
            </div>
            <div className={styles.heroActions}>
                <Button design="Emphasized" icon="edit">
                    {t('productDetail.editInfo')}
                </Button>
                <Button icon="print">{t('productDetail.printInfo')}</Button>
            </div>
        </div>
    );

    const specRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.spec)}>
            <div className={styles.specHeader}>
                <Ui5Icon name="customize" className={styles.specHeaderIcon} />
                <span className={styles.specHeaderLabel}>{t('productDetail.specifications')}</span>
            </div>
            <div className={cx(styles.specTitle, styles.clamp2)}>{product.name}</div>
            <table className={styles.specTable}>
                <tbody>
                    {Object.entries(product.specs).map(([label, value]) => (
                        <tr key={label}>
                            <td className={styles.specLabel}>{label}</td>
                            <td className={styles.specValue}>{value}</td>
                        </tr>
                    ))}
                </tbody>
            </table>
        </div>
    );

    const productRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.photo)}>
            {product.tag && (
                <Tag className={styles.cornerTag} design={product.tagColor ? PRODUCT_TAG_DESIGN[product.tagColor] : 'Neutral'} hideStateIcon>
                    {tagLabel(product)}
                </Tag>
            )}
            <div className={styles.photoMedia}>
                {!imageFailed ? (
                    <img
                        src={productImageUrl(product)}
                        alt={product.name}
                        loading="lazy"
                        onError={() => setImageFailed(true)}
                        className={styles.photoImage}
                    />
                ) : (
                    <Icon className={styles.photoFallbackIcon} style={{ width: 80, height: 80 }} />
                )}
            </div>
            <div className={styles.photoCaption}>
                <span className={styles.photoSku}>{product.sku}</span>
                <span className={cx(styles.photoName, styles.clamp2)}>{product.name}</span>
            </div>
        </div>
    );

    // a YouTube link (attribute youtube_url) plays in YouTube's own player; anything else is a video file.
    // Both start on their own when the page opens and loop — muted, the only autoplay browsers allow.
    const youtubeEmbed = youtubeEmbedUrl(product.videoUrl, { autoplay: true, loop: true });
    // other links (not YouTube, not a video file) can't play in the tile — no tile then
    const hasVideo = Boolean(youtubeEmbed) || /\.(mp4|webm|ogv|ogg|mov|m4v)(\?|#|$)/i.test(product.videoUrl ?? '');
    const videoRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.video)}>
            {/* YouTube's player shows its own title bar — the label would cover it */}
            {!youtubeEmbed && <span className={styles.videoLabel}>วิดีโอสินค้า</span>}
            {youtubeEmbed ? (
                <iframe
                    src={youtubeEmbed}
                    title={`${product.name} — YouTube`}
                    allow="autoplay; accelerometer; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share"
                    allowFullScreen
                    referrerPolicy="strict-origin-when-cross-origin"
                    className={styles.videoElement}
                />
            ) : (
                <video src={product.videoUrl} controls autoPlay muted loop playsInline className={styles.videoElement} />
            )}
        </div>
    );

    const priceRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.stat)}>
            <Ui5Icon name="money-bills" className={styles.statIcon} />
            <span className={styles.statValue}>{currency(product.price)}</span>
            <span className={styles.statCaption}>ราคาต่อหน่วย</span>
        </div>
    );

    const packagingRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.stat)}>
            <Ui5Icon name="product" className={cx(styles.statIcon, styles.statIconMuted)} />
            <span className={styles.statValue}>
                {product.packQty}
                <span className={styles.statUnit}>
                    {product.packUnit}/{t('productDetail.carton')}
                </span>
            </span>
            <span className={styles.statCaption}>
                {t('productDetail.packSize')} {product.size}
            </span>
        </div>
    );

    const discountRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.stat)}>
            <Ui5Icon name="tag" className={cx(styles.statIcon, styles.discountIcon)} />
            <div className={styles.discountTitle}>ส่วนลดตามจำนวนสั่งซื้อ</div>
            <p className={cx(styles.discountNote, styles.clamp3)}>{product.discountNote}</p>
        </div>
    );

    const featureRender = (area: GridArea, index: number, highlight: string) => (
        <div style={area} className={cx(styles.cell, styles.feature)}>
            <div className={styles.featureBadge} style={{ '--accent': FEATURE_ACCENTS[index % FEATURE_ACCENTS.length] } as CSSProperties}>
                <Ui5Icon name="sys-enter-2" className={styles.featureIcon} />
            </div>
            <p className={cx(styles.featureText, styles.clamp4)}>{highlight}</p>
        </div>
    );

    // every highlight in one tile: a heading and a check-mark list (two columns when there are many)
    const highlightsTwoColumns = product.highlights.length > TWO_COLUMN_HIGHLIGHTS;
    const highlightsRender = (area: GridArea) => (
        <div style={area} className={cx(styles.cell, styles.highlights)}>
            <div className={styles.highlightsTitle}>
                <Ui5Icon name="sys-enter-2" className={styles.highlightsTitleIcon} />
                จุดเด่นสินค้า
            </div>
            <ul ref={highlightsListRef} className={cx(styles.highlightsList, highlightsTwoColumns && styles.highlightsListTwo)}>
                {product.highlights.map((highlight, index) => (
                    <li key={index} className={styles.highlightsItem}>
                        <span
                            className={styles.highlightsDot}
                            style={{ '--accent': FEATURE_ACCENTS[index % FEATURE_ACCENTS.length] } as CSSProperties}
                        >
                            <Ui5Icon name="sys-enter-2" className={styles.highlightsDotIcon} />
                        </span>
                        <span>{highlight}</span>
                    </li>
                ))}
            </ul>
        </div>
    );

    const cells: BentoItem<CellDef>[] = [];
    cells.push({ w: 8, h: 5, weight: 5, data: { key: 'hero', type: 'hero', render: heroRender } });

    if (Object.keys(product.specs).length > 0) {
        cells.push({ w: 4, h: 6, weight: 5, data: { key: 'spec', type: 'spec', render: specRender } });
    }

    cells.push({ w: 3, h: 4, weight: 4, data: { key: 'product-photo', type: 'product', render: productRender } });

    if (hasVideo) {
        cells.push({ w: 4, h: 6, weight: 4, data: { key: 'video', type: 'video', render: videoRender } });
    }

    if (product.canViewPricing !== false) {
        cells.push({ w: 3, h: 3, weight: 4, data: { key: 'price', type: 'stat', render: priceRender } });
    }
    if (product.canViewPackaging !== false) {
        cells.push({ w: 3, h: 3, weight: 4, data: { key: 'packaging', type: 'stat', render: packagingRender } });
    }
    cells.push({
        w: 2,
        h: 2,
        weight: 2,
        data: { key: 'brand', type: 'info', render: (area) => factCell(area, StorefrontIcon, product.brand, t('productDetail.brand')) },
    });
    cells.push({
        w: 2,
        h: 2,
        weight: 2,
        data: { key: 'category', type: 'info', render: (area) => factCell(area, Icon, product.category, t('productDetail.category')) },
    });

    if (product.color) {
        const color = product.color;
        cells.push({
            w: 2,
            h: 2,
            weight: 2,
            data: { key: 'color', type: 'info', render: (area) => factCell(area, PaletteIcon, color, 'สี') },
        });
    }

    if (product.discountNote) {
        cells.push({ w: 4, h: 3, weight: 3, data: { key: 'discount', type: 'discount', render: discountRender } });
    }

    const { cols, rowH } = computeBentoLayout(bentoWidth);
    const highlightCount = product.highlights.length;
    // the list tile's height in grid rows: the measured height once it has rendered at this width
    // (see highlightsPx), until then an estimate from how many lines each item's text wraps onto
    // (px figures follow show.module.css: 1rem padding, heading + gap, 14px text at line-height 1.4,
    // the 1.5rem check dot + gap, 0.625rem between rows)
    const highlightRows = (tileCols: number, max: number) => {
        if (highlightsPx !== null) return Math.max(2, Math.ceil(highlightsPx / rowH)); // no cap: the tile always fits its list
        const listCols = highlightsTwoColumns && bentoWidth >= 600 ? 2 : 1;
        const tilePx = (tileCols * bentoWidth) / cols;
        const textPx = (tilePx - 2 * 16 - (listCols - 1) * 24) / listCols - 34;
        const charsPerLine = Math.max(8, Math.floor(textPx / 7));
        const itemPx = (text: string) => Math.max(24, Math.ceil(text.length / charsPerLine) * 19.6);
        let listPx = 0;
        for (let i = 0; i < highlightCount; i += listCols) {
            listPx += Math.max(...product.highlights.slice(i, i + listCols).map(itemPx)) + (i > 0 ? 10 : 0);
        }
        return Math.min(max, Math.max(3, Math.ceil((listPx + 2 * 16 + 34) / rowH)));
    };
    if (highlightCount > MAX_SEPARATE_HIGHLIGHTS) {
        cells.push({
            // two columns: as wide as the hero (8) — it packs right under it, with no hole beside it
            // already clamped to the grid, so scaleBentoItems doesn't stretch the height it was sized for
            w: Math.min(highlightsTwoColumns ? 8 : 4, cols),
            h: highlightRows(Math.min(highlightsTwoColumns ? 8 : 4, cols), 8),
            weight: 4,
            data: { key: 'highlights', type: 'highlights', render: highlightsRender },
        });
    } else {
        product.highlights.forEach((highlight, index) => {
            cells.push({
                w: 3,
                h: 3,
                weight: 3,
                data: { key: `highlight-${index}`, type: 'feature', render: (area) => featureRender(area, index, highlight) },
            });
        });
    }

    // on phones (2 columns) the list tile spans the full width, in one column
    const narrowHeights: Partial<Record<CellType, number>> = {
        hero: 6,
        spec: 8,
        product: 5,
        video: 6,
        highlights: highlightRows(cols, 16),
    };
    const scaled = scaleBentoItems(cells, cols, (item) => narrowHeights[item.data.type]);
    const { placed: packed } = packBento(scaled, cols);
    const maxY = packed.reduce((m, p) => Math.max(m, p.y + p.h), 0);
    // tiles next to a hole grow into it, so the grid is filled with real tiles rather than blank ones
    const { placed, grid } = absorbBentoGaps(packed, cols, maxY);
    const gaps = findBentoGaps(grid, cols, maxY);
    // touching tiles get alternating grey tones (flat Fiori tiles, see .bento in show.module.css)
    const tones = assignBentoTones([...placed, ...gaps]);

    // gap fillers show short spec values, each at most once — once they run out, the remaining gaps
    // stay plain tiles (repeating the same value, or a truncated long text, read as a glitch)
    const fillerPool: { label: string; value: string }[] = Object.entries(product.specs)
        .map(([label, value]) => ({ label, value: String(value ?? '').trim() }))
        .filter((entry) => entry.value !== '' && entry.value.length <= MAX_FILLER_VALUE_LENGTH);

    return (
        <div className={styles.root} data-mode={mode}>
            <Head title={product.name} />
            {appBar}

            {/* Keyed by product id so clicking a related product (same page
                component, new props — no natural remount otherwise) still
                restarts the entrance animation instead of just snapping to
                the new content. */}
            <div key={product.id} className={styles.content}>
                <LocaleSwitchOverlay />
                <Button design="Transparent" icon="nav-back" className={styles.backButton} onClick={() => router.visit('/')}>
                    {t('productDetail.backToHome')}
                </Button>

                <div ref={bentoRef} className={styles.bento} style={{ gridTemplateColumns: `repeat(${cols}, 1fr)`, gridAutoRows: `${rowH}px` }}>
                    {placed.map((p, index) => withTone(p.data.render(gridArea(p.x, p.y, p.w, p.h)), tones[index], p.data.key))}
                    {gaps.map((g, index) =>
                        withTone(
                            index < fillerPool.length ? (
                                factCell(gridArea(g.x, g.y, g.w, g.h), TuneIcon, fillerPool[index].value, fillerPool[index].label, g.h)
                            ) : (
                                <div style={gridArea(g.x, g.y, g.w, g.h)} className={styles.cell} aria-hidden="true" />
                            ),
                            tones[placed.length + index],
                            `gap-${g.x}-${g.y}`,
                        ),
                    )}
                </div>

                {related.length > 0 && (
                    <div>
                        <h2 className={styles.relatedTitle}>สินค้าที่เกี่ยวข้อง</h2>
                        <div className={styles.relatedGrid}>
                            {related.map((item) => (
                                <ProductCard key={item.id} product={item} />
                            ))}
                        </div>
                    </div>
                )}
            </div>

            <RouteTopProgressBar />
        </div>
    );
}
