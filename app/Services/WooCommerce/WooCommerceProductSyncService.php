<?php

namespace App\Services\WooCommerce;

use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Models\Brand;
use App\Models\WooCommerceAttributeMapping;
use App\Models\WooCommerceBrand;
use App\Models\WooCommerceCategory;
use App\Services\Marketplace\PreviewsPayload;
use App\Services\Marketplace\ResolvesProductAttributeValues;
use App\Services\WooCommerce\WooCommerceApiException;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orchestrates pushing one product to the WooCommerce store — mirrors
 * LazadaProductSyncService/ShopeeProductSyncService's shape (same
 * buildPayload()/push()/deactivate()/checkLiveStatus() signatures, called
 * polymorphically by SyncProductToMarketplaceJob), but simpler than both on
 * three points specific to WooCommerce's own API:
 *
 * 1. No CDN image upload step — WooCommerce's `images[].src` accepts a plain
 *    URL and fetches it itself (confirmed reachable: the WooCommerce site's
 *    server can reach this app's storage URLs directly over the internal
 *    network). Unlike Lazada/Shopee, which both reject external image URLs.
 * 2. No live mandatory-field schema check — WooCommerce has no per-category
 *    required-attribute concept the way Lazada/Shopee do. Category itself
 *    IS required, though — not by WooCommerce's own API, but by this app
 *    (see resolveWooCommerceCategoryId()), for consistency with the other
 *    three platforms' per-product override.
 * 3. Create-vs-update is decided by asking WooCommerce directly by SKU
 *    (findProductBySku(), same as Lazada) rather than trusting a locally
 *    cached platform_item_id (Shopee's approach, forced by Shopee having no
 *    find-by-SKU endpoint) — WooCommerce's `sku` filter is an exact match,
 *    so there's no reason to prefer a cache that could go stale.
 *
 * No per-shop WooCommerceSellerAccount model exists — see forShop() below.
 *
 * Video, ADDED 2026-08-22: unlike TikTok/Lazada/Shopee (which each have a
 * real video-upload API), WooCommerce's REST product resource has no native
 * video field at all — pushed instead as `meta_data[key=youtube_url]` (see
 * buildPayload()), the same meta key WooCommerceExporter's separate CSV
 * export flow already uses for this attribute, so a theme/plugin already
 * reading that key works the same regardless of which flow wrote it.
 */
class WooCommerceProductSyncService
{
    use PreviewsPayload;
    use ResolvesProductAttributeValues;

    public function __construct(private readonly WooCommerceClient $client)
    {
    }

    private bool $contentOnly = false;

    /**
     * The next push() updates the listing already on the platform only (never creates one) and
     * leaves its stock and status (draft / private / publish) as they are — the E-Commerce work grid's push (EcommercePush).
     */
    public function contentOnly(): static
    {
        $this->contentOnly = true;

        return $this;
    }

    /**
     * The client calls the WooCommerce site the shop points at (several sites can be connected —
     * WooCommerceCredentials::forShop()). $shop is also used for channel_id scoping in buildPayload().
     */
    public static function forShop(SalesPlatformShop $shop): self
    {
        return new self(WooCommerceClient::forShop($shop));
    }

    /**
     * Gathers our own data into WooCommerce's product payload shape.
     * Read-only — safe to call any time for inspection. Category is now
     * required, same as Shopee/Lazada/TikTok (CHANGED 2026-08-26 — this used
     * to send every PIM category the product was assigned to that had a
     * woocommerce_category_id mapping, never blocking on an empty one,
     * since WooCommerce natively supports multiple categories per product.
     * That's still technically true of WooCommerce's API, but this app now
     * resolves to a single category per product — see
     * resolveWooCommerceCategoryId() — for consistency with the other three
     * platforms' per-product override, at the cost of that native
     * multi-category flexibility).
     */
    public function buildPayload(Product $product, SalesPlatformShop $shop): array
    {
        // every id in the payload comes from the shop's own site's mappings (sites are separate stores)
        $siteId = $shop->woocommerce_site_id;
        if (! $siteId) {
            throw new RuntimeException("Shop '{$shop->name}' has no WooCommerce site — choose one on the WooCommerce Connection page.");
        }

        return WooCommerceSiteContext::using($siteId, fn () => $this->buildSitePayload($product, $shop, $siteId));
    }

    private function buildSitePayload(Product $product, SalesPlatformShop $shop, int $siteId): array
    {
        $mappings = WooCommerceAttributeMapping::with('attribute', 'wooCommerceAttribute')->orderBy('sort_order')->get();

        $name = $this->resolveMappedField($mappings, 'name', $product, $shop->channel_id, localeCode: 'th');
        $price = $this->resolveMappedField($mappings, 'price', $product, $shop->channel_id, localeCode: 'th');
        // ทั้งแกลเลอรี (pgallery → fallback pimage) เหมือน Lazada/Shopee/TikTok — เดิมส่งแค่รูปเดียวจาก field
        // 'image' ที่จับคู่ไว้; ถ้าจับคู่ field นั้นไว้ยังเป็นรูปหลัก (ลำดับแรก) เหมือนเดิม ตามด้วยรูปแกลเลอรีที่เหลือ
        $imageUrl = $this->resolveMappedField($mappings, 'image', $product, $shop->channel_id, localeCode: 'th');
        $imageUrls = $this->resolveProductImageUrls($product, $shop->channel_id);
        if ($imageUrl) {
            $imageUrls = [$imageUrl, ...array_values(array_diff($imageUrls, [$imageUrl]))];
        }
        $qty = $this->resolveMappedField($mappings, 'qty', $product, $shop->channel_id, localeCode: 'th');
        $weight = $this->resolveMappedField($mappings, 'weight', $product, $shop->channel_id, localeCode: 'th');
        $length = $this->resolveMappedField($mappings, 'length', $product, $shop->channel_id, localeCode: 'th');
        $width = $this->resolveMappedField($mappings, 'width', $product, $shop->channel_id, localeCode: 'th');
        $height = $this->resolveMappedField($mappings, 'height', $product, $shop->channel_id, localeCode: 'th');
        $content = $this->buildContentFields($mappings, $product, $shop->channel_id);
        $wcAttributes = $this->buildWooCommerceAttributes($mappings, $product, $shop->channel_id);
        // Pushed as meta_data[key=youtube_url] below, not a native WooCommerce
        // REST field (the product resource has none) — same meta key
        // WooCommerceExporter's CSV export flow already uses for this exact
        // attribute, so a theme/plugin already reading that key from a
        // CSV-imported product picks this up the same way. Source attribute
        // is admin-configurable like every other mapped field here (added
        // 2026-08-22 expecting `youtube_url` to be mapped, but not hardcoded
        // to it — any mapped attribute with a value works).
        $videoUrl = $this->resolveMappedField($mappings, 'video', $product, $shop->channel_id, localeCode: 'th');

        if (!$name || !$price) {
            throw new RuntimeException("Product '{$product->sku}' is missing a name or price — cannot push to WooCommerce.");
        }

        $categoryIds = [['id' => $this->resolveWooCommerceCategoryId($product, $siteId)]];

        // ADDED 2026-08-27, NOT confirmed live — WooCommerce never had any
        // brand-related code at all until now. Shape (`brands: [{id}]`)
        // mirrors `categories` above on the assumption the site's brand
        // taxonomy (see WooCommerceBrand's docblock — a native/plugin
        // "Product Brands" taxonomy, not a core WooCommerce REST field) is
        // exposed the same way categories are; not verified against a real
        // push yet.
        $brandIds = [['id' => $this->resolveWooCommerceBrandId($product, $siteId)]];

        $dimensions = array_filter([
            'length' => $length,
            'width' => $width,
            'height' => $height,
        ], fn ($v) => $v !== null && $v !== '');

        return array_filter([
            'sku' => $product->sku,
            'name' => $name,
            'regular_price' => (string) $price,
            'description' => $content['description'],
            'short_description' => $content['short_description'],
            'manage_stock' => true,
            'stock_quantity' => (int) ($qty ?? 0),
            'weight' => $weight !== null && $weight !== '' ? (string) $weight : null,
            'dimensions' => count($dimensions) ? array_map('strval', $dimensions) : null,
            'images' => $imageUrls !== [] ? array_map(fn (string $src) => ['src' => $src], $imageUrls) : null,
            'categories' => count($categoryIds) ? $categoryIds : null,
            'brands' => count($brandIds) ? $brandIds : null,
            'attributes' => count($wcAttributes) ? $wcAttributes : null,
            'meta_data' => $videoUrl ? [['key' => 'youtube_url', 'value' => $videoUrl]] : null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * A product's own `woocommerce_category_id` override (set directly from
     * WooCommerce's synced tree on the Edit Product page) wins when present;
     * otherwise falls back to whichever of the product's PIM categories has
     * a WooCommerce mapping configured (the shared, category-level default
     * every product without its own override still relies on) — same
     * resolve-then-throw shape as Shopee/Lazada/TikTok's equivalents, see
     * buildPayload()'s docblock for why this replaced the old
     * every-mapped-category pluck().
     */
    private function resolveWooCommerceCategoryId(Product $product, int $siteId): int
    {
        $mappings = app(WooCommerceSiteMappings::class);
        $id = $mappings->productOverride($siteId, $product->id)['category'];

        if ($id === null) {
            // first of the product's categories (by id, as before) mapped on this site
            $id = $mappings->categoryMap($siteId, $product->categories()->pluck('categories.id'))->sortKeys()->first();
        }
        if ($id === null) {
            throw new RuntimeException("Product '{$product->sku}' has no category mapped to a WooCommerce category of this site yet.");
        }

        return $this->termId(WooCommerceCategory::class, $id, 'category');
    }

    /** Our cached row id → the term's id on the WooCommerce site (what the REST API takes). */
    private function termId(string $model, int $id, string $what): int
    {
        $termId = $model::query()->whereKey($id)->value('term_id');
        if ($termId === null) {
            throw new RuntimeException("The mapped WooCommerce {$what} (#{$id}) is not one of this site's — re-sync and map it again.");
        }

        return (int) $termId;
    }

    /**
     * A product's own `woocommerce_brand_id` override (set directly from
     * WooCommerce's synced brand list on the Edit Product page) wins when
     * present; otherwise falls back to whichever marketplace brand this
     * product's `pbrand` attribute value's AttributeOption is mapped to —
     * same resolve-then-throw shape as resolveWooCommerceCategoryId().
     */
    private function resolveWooCommerceBrandId(Product $product, int $siteId): int
    {
        $mappings = app(WooCommerceSiteMappings::class);
        $id = $mappings->productOverride($siteId, $product->id)['brand'];

        if ($id === null) {
            $brandCode = $this->attributeValue($product, 'pbrand', null);
            $brandId = $brandCode ? Brand::where('code', $brandCode)->value('id') : null;
            $id = $brandId ? ($mappings->brandMap($siteId, [$brandId])[$brandId] ?? null) : null;
        }
        if ($id === null) {
            throw new RuntimeException("Product '{$product->sku}' has no brand mapped to a WooCommerce brand of this site yet.");
        }

        return $this->termId(WooCommerceBrand::class, $id, 'brand');
    }

    /**
     * Composes WooCommerce's `description`/`short_description` from
     * whichever PIM attributes an admin has mapped to each — see the
     * "PIM Attribute → WooCommerce Content" mapping page
     * (WooCommerceAttributeMappingController), not a hardcoded attribute
     * list. Unlike resolveMappedField() above, these two targets compose
     * EVERY mapped attribute (not just the first with a value): each
     * becomes one `<h4>label</h4>` section, in sort_order, skipping
     * attributes with no value for this product. Always passes
     * `localeCode: 'th'` — every attribute eligible for mapping here is
     * content meant for the storefront, and omitting the locale (like the
     * original single-field version of this method used to) silently
     * returns nothing for locale-based attributes.
     */
    private function buildContentFields(\Illuminate\Support\Collection $mappings, Product $product, ?int $channelId): array
    {
        $sections = ['description' => [], 'short_description' => []];

        foreach ($mappings->whereIn('target_field', ['description', 'short_description']) as $mapping) {
            $attribute = $mapping->attribute;
            if (!$attribute) {
                continue;
            }

            $value = $this->attributeValue($product, $attribute->code, $channelId, localeCode: 'th');
            if (!$value) {
                continue;
            }

            // `textarea` attributes are edited through a rich-text (WYSIWYG)
            // editor in the PIM UI and can already contain real HTML (<p>,
            // <ul>, <strong>, ...) — escaping that here would show literal
            // "&lt;p&gt;" text on the storefront instead of rendering it.
            // Every other attribute type (text/select/price/date/...) is a
            // plain scalar, so it's escaped normally. WordPress's own
            // wpautop() paragraph-wraps plain text on render, so unwrapped
            // plain values still display correctly without help from here.
            $content = $attribute->type === 'textarea' ? $value : e($value);

            // CSS hooks for the theme's Additional CSS (or a child theme
            // stylesheet) to style — `.pim-content-section` per section,
            // `data-attribute` for targeting one specific field (e.g.
            // `[data-attribute="warnings"] { color: #b91c1c; }`).
            $sections[$mapping->target_field][] =
                '<div class="pim-content-section" data-attribute="'.e($attribute->code).'">'
                .'<h4 class="pim-content-heading">'.e($attribute->name).'</h4>'
                .'<div class="pim-content-body">'.$content.'</div>'
                .'</div>';
        }

        return [
            'description' => $sections['description'] ? '<div class="pim-content">'.implode('', $sections['description']).'</div>' : '',
            'short_description' => $sections['short_description'] ? '<div class="pim-content">'.implode('', $sections['short_description']).'</div>' : '',
        ];
    }

    /**
     * Builds WooCommerce's `attributes[]` payload entries from `wc_attribute`
     * mappings — one entry per distinct woocommerce_attribute_id, "first
     * mapped attribute with a value wins" within that group (same semantics
     * as resolveMappedField()). Only `id` + `options` are sent: these are
     * all global attributes (real WooCommerce term-based taxonomies, synced
     * via syncWoocommerceAttributes()), so `name` isn't needed and
     * WooCommerce matches/creates the term from the option value itself.
     */
    private function buildWooCommerceAttributes(\Illuminate\Support\Collection $mappings, Product $product, ?int $channelId): array
    {
        $result = [];

        $groups = $mappings->where('target_field', 'wc_attribute')->groupBy('woocommerce_attribute_id');

        foreach ($groups as $wcAttributeId => $group) {
            foreach ($group->sortBy('sort_order') as $mapping) {
                if (!$mapping->attribute) {
                    continue;
                }

                $value = $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');
                // the attribute's id on the WooCommerce site, not our cached row id
                $termId = $mapping->wooCommerceAttribute?->term_id;
                if ($value && $termId) {
                    $result[] = ['id' => (int) $termId, 'options' => [$value], 'visible' => true, 'variation' => false];
                    break;
                }
            }
        }

        return $result;
    }

    /**
     * FIRES A REAL, LIVE WRITE TO WOOCOMMERCE — creates or updates an actual
     * listing on the store, visible to real customers. Only call this with
     * the user's explicit, specific go-ahead.
     */
    public function push(Product $product, SalesPlatformShop $shop): array
    {
        $payload = $this->buildPayload($product, $shop);
        $payload = $this->uploadImagesToWooCommerce($payload);
        $payload['status'] = 'publish';

        $existing = $this->client->findProductBySku($product->sku);
        if ($this->contentOnly) {
            if (! $existing) {
                throw new RuntimeException("Product '{$product->sku}' is not on '{$shop->name}' yet — this push only updates a listing that is there.");
            }
            unset($payload['status'], $payload['manage_stock'], $payload['stock_quantity']);
        }

        $result = $existing
            ? $this->client->updateProduct((int) $existing['id'], $payload)
            : $this->createOrRecoverProduct($payload);

        $this->cacheStatus($product, $shop, $result);

        return $result;
    }

    /**
     * Falls back to updating the product WooCommerce itself names
     * (error `data.resource_id`) when createProduct() rejects with
     * `product_invalid_sku` — confirmed live, 2026-08-22: findProductBySku()
     * came back empty for a product this exact push() had created under the
     * same SKU only ~30s earlier, most likely a brief read-after-write lag
     * somewhere between WooCommerce's REST product list (what
     * findProductBySku() queries) and wc_get_product_id_by_sku()'s own
     * direct-from-postmeta lookup (what surfaces resource_id in this error,
     * per WooCommerce core) — not something re-querying findProductBySku()
     * immediately would reliably fix. Any other create failure (including a
     * product_invalid_sku with no resolvable resource_id) still propagates
     * normally rather than being silently swallowed.
     */
    private function createOrRecoverProduct(array $payload): array
    {
        try {
            return $this->client->createProduct($payload);
        } catch (WooCommerceApiException $e) {
            $resourceId = $e->errorData['resource_id'] ?? null;
            if ($e->apiErrorCode !== 'product_invalid_sku' || !$resourceId) {
                throw $e;
            }

            return $this->client->updateProduct((int) $resourceId, $payload);
        }
    }

    /**
     * See WooCommerceClient::uploadMedia()'s docblock — a real write
     * (uploads to WordPress's Media Library) kept out of buildPayload() for
     * the same reason LazadaProductSyncService::uploadImagesToLazada()/
     * ShopeeProductSyncService::uploadImagesToShopee() are separate. Swaps
     * each `src` URL for the uploaded attachment's `id` — passing `id`
     * directly (rather than the resulting source_url, which is a normal
     * public WordPress URL and would sideload fine too) skips WooCommerce
     * re-fetching an image it just received from us a moment ago.
     */
    private function uploadImagesToWooCommerce(array $payload): array
    {
        if (!empty($payload['images'])) {
            $payload['images'] = array_map(function (array $image) {
                $media = $this->client->uploadMedia($image['src']);

                return ['id' => (int) $media['id']];
            }, $payload['images']);
        }

        return $payload;
    }

    /**
     * FIRES A REAL, LIVE WRITE TO WOOCOMMERCE — sets an actual listing to
     * draft (hidden from the storefront, not deleted), same "hide, don't
     * delete" semantics as Lazada's deactivateProduct()/Shopee's
     * unlistItem(). Requires the product to already exist on WooCommerce.
     */
    public function deactivate(Product $product, SalesPlatformShop $shop): array
    {
        $existing = $this->client->findProductBySku($product->sku);
        if (!$existing) {
            throw new RuntimeException("Product '{$product->sku}' has never been pushed to '{$shop->name}' — nothing to deactivate.");
        }

        $result = $this->client->updateProduct((int) $existing['id'], ['status' => 'draft']);

        $this->cacheStatus($product, $shop, $result);

        return $result;
    }

    /**
     * Real-time single-item status check — asks WooCommerce directly by SKU
     * (same reasoning as Lazada's checkLiveStatus(): don't trust a cache that
     * could be stale from a push made outside this app). Read-only against
     * WooCommerce; the only write is refreshing our own product_platform_shops
     * cache.
     *
     * @return array{is_live: bool, never_pushed: bool, status: string|null}
     */
    public function checkLiveStatus(Product $product, SalesPlatformShop $shop): array
    {
        $existing = $this->client->findProductBySku($product->sku);

        if (!$existing) {
            DB::table('product_platform_shops')
                ->where('product_id', $product->id)
                ->where('sales_platform_shop_id', $shop->id)
                ->update(['status' => null, 'platform_status' => null, 'last_synced_at' => now()]);

            return ['is_live' => false, 'never_pushed' => true, 'status' => null];
        }

        $isLive = ($existing['status'] ?? null) === 'publish';

        DB::table('product_platform_shops')->updateOrInsert(
            ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
            ['status' => $isLive ? 'live' : null, 'platform_status' => $existing['status'] ?? null, 'platform_item_id' => (string) $existing['id'], 'last_synced_at' => now(), 'updated_at' => now()]
        );

        return ['is_live' => $isLive, 'never_pushed' => false, 'status' => $existing['status'] ?? null];
    }

    /**
     * Shared by push()/deactivate() — refreshes product_platform_shops from
     * whatever WooCommerce's response just confirmed, so the cached "Live"
     * badge stays consistent without waiting for a separate checkLiveStatus()
     * call right after a push.
     */
    private function cacheStatus(Product $product, SalesPlatformShop $shop, array $result): void
    {
        $id = $result['id'] ?? null;
        if (!$id) {
            return;
        }

        $isLive = ($result['status'] ?? null) === 'publish';

        DB::table('product_platform_shops')->updateOrInsert(
            ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
            ['status' => $isLive ? 'live' : null, 'platform_status' => $result['status'] ?? null, 'platform_item_id' => (string) $id, 'last_synced_at' => now(), 'updated_at' => now()]
        );
    }
}
