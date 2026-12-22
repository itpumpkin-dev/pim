<?php

namespace App\Services\TikTok;

use App\Models\AttributeOption;
use App\Models\Brand;
use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Models\TikTokAttributeMapping;
use App\Models\TikTokAttributeOptionMapping;
use App\Models\TikTokBrand;
use App\Services\Marketplace\Listings\LinkedListingResolver;
use App\Services\Marketplace\PreviewsPayload;
use App\Services\Marketplace\ResolvesProductAttributeValues;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Orchestrates pushing one product to one shop — mirrors
 * LazadaProductSyncService/ShopeeProductSyncService's shape. Two gaps
 * neither of those has are now resolved; one remains:
 *
 * 1. RESOLVED, 2026-08-17: warehouse_id comes from a live
 *    TikTokClient::getWarehouseList() call (see resolveWarehouseId()).
 * 2. RESOLVED, 2026-08-21: product-attribute source mapping is now
 *    admin-configurable via TikTokAttributeMapping (see
 *    resolveProductAttributes()), replacing the previously-empty hardcoded
 *    TIKTOK_ATTRIBUTE_SOURCE const — same fix already made for Shopee/
 *    Lazada's equivalent gaps. Only attributes TikTok marks
 *    `is_customizable` are mappable; select-only attributes still aren't
 *    (see TikTokAttributeMappingController).
 * 3. RESOLVED, 2026-08-17: checkLiveStatus() below now asks TikTok
 *    directly via TikTokClient::getProduct(), confirmed live — see that
 *    method's docblock for a real, informative finding from the first
 *    call (a real pushed product came back audit-APPROVED but
 *    status-SELLER_DEACTIVATED, i.e. not actually live — createProduct()
 *    succeeding is not the same as the listing being visible to
 *    customers).
 *
 * A bulk equivalent (searchLiveStatus()/syncLiveStatus(), mirroring
 * Lazada/Shopee's own bulk sync) isn't built here yet — TikTokClient::
 * searchProducts() exists and is confirmed-shape (not confirmed live) if
 * one gets written, but nothing calls it yet.
 *
 * 4. ADDED, 2026-08-22: product video push support (see $videoUrl in
 *    buildPayload() and uploadVideoToTikTok() below), reading the same
 *    PIM `attribute_6` uploaded-file attribute Lazada/Shopee's own video
 *    support already reads — NOT `youtube_url` (a plain external link).
 *    Uses TikTokClient::uploadFile(), which was already present but
 *    unused by this class — NOT confirmed live (see that method's
 *    docblock), so the first real push of a product with a video is a
 *    test of this path, not a known-working feature the way images are.
 *
 * push()/deactivate() and everything they call (createProduct(),
 * uploadImage()) are CONFIRMED LIVE, 2026-08-17 — a real product was
 * pushed end to end through push() itself, not just through TikTokClient
 * directly. See TikTokClient's class docblock for the two real signing/
 * header bugs that took to get there, and for the two Method-field-vs-
 * curl-example contradictions found in TikTok's own docs that this still
 * depends on (updateProduct()'s PUT, uploadFile()'s POST — uploadImage()'s
 * POST is now also confirmed correct).
 */
class TikTokProductSyncService
{
    use PreviewsPayload;
    use ResolvesProductAttributeValues;

    /** Tags push()'s result via withAutoBrandMapping() — see ensureTikTokBrandMapped(). */
    private ?array $lastAutoBrandMapping = null;

    public function __construct(private readonly TikTokClient $client) {}

    public static function forShop(SalesPlatformShop $shop): self
    {
        $account = $shop->tiktokCredentials();
        if (! $account) {
            throw new RuntimeException("Shop '{$shop->name}' has no linked TikTok account.");
        }

        return new self(new TikTokClient($account));
    }

    /**
     * Gathers our own data into TikTok's create/update product payload
     * shape. Read-only against TikTok (one getAttributes() call to check
     * mandatory product attributes) — safe to call any time for inspection,
     * same role as Lazada/Shopee's buildPayload(). Throws with a specific,
     * actionable reason for every gap rather than guessing a value — see
     * class docblock for the two gaps (warehouse_id, product attributes)
     * that will realistically block every category until filled in.
     *
     * Single-SKU only, same simplification LazadaProductSyncService/
     * ShopeeProductSyncService's buildPayload() already make — configurable
     * products with real variants (skus[].sales_attributes) aren't built
     * here.
     */
    public function buildPayload(Product $product, SalesPlatformShop $shop): array
    {
        $tiktokCategoryId = $this->resolveTikTokCategoryId($product);

        // Admin-configurable (TikTokAttributeMappingController) — replaces
        // the old hardcoded pname/price_std/qty/weight_pcs/
        // product_details_features/attribute_6/DIMENSION_FIELD_SOURCE
        // lookups. Fetched once and reused by resolveProductAttributes()
        // below for the `tiktok_attribute` group.
        $mappings = TikTokAttributeMapping::with(['attribute', 'tiktokAttribute'])->orderBy('sort_order')->get();

        $name = $this->resolveMappedField($mappings, 'name', $product, $shop->channel_id, localeCode: 'th');
        $price = $this->resolveMappedField($mappings, 'price', $product, $shop->channel_id);
        // Full `pgallery` list when the product has one, falling back to
        // the single legacy `pimage` — see ResolvesProductAttributeValues::
        // resolveProductImageUrls(). TikTok's own main_images cap is 9 (its
        // Create Product API docs), hence the slice below. Not part of the
        // target_field mapping system — a different (multi-value) mechanism
        // than the single-value fields below.
        $imageUrls = array_slice($this->resolveProductImageUrls($product, $shop->channel_id), 0, 9);
        $qty = $this->resolveMappedField($mappings, 'qty', $product, $shop->channel_id);
        $weight = $this->resolveMappedField($mappings, 'weight', $product, $shop->channel_id);

        // PIM's own uploaded-file `video` attribute — NOT `youtube_url` (a
        // plain external link, wrong shape for an upload-then-reference
        // flow). TikTok's video field is optional (no `*` on the product
        // form), so this stays null and gets filtered out of the payload
        // entirely for any product with no mapped video attribute/value.
        // TikTokAttributeMappingController only ever allows a PIM attribute
        // of type `video` to be saved against this target — same guard
        // Lazada's identical attribute_6-vs-youtube_url field has, after a
        // real push broke there when the wrong attribute type got mapped.
        $videoUrl = $this->resolveMappedField($mappings, 'video', $product, $shop->channel_id);

        // TikTok's description is HTML, max 10,000 chars — falls back to
        // $name for a product with no mapped description value, rather than
        // blocking the push outright.
        $description = $this->resolveMappedField($mappings, 'description', $product, $shop->channel_id, localeCode: 'th') ?: $name;

        if (! $name || ! $price) {
            $this->problem("Product '{$product->sku}' is missing a name or price — cannot push to TikTok.");
        }

        if (empty($imageUrls)) {
            $this->problem("Product '{$product->sku}' has no image — TikTok requires at least one main image.");
        }

        $warehouseId = $this->resolveWarehouseId();

        $attributes = $this->resolveProductAttributes($mappings, $product, $shop->channel_id, (string) $tiktokCategoryId);
        if (! empty($attributes['missing'])) {
            $this->problem(
                'TikTok category requires product attribute(s) this app has no data for and cannot auto-fill: '
                .implode(', ', $attributes['missing'])
                .' — map these on the "จับคู่เนื้อหา TikTok" mapping page.'
            );
        }

        $dimension = array_filter([
            'length' => $this->resolveMappedField($mappings, 'length', $product, $shop->channel_id),
            'width' => $this->resolveMappedField($mappings, 'width', $product, $shop->channel_id),
            'height' => $this->resolveMappedField($mappings, 'height', $product, $shop->channel_id),
        ]);

        $tiktokBrandId = $this->resolveTikTokBrandId($product);

        return array_filter([
            'title' => $name,
            'description' => $description,
            'category_id' => (string) $tiktokCategoryId,
            // ADDED 2026-08-27 as a nested `brand: {id}` object (guessing
            // it'd match `video`/warehouse's own object shape elsewhere in
            // this payload) — CONFIRMED WRONG live, 2026-09-17: a real push
            // succeeded with zero errors/warnings but TikTok silently
            // dropped the field entirely (an unrecognized key, not even an
            // invalid-value warning) — the pushed product came back from
            // both getProduct() and TikTok Seller Center with no brand at
            // all. The Create Product docs' own Request Body table has it
            // as a flat top-level `brand_id` string instead, confirmed by
            // its own response `warnings[].message` example: `"The
            // [brand_id]:123 field is incorrect and has been automatically
            // cleared..."` — TikTok validates and warns on a *wrong-valued*
            // brand_id, which is exactly what never happened here, only
            // consistent with the key itself being unrecognized.
            'brand_id' => (string) $tiktokBrandId,
            // Matches the default already used when syncing the category
            // tree itself (see TikTokClient::getCategoryTree()) — Thailand
            // is a SEA market, which the docs say must use v2.
            'category_version' => 'v2',
            // Swapped for a real TikTok-hosted URI by uploadImagesToTikTok()
            // below — kept out of this method so buildPayload() stays
            // side-effect-free/safe to call anytime for inspection, same
            // reasoning as Lazada/Shopee's own buildPayload().
            'main_images' => array_map(fn (string $url) => ['uri' => $url], $imageUrls),
            'skus' => [array_filter([
                'seller_sku' => $product->sku,
                'price' => ['currency' => 'THB', 'amount' => (string) $price],
                'inventory' => [[
                    'warehouse_id' => $warehouseId,
                    'quantity' => (int) ($qty ?? 0),
                ]],
            ], fn ($v) => $v !== null)],
            'package_weight' => $weight ? ['value' => (string) $weight, 'unit' => 'KILOGRAM'] : null,
            'package_dimensions' => count($dimension) === 3 ? [
                'length' => (string) $dimension['length'],
                'width' => (string) $dimension['width'],
                'height' => (string) $dimension['height'],
                'unit' => 'CENTIMETER',
            ] : null,
            'product_attributes' => $attributes['product_attributes'] ?: null,
            // Still our own storage URL at this point, same reasoning as
            // `main_images` above — push()'s uploadVideoToTikTok() swaps it
            // for the real TikTok file id (via TikTokClient::uploadFile())
            // before this payload is sent. Shape per TikTok's shared
            // Create/Edit Product docs: a flat `video.id` object — a
            // different shape from Shopee's `video_upload_id` array or
            // Lazada's nested `attributes.video`, each platform's own field.
            'video' => $videoUrl ? ['id' => $videoUrl] : null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * PIM's values for one product as TikTok Shop's batch-edit files show them
     * (TikTokBulkEditFiller) — the same mappings buildPayload() reads, but no
     * API call and no throwing: a value PIM doesn't have is null and the file
     * keeps what TikTok has. `attributes` is TikTok attribute id => the value(s)
     * as their display names (select options by TikTok's own option name, from
     * the synced attribute schema), for the file's `product_property/<id>` columns.
     *
     * @return array{name: ?string, description: ?string, price: ?string, qty: ?string, weight: ?string, length: ?string, width: ?string, height: ?string, images: list<string>, brand_id: ?string, attributes: array<string, list<string>>}
     */
    public function bulkEditValues(Product $product, SalesPlatformShop $shop): array
    {
        $mappings = $this->memo('tiktok-mappings', fn () => TikTokAttributeMapping::with(['attribute', 'tiktokAttribute'])->orderBy('sort_order')->get());
        $channelId = $shop->channel_id;

        $attributes = [];
        foreach ($mappings->where('target_field', 'tiktok_attribute')->groupBy('tiktok_attribute_id') as $tiktokAttributeId => $group) {
            foreach ($group as $mapping) {
                if (! $mapping->attribute) {
                    continue;
                }
                $names = $this->bulkEditAttributeNames($mapping, $product, $channelId);
                if ($names !== []) {
                    $attributes[(string) $tiktokAttributeId] = $names;
                    break;
                }
            }
        }

        $brandId = $product->tiktok_brand_id ?: $this->mappedBrandOptionId($product, 'tiktok_brand_id');

        return [
            'name' => $this->resolveMappedField($mappings, 'name', $product, $channelId, localeCode: 'th'),
            'description' => $this->resolveMappedField($mappings, 'description', $product, $channelId, localeCode: 'th'),
            'price' => $this->resolveMappedField($mappings, 'price', $product, $channelId),
            'qty' => $this->resolveMappedField($mappings, 'qty', $product, $channelId),
            'weight' => $this->resolveMappedField($mappings, 'weight', $product, $channelId),
            'length' => $this->resolveMappedField($mappings, 'length', $product, $channelId),
            'width' => $this->resolveMappedField($mappings, 'width', $product, $channelId),
            'height' => $this->resolveMappedField($mappings, 'height', $product, $channelId),
            'images' => array_slice($this->resolveProductImageUrls($product, $channelId), 0, 9),
            'brand_id' => $brandId ? (string) $brandId : null,
            'attributes' => $attributes,
        ];
    }

    /** @return list<string> one mapped attribute's value(s), select options by TikTok's own name */
    private function bulkEditAttributeNames(TikTokAttributeMapping $mapping, Product $product, ?int $channelId): array
    {
        $tiktokAttribute = $mapping->tiktokAttribute;
        if ((bool) ($tiktokAttribute->is_customizable ?? true)) {
            $value = $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');

            return $value === null || trim((string) $value) === '' ? [] : [trim((string) $value)];
        }

        $ids = $tiktokAttribute?->is_multiple_selection
            ? $this->resolveMultiSelectOptionValues($mapping, $product, $channelId)
            : array_filter([$this->resolveSingleSelectOptionValue($mapping, $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th'))]);
        $names = collect((array) ($tiktokAttribute->options ?? []))->mapWithKeys(fn ($o) => [(string) ($o['id'] ?? '') => (string) ($o['name'] ?? '')]);

        return array_values(array_filter(array_map(fn ($id) => $names->get((string) $id), $ids)));
    }

    /**
     * See TikTokClient::uploadImage() — a real write (uploads to TikTok's
     * media library) kept out of buildPayload() for the same reason
     * LazadaProductSyncService::uploadImagesToLazada()/
     * ShopeeProductSyncService::uploadImagesToShopee() are separate.
     */
    private function uploadImagesToTikTok(array $payload): array
    {
        if (! empty($payload['main_images'])) {
            $payload['main_images'] = array_map(
                fn (array $image) => ['uri' => $this->client->uploadImage($image['uri'])],
                $payload['main_images']
            );
        }

        return $payload;
    }

    /**
     * See TikTokClient::uploadFile()'s docblock — a real write (uploads to
     * TikTok's media library) kept out of buildPayload() for the same reason
     * uploadImagesToTikTok() above is. No-op if the product has no video.
     *
     * NOT confirmed live — uploadFile() itself hasn't been separately
     * exercised against a real shop (see its docblock), so treat the first
     * real push of a product with a video as a test of this path.
     */
    private function uploadVideoToTikTok(array $payload): array
    {
        if (! empty($payload['video']['id'])) {
            $payload['video'] = ['id' => $this->client->uploadFile($payload['video']['id'])];
        }

        return $payload;
    }

    /**
     * FIRES A REAL, LIVE WRITE TO TIKTOK — creates or edits an actual
     * listing on the seller's storefront, visible to real customers. Only
     * call this with the user's explicit, specific go-ahead on a real
     * product.
     *
     * CONFIRMED LIVE, 2026-08-17: pushed a real product end to end through
     * this exact method — image uploaded, product created, platform_item_id
     * cached below, zero warnings in the response. That run only exercised
     * the create branch (no platform_item_id was cached yet for that
     * product/shop pair); the update branch below (existing platform_item_id
     * → updateProduct()) hasn't been separately exercised, so
     * TikTokClient::updateProduct()'s PUT-vs-POST method choice is still
     * technically unconfirmed — see that method's docblock.
     *
     * Create vs. update is decided from our own cached platform_item_id —
     * same reasoning and same create-fallback-on-stale-id behavior as
     * ShopeeProductSyncService::push(), since TikTok has no documented
     * "find product by our own SKU" endpoint either (unlike Lazada's
     * /products/get?sku_seller_list=).
     */
    public function push(Product $product, SalesPlatformShop $shop): array
    {
        $this->ensureTikTokBrandMapped($product);

        $payload = $this->buildPayload($product, $shop);
        $payload = $this->uploadImagesToTikTok($payload);
        $payload = $this->uploadVideoToTikTok($payload);

        $cachedProductId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        // Product Matching: never pushed from here, but the product is already
        // linked to an existing single-SKU TikTok product on this shop →
        // update it instead of creating a duplicate. No create fallback on
        // failure (that would be exactly the duplicate this avoids).
        $linkedProductId = $cachedProductId ? null : app(LinkedListingResolver::class)->itemIdFor($product->id, $shop->id);
        if ($linkedProductId) {
            $result = $this->client->updateProduct($linkedProductId, $payload);
            DB::table('product_platform_shops')->updateOrInsert(
                ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
                ['platform_item_id' => $linkedProductId, 'updated_at' => now()]
            );

            return $this->withAutoBrandMapping($result);
        }

        if ($cachedProductId) {
            try {
                return $this->withAutoBrandMapping($this->client->updateProduct((string) $cachedProductId, $payload));
            } catch (\Throwable $e) {
                // Cached product_id no longer resolves on TikTok's side
                // (e.g. deleted outside this app) — fall through to create
                // fresh rather than leaving this product stuck unable to
                // push, same fallback ShopeeProductSyncService::push() uses.
            }
        }

        $result = $this->client->createProduct($payload);

        $newProductId = $result['data']['product_id'] ?? null;
        if ($newProductId) {
            DB::table('product_platform_shops')->updateOrInsert(
                ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
                ['platform_item_id' => (string) $newProductId, 'updated_at' => now()]
            );
        }

        return $this->withAutoBrandMapping($result);
    }

    /**
     * FIRES A REAL, LIVE WRITE TO TIKTOK — takes down an actual listing
     * customers can currently see. Same explicit-go-ahead rule as push().
     * Requires a cached platform_item_id — nothing to deactivate without
     * one, same guard as Lazada/Shopee's own deactivate().
     */
    public function deactivate(Product $product, SalesPlatformShop $shop): array
    {
        $productId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        if (! $productId) {
            throw new RuntimeException("Product '{$product->sku}' has never been pushed to '{$shop->name}' — nothing to deactivate.");
        }

        return $this->client->deactivateProducts([(string) $productId]);
    }

    /**
     * Degraded relative to Lazada's/Shopee's checkLiveStatus() — see class
     * docblock point 3. No documented single-item "Get Product" endpoint
     * exists to ask TikTok directly, so this only reflects our own cached
     * product_platform_shops row (last written by push()/deactivate()
     * above) — RESOLVED, 2026-08-17, once TikTokClient::getProduct() was
     * confirmed live. Now asks TikTok directly, same role as
     * LazadaProductSyncService::checkLiveStatus(), rather than trusting our
     * own cache (which push() never even wrote a status into — this method
     * used to always report is_live: false for anything actually pushed).
     *
     * Real finding from the first live call, 2026-08-17, against the
     * product pushed earlier this session: `data.status` came back
     * "SELLER_DEACTIVATED" with `data.audit.status: "APPROVED"` — i.e. the
     * product passed TikTok's audit but is NOT live. Confirms `data.status`
     * ("incorporates both the product status and the audit status" per the
     * docs) is the right single field for is_live, NOT audit.status alone
     * (APPROVED here didn't mean visible to customers) and not
     * product_status alone either (same value as data.status in this case,
     * but the docs describe them as tracking different things).
     *
     * Also refreshes product_platform_shops' status/last_synced_at with
     * what it just found, same "keep our own cache honest" reasoning as
     * Lazada/Shopee's own checkLiveStatus().
     *
     * @return array{is_live: bool, never_pushed: bool, status: string|null}
     */
    public function checkLiveStatus(Product $product, SalesPlatformShop $shop): array
    {
        $productId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        if (! $productId) {
            return ['is_live' => false, 'never_pushed' => true, 'status' => null];
        }

        $response = $this->client->getProduct((string) $productId);
        $status = $response['data']['status'] ?? null;
        $isLive = $status === 'ACTIVATE';

        DB::table('product_platform_shops')->updateOrInsert(
            ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
            ['status' => $isLive ? 'live' : null, 'platform_status' => $status, 'platform_item_id' => (string) $productId, 'last_synced_at' => now(), 'updated_at' => now()]
        );

        return ['is_live' => $isLive, 'never_pushed' => false, 'status' => $status];
    }

    /**
     * Confirmed live, 2026-08-17: TikTokClient::getWarehouseList() returns
     * real warehouses per shop — the shop tested had exactly two, a
     * RETURN_WAREHOUSE and a default SALES_WAREHOUSE. Prefers the seller's
     * own default SALES_WAREHOUSE (is_default: true) since that's what a
     * normal push should ship from; falls back to any SALES_WAREHOUSE, then
     * any warehouse at all, rather than fail outright for a shop with an
     * unusual setup (e.g. no default marked). Called fresh on every
     * buildPayload() — no local caching, same as resolveProductAttributes()
     * below and Shopee's own resolveBrand()/resolveAttributes().
     */
    /**
     * A product's own `tiktok_category_id` override (set directly from
     * TikTok's synced tree on the Edit Product page) wins when present;
     * otherwise falls back to whichever of the product's PIM categories has
     * a TikTok mapping configured (the shared, category-level default every
     * product without its own override still relies on).
     */
    private function resolveTikTokCategoryId(Product $product): int
    {
        if ($product->tiktok_category_id) {
            return (int) $product->tiktok_category_id;
        }

        $category = $product->categories()->whereNotNull('tiktok_category_id')->first();
        if (! $category) {
            throw new RuntimeException("Product '{$product->sku}' has no category mapped to a TikTok category yet.");
        }

        return (int) $category->tiktok_category_id;
    }

    /**
     * Auto-creates a TikTok "custom" brand (TikTokClient::createCustomBrand())
     * for this product's master Brand row (the `brands` table's own `name`
     * column — see mappedBrandOptionId()'s docblock for why that table, not
     * AttributeOption, is the source of truth) whenever the product's
     * `pbrand` resolves to a Brand with no `tiktok_brand_id` mapping yet.
     * Called from push() only, BEFORE buildPayload() — never from
     * buildPayload() itself, so that method stays side-effect-free/safe to
     * call anytime for inspection, same reasoning as
     * uploadImagesToTikTok()/uploadVideoToTikTok() being kept out of
     * buildPayload() too.
     *
     * A no-op whenever resolveTikTokBrandId() would already succeed
     * (per-product override, or an existing mapping) or the product has no
     * pbrand value/matching Brand row at all — in the latter case
     * buildPayload() still throws its usual "no brand mapped" error right
     * after, since there's no name to create a brand from. This method
     * returns void and re-reads the Brand row itself rather than returning
     * an id — buildPayload()'s own resolveTikTokBrandId() re-resolves it
     * right after via the now-updated `brands.tiktok_brand_id`.
     *
     * Checks the locally cached TikTokBrand table (kept in sync by
     * SyncTikTokBrandsJob for the Brands mapping page) for an exact name
     * match first, to avoid needlessly creating a duplicate on TikTok when
     * a brand with that name already exists there — would otherwise fail
     * with TikTok's own 12052205 "This brand name already exists" (see
     * TikTokClient::createCustomBrand()'s docblock). That cache can still be
     * stale, though (a brand created outside SyncTikTokBrandsJob's sync, or
     * simply not synced recently) — CONFIRMED live, 2026-09-17: a real push
     * hit exactly this, 12052205, for a brand our local cache didn't have
     * yet (which brand isn't recorded here — not re-checked against the DB
     * at the time). Caught below by falling back to a live
     * findTikTokBrandIdByExactName() lookup instead of failing the whole
     * push over a name collision that's actually resolvable.
     *
     * createCustomBrand() itself is CONFIRMED live, 2026-09-17 (the
     * shop_cipher-related 36009004 that blocked the very first attempt is
     * fixed — see that method's docblock); the exact-name-already-exists
     * fallback path below is not yet separately confirmed to find the right
     * brand (only confirmed that TikTok returns 12052205 for it).
     */
    private function ensureTikTokBrandMapped(Product $product): void
    {
        $this->lastAutoBrandMapping = null;

        if ($product->tiktok_brand_id) {
            return;
        }

        if ($this->mappedBrandOptionId($product, 'tiktok_brand_id') !== null) {
            return;
        }

        $brandCode = $this->attributeValue($product, 'pbrand', null);
        if (!$brandCode) {
            return;
        }

        $brand = Brand::where('code', $brandCode)->first();
        if (!$brand) {
            return;
        }

        $existing = TikTokBrand::where('name', $brand->name)->first();
        if ($existing) {
            $brand->update(['tiktok_brand_id' => $existing->id]);
            $this->lastAutoBrandMapping = ['name' => $brand->name, 'id' => $existing->id, 'created' => false];

            return;
        }

        try {
            $response = $this->client->createCustomBrand($brand->name);
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 12052205) {
                throw $e;
            }

            $tiktokBrandId = $this->findTikTokBrandIdByExactName($brand->name);
            if ($tiktokBrandId === null) {
                throw $e;
            }

            TikTokBrand::updateOrCreate(['id' => $tiktokBrandId], ['name' => $brand->name]);
            $brand->update(['tiktok_brand_id' => $tiktokBrandId]);
            $this->lastAutoBrandMapping = ['name' => $brand->name, 'id' => $tiktokBrandId, 'created' => false];

            return;
        }

        $tiktokBrandId = (int) ($response['data']['id'] ?? 0);
        if ($tiktokBrandId <= 0) {
            throw new RuntimeException("TikTok did not return a brand id when creating brand '{$brand->name}' for product '{$product->sku}'.");
        }

        TikTokBrand::updateOrCreate(['id' => $tiktokBrandId], ['name' => $brand->name]);
        $brand->update(['tiktok_brand_id' => $tiktokBrandId]);
        $this->lastAutoBrandMapping = ['name' => $brand->name, 'id' => $tiktokBrandId, 'created' => true];
    }

    /**
     * Live fallback for ensureTikTokBrandMapped()'s 12052205 catch —
     * TikTokClient::getBrands()'s $brandName filter is a "begins with"
     * match per the shared docs, not exact, so this fetches one page (100,
     * TikTok's max page_size) of candidates by that prefix and picks the
     * one whose `name` matches $name exactly. Returns null (falls back to
     * the original 12052205 exception) if no exact match turns up on that
     * first page — good enough for the realistic case (a generic-enough
     * name pulling in more than 100 same-prefix brands is not the common
     * path this exists for), not exhaustive pagination.
     */
    private function findTikTokBrandIdByExactName(string $name): ?int
    {
        $brands = $this->client->getBrands(brandName: $name, pageSize: 100)['data']['brands'] ?? [];

        foreach ($brands as $candidate) {
            if (($candidate['name'] ?? null) === $name) {
                return (int) $candidate['id'];
            }
        }

        return null;
    }

    /**
     * Tags push()'s result with the brand auto-mapping/auto-creation
     * ensureTikTokBrandMapped() just did, if any — same "stash a note during
     * processing, tag the final result on the way out" shape as
     * ShopeeProductSyncService::withVideoWarning(). Consumed by
     * SyncProductToMarketplaceJob to append a line to the push's success
     * message shown in the UI (Edit Product page's push result Alert / the
     * marketplace product page's Sync history tab), so a fully-automatic
     * brand mapping doesn't silently disappear into a `result` JSON nobody
     * looks at.
     */
    private function withAutoBrandMapping(array $result): array
    {
        if ($this->lastAutoBrandMapping !== null) {
            $result['_auto_mapped_tiktok_brand'] = $this->lastAutoBrandMapping;
        }

        return $result;
    }

    /**
     * A product's own `tiktok_brand_id` override (set directly from
     * TikTok's synced brand list on the Edit Product page) wins when
     * present; otherwise falls back to whichever marketplace brand this
     * product's `pbrand` attribute value's AttributeOption is mapped to —
     * same resolve-then-throw shape as resolveTikTokCategoryId(). By push
     * time this only throws for a product with no pbrand value/matching
     * Brand row at all — ensureTikTokBrandMapped() (called right before
     * buildPayload() in push()) has already filled in a Brand row's
     * mapping otherwise.
     */
    private function resolveTikTokBrandId(Product $product): int
    {
        if ($product->tiktok_brand_id) {
            return (int) $product->tiktok_brand_id;
        }

        $mapped = $this->mappedBrandOptionId($product, 'tiktok_brand_id');
        if ($mapped === null) {
            $this->problem("Product '{$product->sku}' has no brand mapped to a TikTok brand yet.");

            return 0; // preview only — a push stopped above
        }

        return (int) $mapped;
    }

    private function resolveWarehouseId(): string
    {
        $warehouses = collect($this->client->getWarehouseList()['data']['warehouses'] ?? []);

        $warehouse = $warehouses->first(fn (array $w) => ($w['is_default'] ?? false) && ($w['type'] ?? null) === 'SALES_WAREHOUSE')
            ?? $warehouses->first(fn (array $w) => ($w['type'] ?? null) === 'SALES_WAREHOUSE')
            ?? $warehouses->first();

        if (! $warehouse) {
            throw new RuntimeException('This TikTok shop has no warehouse configured — set one up in TikTok Shop Seller Center before pushing.');
        }

        return (string) $warehouse['id'];
    }

    /**
     * Checks the category's live attribute schema (getAttributes()) and
     * builds product_attributes from whatever this app has mapped via
     * TikTokAttributeMapping (admin-configurable — see
     * TikTokAttributeMappingController, which replaces the previously-empty
     * hardcoded TIKTOK_ATTRIBUTE_SOURCE const), collecting the rest —
     * genuinely required (`is_requried` — TikTok's own typo, see
     * TikTokClient::getAttributes()) and still unfillable — into $missing.
     * Only PRODUCT_PROPERTY-type attributes are considered; SKU_PROPERTY-type
     * ones are per-variant sales attributes (skus[].sales_attributes), out
     * of scope for this single-SKU-only implementation. First mapped PIM
     * attribute with a value wins per tiktok_attribute_id (by sort_order),
     * same semantics as Lazada/Shopee's own resolvers.
     *
     * `is_customizable=true` attributes send a plain `{name: value}` (free
     * value, as before). `is_customizable=false` attributes (select/
     * multi-select, opened up for mapping — see
     * TikTokAttributeMappingController's docblock) send `{id: value_id}`
     * instead, resolved via TikTokAttributeOptionMapping — shape confirmed
     * live before this feature existed (see TikTokAttribute's docblock):
     * `values[]` is `[{id, name}]`, so the outgoing shape mirrors the
     * incoming one (send back the chosen value's own `id`).
     *
     * @param \Illuminate\Support\Collection<int, TikTokAttributeMapping> $mappings same collection buildPayload() already fetched
     * @return array{product_attributes: list<array{id: string, values: list<array{name: string}|array{id: string}>}>, missing: list<string>}
     */
    private function resolveProductAttributes(\Illuminate\Support\Collection $mappings, Product $product, ?int $channelId, string $categoryId): array
    {
        $response = $this->client->getAttributes($categoryId);
        $schema = $response['data']['attributes'] ?? [];

        $mappingsByTikTokAttributeId = $mappings->where('target_field', 'tiktok_attribute')->groupBy('tiktok_attribute_id');

        $productAttributes = [];
        $missing = [];

        foreach ($schema as $attr) {
            if (($attr['type'] ?? null) !== 'PRODUCT_PROPERTY') {
                continue;
            }

            $values = null;

            foreach ($mappingsByTikTokAttributeId->get($attr['id'], collect()) as $mapping) {
                if (!$mapping->attribute) {
                    continue;
                }

                $isCustomizable = (bool) ($mapping->tiktokAttribute->is_customizable ?? true);

                if (!$isCustomizable) {
                    if ($mapping->tiktokAttribute?->is_multiple_selection) {
                        $ids = $this->resolveMultiSelectOptionValues($mapping, $product, $channelId);
                        if ($ids !== []) {
                            $values = array_map(fn ($id) => ['id' => (string) $id], $ids);
                            break;
                        }
                    } else {
                        $rawCode = $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');
                        $id = $this->resolveSingleSelectOptionValue($mapping, $rawCode);
                        if ($id !== null) {
                            $values = [['id' => (string) $id]];
                            break;
                        }
                    }

                    continue;
                }

                // localeCode: 'th' matches every other attributeValue() call
                // in this class (e.g. pname) — a locale-based PIM attribute
                // mapped here would otherwise silently resolve to null
                // forever, the same class of bug already found and fixed
                // this session for the WooCommerce/Shopee/Lazada equivalents.
                $candidate = $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');
                if ($candidate !== null && $candidate !== '') {
                    $values = [['name' => $candidate]];
                    break;
                }
            }

            if ($values !== null) {
                $productAttributes[] = [
                    'id' => $attr['id'],
                    'values' => $values,
                ];

                continue;
            }

            if (! empty($attr['is_requried'])) {
                $missing[] = $attr['name'];
            }
        }

        return ['product_attributes' => $productAttributes, 'missing' => $missing];
    }

    /**
     * Translates one product's stored AttributeOption code into the value
     * id TikTok's schema expects for a single-select (`is_customizable=false`,
     * `is_multiple_selection=false`) attribute, via the admin-configured
     * TikTokAttributeOptionMapping row for this specific (attribute ->
     * TikTok attribute) mapping. Returns null (treated as "no value", not
     * an error) if the code doesn't resolve to a known option or that
     * option has no TikTok counterpart chosen yet — mirror of
     * ShopeeProductSyncService::resolveSingleSelectOptionValue().
     */
    private function resolveSingleSelectOptionValue(TikTokAttributeMapping $mapping, ?string $rawCode): ?string
    {
        if ($rawCode === null || $rawCode === '') {
            return null;
        }

        $optionId = AttributeOption::where('attribute_id', $mapping->attribute_id)->where('code', $rawCode)->value('id');
        if (!$optionId) {
            return null;
        }

        return TikTokAttributeOptionMapping::where('tiktok_attribute_mapping_id', $mapping->id)
            ->where('attribute_option_id', $optionId)
            ->value('tiktok_option_value');
    }

    /**
     * Same idea as resolveSingleSelectOptionValue() but for
     * `is_multiple_selection=true`, which store several option codes at
     * once — mirror of ShopeeProductSyncService::resolveMultiSelectOptionValues().
     *
     * Reads the raw formatted value directly (not via attributeValue(),
     * which only ever returns an array-shaped value's first element) —
     * a multiselect PIM attribute's stored value is a JSON array of codes.
     */
    private function resolveMultiSelectOptionValues(TikTokAttributeMapping $mapping, Product $product, ?int $channelId): array
    {
        if (!$mapping->attribute) {
            return [];
        }

        // localeCode: 'th' matches every other value lookup in this class —
        // บั๊กจริงที่เจอจาก code review: เดิมไม่ส่ง localeCode เลยตรงนี้ (ต่าง
        // จาก resolveSingleSelectOptionValue()'s caller ไม่กี่บรรทัดก่อนหน้าที่
        // ส่งถูกต้อง) resolveFormattedAttributeValue() จะ resolve locale_id
        // เป็น null เสมอถ้าไม่ส่ง localeCode มา ทำให้ PIM multiselect attribute
        // ที่เป็น locale-based ไม่มีวัน match แถวที่เก็บไว้จริง (locale_id ไม่
        // null) — ค่าจะดูเหมือน "ไม่มีค่า" เสมอทั้งที่สินค้ามีข้อมูลจริง
        $raw = $this->resolveFormattedAttributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');
        $codes = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?: []);

        if (!is_array($codes) || $codes === []) {
            return [];
        }

        $optionIdByCode = AttributeOption::where('attribute_id', $mapping->attribute_id)
            ->whereIn('code', $codes)
            ->pluck('id', 'code');

        if ($optionIdByCode->isEmpty()) {
            return [];
        }

        $tiktokValueByOptionId = TikTokAttributeOptionMapping::where('tiktok_attribute_mapping_id', $mapping->id)
            ->whereIn('attribute_option_id', $optionIdByCode->values())
            ->pluck('tiktok_option_value', 'attribute_option_id');

        $resolved = [];
        foreach ($codes as $code) {
            $optionId = $optionIdByCode->get($code);
            $value = $optionId ? $tiktokValueByOptionId->get($optionId) : null;
            if ($value !== null) {
                $resolved[] = $value;
            }
        }

        return $resolved;
    }
}
