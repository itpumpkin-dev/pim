<?php

namespace App\Services\Shopee;

use App\Models\AttributeOption;
use App\Models\Product;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeAttributeMapping;
use App\Models\ShopeeAttributeOptionMapping;
use App\Models\ShopeeBrand;
use App\Services\Marketplace\Listings\LinkedListingResolver;
use App\Services\Marketplace\PreviewsPayload;
use App\Services\Marketplace\ResolvesProductAttributeValues;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * Orchestrates pushing one product to one shop — mirrors
 * LazadaProductSyncService's shape, but two structural differences forced by
 * Shopee's own API surface (confirmed live, 2026-08-14, against real
 * get_attribute_tree/get_channel_list calls — see ShopeeClient):
 *
 * 1. Shopee has no documented "find item by our own SKU" endpoint the way
 *    Lazada's /products/get?sku_seller_list= exists. So create-vs-update and
 *    deactivate/status-check all key off product_platform_shops.
 *    platform_item_id, which *we* set right after a successful addItem() —
 *    not re-derived from Shopee on every call like Lazada's findProductMatch().
 *    This means syncLiveStatus() here can only confirm items we already know
 *    we pushed; it can't discover one pushed outside this app the way
 *    Lazada's SellerSku-matching sync can.
 * 2. Every logistics channel on this account was confirmed live to be
 *    fee_type=SIZE_INPUT (Shopee computes the buyer's shipping cost from
 *    package size, not a seller-set flat fee) — so logistic_info only needs
 *    each enabled channel's id + enabled:true, no shipping_fee.
 *
 * Everything else here (buildPayload's exact field names, addItem's other
 * required fields) is NOT yet confirmed against a live write — see
 * ShopeeClient::addItem()'s docblock.
 */
class ShopeeProductSyncService
{
    use PreviewsPayload;
    use ResolvesProductAttributeValues;

    public function __construct(private readonly ShopeeClient $client)
    {
    }

    /**
     * Set by uploadVideoToShopee() when the video upload failed but the
     * rest of push() carried on anyway — see that method's docblock. Reset
     * at the start of every push() so a warning from a previous call can
     * never leak into a later one on the same service instance.
     */
    private ?string $lastVideoUploadWarning = null;

    private bool $contentOnly = false;

    /**
     * The next push() updates the listing already on the platform only (never creates one) and
     * leaves its stock as it is — the E-Commerce work grid's push (EcommercePush).
     */
    public function contentOnly(): static
    {
        $this->contentOnly = true;

        return $this;
    }

    /**
     * logistics_channel_id => logistics_channel_name, populated by
     * enabledLogisticsChannelIds() — kept around only so
     * withoutOverLimitChannel() can map the channel *name* Shopee's error
     * message names back to the id buildPayload() actually sent (see that
     * method's own docblock for why nothing more structured is available).
     */
    private array $logisticsChannelNames = [];

    public static function forShop(SalesPlatformShop $shop): self
    {
        $account = $shop->shopeeCredentials();
        if (!$account) {
            throw new RuntimeException("Shop '{$shop->name}' has no linked Shopee account.");
        }

        return new self(new ShopeeClient($account));
    }

    /**
     * Gathers our own data into Shopee's add_item payload shape. Read-only —
     * safe to call any time for inspection. resolveAttributes() below does
     * check the category's live mandatory attribute_list (get_attribute_tree)
     * and now auto-fills free-text, single-select, and multi-select attribute
     * types (see that method's own docblock) — only whatever's still
     * genuinely unmapped or unresolvable surfaces here as a `missing` entry,
     * thrown as one clear error before ever attempting a live write, rather
     * than a raw product_error_attr rejection from Shopee itself.
     */
    public function buildPayload(Product $product, SalesPlatformShop $shop): array
    {
        $shopeeCategoryId = $this->resolveShopeeCategoryId($product);

        // Admin-configurable (ShopeeAttributeMappingController) — replaces
        // the old hardcoded pname/price_std/qty/weight_pcs/
        // product_details_features/attribute_6/length_pcs/width_pcs/
        // height_pcs lookups. Fetched once and reused by resolveAttributes()
        // below for the `shopee_attribute` group.
        $mappings = ShopeeAttributeMapping::with(['attribute', 'shopeeAttribute'])->orderBy('sort_order')->get();

        $name = $this->resolveMappedField($mappings, 'name', $product, $shop->channel_id, localeCode: 'th');
        $price = $this->resolveMappedField($mappings, 'price', $product, $shop->channel_id);
        // Full `pgallery` list when the product has one, falling back to
        // the single legacy `pimage` — see ResolvesProductAttributeValues::
        // resolveProductImageUrls(). Not part of the target_field mapping
        // system (see ShopeeAttributeMappingController's docblock) — Shopee
        // already pulls the whole gallery dynamically, a different
        // (multi-value) mechanism than the single-value fields below.
        // Shopee takes at most 9 product images (seller-centre rule) — trim instead of failing the push
        $imageUrls = array_slice($this->resolveProductImageUrls($product, $shop->channel_id), 0, 9);
        $qty = $this->resolveMappedField($mappings, 'qty', $product, $shop->channel_id);
        $weight = $this->resolveMappedField($mappings, 'weight', $product, $shop->channel_id);
        // Falls back to $name only when a product has no mapped content yet,
        // since Shopee's `description` is a required field (confirmed live:
        // add_item rejects a missing one) and this app doesn't pre-validate
        // that the way Lazada's buildPayload() does for its own mandatory
        // fields.
        $description = $this->resolveMappedField($mappings, 'description', $product, $shop->channel_id, localeCode: 'th') ?: $name;
        // Shopee's video_upload_id is optional (per the product form: no
        // `*`), so this stays null and gets filtered out of the payload
        // entirely for any product with no mapped video attribute/value.
        $videoUrl = $this->resolveMappedField($mappings, 'video', $product, $shop->channel_id);

        if (!$name || !$price) {
            $this->problem("Product '{$product->sku}' is missing a name or price — cannot push to Shopee.");
        }

        if (empty($imageUrls)) {
            $this->problem("Product '{$product->sku}' has no image — Shopee requires at least one.");
        }

        $enabledChannelIds = $this->enabledLogisticsChannelIds();
        if (empty($enabledChannelIds)) {
            $this->problem("Shop '{$shop->name}' has no enabled Shopee logistics channel — cannot push.");
        }

        $attributes = $this->resolveAttributes($mappings, $product, $shop->channel_id, $shopeeCategoryId);
        if (!empty($attributes['missing'])) {
            $this->problem(
                'Shopee category requires attribute(s) this app has no data for and cannot auto-fill: '
                .implode(', ', $attributes['missing'])
                .' — often a regulatory requirement (e.g. Thai TIS certification) for this category. '
                .'Provide these manually or map this product to a less-restricted category instead.'
            );
        }

        $dimension = array_filter([
            'package_length' => $this->resolveMappedField($mappings, 'length', $product, $shop->channel_id),
            'package_width' => $this->resolveMappedField($mappings, 'width', $product, $shop->channel_id),
            'package_height' => $this->resolveMappedField($mappings, 'height', $product, $shop->channel_id),
        ]);

        // เดิม resolveBrand() ค้นหา "No Brand" placeholder ของหมวดหมู่นี้ผ่าน
        // live get_brand_list call แทน — ยังไม่เคยใช้ mapping ของ attribute_options
        // เลยจริงๆ (ดู docblock เก่าของมัน: "not yet supported by this auto-push")
        // ตอนนี้แทนที่ด้วย resolveShopeeBrandId() ที่ใช้ override เฉพาะ product
        // หรือ mapping ของ pbrand จริงๆ แทน — ต้องมีค่าเสมอก่อน push ได้ (ดู
        // ProductController::hasMarketplaceBrandMapped()) รวมถึงกรณีที่แอดมิน
        // ตั้งใจ map ไปที่แถว "No Brand" ของ Shopee เอง (ถ้า sync มาแล้วมีแถวนั้นจริง)
        // — ยังเป็นการเลือกที่ชัดเจนของแอดมิน ไม่ใช่ auto-detect แบบเดิมอีกต่อไป
        $shopeeBrandId = $this->resolveShopeeBrandId($product);
        $brand = ['brand_id' => $shopeeBrandId, 'original_brand_name' => ShopeeBrand::find($shopeeBrandId)?->name ?? ''];

        return array_filter([
            'item_name' => $name,
            'description' => $description,
            'category_id' => $shopeeCategoryId,
            'item_sku' => $product->sku,
            'weight' => (float) ($weight ?: 0.1),
            'brand' => $brand,
            // Confirmed live, 2026-08-14: Shopee rejected the previous
            // price_info[{currency, original_price}] shape with
            // "invalid field original_price, value must Not Null" — that
            // nested/multi-currency shape is for cross-border sellers; this
            // shop is domestic Thai, so the flat field is what's expected.
            'original_price' => (float) $price,
            'attribute_list' => $attributes['attribute_list'],
            'seller_stock' => [
                ['stock' => (int) ($qty ?? 0)],
            ],
            // Still our own storage URL at this point — push() swaps it for
            // a real Shopee image_id via uploadImagesToShopee() below.
            // Kept out of this method so buildPayload() stays
            // side-effect-free/safe to call anytime for inspection.
            'image' => ['image_id_list' => $imageUrls],
            // Still our own storage URL at this point, same reasoning as
            // `image` above — push()'s uploadVideoToShopee() swaps it for
            // the real Shopee video_upload_id (a multi-step upload-then-
            // transcode flow, see ShopeeClient::uploadVideo()) before this
            // payload is sent. v2.product.add_item's own docs (confirmed
            // 2026-08-22) show this as a flat `video_upload_id` array of at
            // most one string — not the nested `video_info`/`video_id`
            // shape this used to guess.
            'video_upload_id' => $videoUrl ? [$videoUrl] : null,
            'logistic_info' => array_map(
                fn ($id) => ['logistic_id' => $id, 'enabled' => true],
                $enabledChannelIds
            ),
            'dimension' => count($dimension) === 3 ? array_map('intval', $dimension) : null,
        ], fn ($v) => $v !== null && $v !== []);
    }

    /**
     * A product's own `shopee_category_id` override (set directly from
     * Shopee's synced tree on the Edit Product page) wins when present;
     * otherwise falls back to whichever of the product's PIM categories has
     * a Shopee mapping configured (the shared, category-level default every
     * product without its own override still relies on).
     */
    private function resolveShopeeCategoryId(Product $product): int
    {
        if ($product->shopee_category_id) {
            return (int) $product->shopee_category_id;
        }

        $category = $product->categories()->whereNotNull('shopee_category_id')->first();
        if (!$category) {
            throw new RuntimeException("Product '{$product->sku}' has no category mapped to a Shopee category yet.");
        }

        return (int) $category->shopee_category_id;
    }

    /**
     * See ShopeeClient::uploadImage() — a real write (uploads to Shopee's
     * media space) kept out of buildPayload() for the same reason
     * LazadaProductSyncService::uploadImagesToLazada() is separate.
     */
    private function uploadImagesToShopee(array $payload): array
    {
        if (!empty($payload['image']['image_id_list'])) {
            $payload['image']['image_id_list'] = array_map(
                fn (string $url) => $this->client->uploadImage($url),
                $payload['image']['image_id_list']
            );
        }

        return $payload;
    }

    /**
     * See ShopeeClient::uploadVideo()'s docblock — a real write (uploads to
     * Shopee's media space, then waits on their own transcoding) kept out of
     * buildPayload() for the same reason uploadImagesToShopee() above is.
     * Slower than an image upload (transcoding isn't instant) — expect this
     * step alone to add real seconds to push() for any product carrying a
     * video, not just the usual HTTP round-trip.
     */
    private function uploadVideoToShopee(array $payload): array
    {
        if (!empty($payload['video_upload_id'][0])) {
            try {
                $payload['video_upload_id'] = [$this->client->uploadVideo($payload['video_upload_id'][0])];
            } catch (\Throwable $e) {
                // Best-effort, not fatal: Shopee's Media/Video Upload API
                // needs a separate, app-level permission grant beyond basic
                // Product API access — Shopee returns error_permission/"no
                // permission" when it's missing (confirmed live 2026-08-24),
                // and that's an account/Partner-Center setting, not
                // something a retry or a code fix here can resolve. A shop
                // without that grant should still get everything else about
                // the product pushed rather than being fully blocked by one
                // optional field — drop video_upload_id from the payload and
                // surface the failure via lastVideoUploadWarning() so push()
                // can note it on the result instead of silently losing it.
                Log::warning('Shopee video upload failed — pushing the product without its video.', [
                    'error' => $e->getMessage(),
                ]);
                $this->lastVideoUploadWarning = $e->getMessage();
                unset($payload['video_upload_id']);
            }
        }

        return $payload;
    }

    /** Tags a push() result with the last video-upload failure, if any — see uploadVideoToShopee(). */
    private function withVideoWarning(array $result): array
    {
        if ($this->lastVideoUploadWarning !== null) {
            $result['_video_upload_warning'] = $this->lastVideoUploadWarning;
        }

        return $result;
    }

    /**
     * FIRES A REAL, LIVE WRITE TO SHOPEE — creates or edits an actual
     * listing on the seller's storefront, visible to real customers. Only
     * call this with the user's explicit, specific go-ahead on a real
     * product — this method has never actually been called; addItem()'s own
     * docblock has the full caveat.
     *
     * Create vs. update is decided from our own cached platform_item_id
     * (see this class's docblock for why, unlike Lazada, this can't ask
     * Shopee directly first) — if update fails because that cached id is no
     * longer valid Shopee-side, this falls back to creating fresh rather
     * than surfacing an opaque failure.
     */
    public function push(Product $product, SalesPlatformShop $shop): array
    {
        $this->lastVideoUploadWarning = null;

        $payload = $this->buildPayload($product, $shop);
        $payload = $this->uploadImagesToShopee($payload);
        $payload = $this->uploadVideoToShopee($payload);

        $cachedItemId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        // Product Matching: never pushed from here, but the product is already
        // linked to an existing Shopee listing on this shop → update that item
        // instead of creating a duplicate. No create fallback on failure (that
        // would be exactly the duplicate this avoids) — the error surfaces.
        $linkedItemId = $cachedItemId ? null : app(LinkedListingResolver::class)->itemIdFor($product->id, $shop->id, requireNoVariant: true);
        if ($this->contentOnly) {
            $itemId = $cachedItemId ?: $linkedItemId;
            if (! $itemId) {
                throw new RuntimeException("Product '{$product->sku}' is not on '{$shop->name}' yet — this push only updates a listing that is there.");
            }
            unset($payload['seller_stock']);

            // no create fallback: an item that no longer resolves is an error here
            return $this->withVideoWarning($this->submitToShopee(
                fn (array $p) => $this->client->updateItem([...$p, 'item_id' => (int) $itemId]),
                $payload
            ));
        }
        if ($linkedItemId) {
            $result = $this->submitToShopee(
                fn (array $p) => $this->client->updateItem([...$p, 'item_id' => (int) $linkedItemId]),
                $payload
            );
            DB::table('product_platform_shops')->updateOrInsert(
                ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
                ['platform_item_id' => $linkedItemId, 'updated_at' => now()]
            );

            return $this->withVideoWarning($result);
        }

        if ($cachedItemId) {
            try {
                return $this->withVideoWarning($this->submitToShopee(
                    fn (array $p) => $this->client->updateItem([...$p, 'item_id' => (int) $cachedItemId]),
                    $payload
                ));
            } catch (\Throwable $e) {
                // Cached item_id no longer resolves on Shopee's side (e.g.
                // deleted outside this app) — fall through to create fresh
                // rather than leaving this product stuck unable to push.
                // (Also reached if submitToShopee()'s own one retry still
                // failed — addItem() below gets its own fresh chance at the
                // same channel-drop retry, via the same helper.)
            }
        }

        $result = $this->submitToShopee(fn (array $p) => $this->client->addItem($p), $payload);

        $newItemId = $result['response']['item_id'] ?? null;
        if ($newItemId) {
            DB::table('product_platform_shops')->updateOrInsert(
                ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
                ['platform_item_id' => (string) $newItemId, 'updated_at' => now()]
            );
        }

        return $this->withVideoWarning($result);
    }

    /**
     * FIRES A REAL, LIVE WRITE TO SHOPEE — hides an actual listing from the
     * storefront. Same explicit-go-ahead rule as push(). Requires a cached
     * platform_item_id (see this class's docblock) — nothing to deactivate
     * without one.
     */
    public function deactivate(Product $product, SalesPlatformShop $shop): array
    {
        $itemId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        if (!$itemId) {
            throw new RuntimeException("Product '{$product->sku}' has never been pushed to '{$shop->name}' — nothing to deactivate.");
        }

        return $this->client->unlistItem((int) $itemId);
    }

    /**
     * FIRES A REAL, LIVE WRITE TO SHOPEE — permanently deletes an actual
     * listing. Cannot be undone from Shopee's side, unlike deactivate()
     * above which only hides it. Requires a cached platform_item_id, same
     * as deactivate() — nothing to delete without one.
     *
     * Clears platform_item_id/status on the product_platform_shops row
     * afterward (the id Shopee just deleted is no longer meaningful) so a
     * future push() falls through to addItem() and creates a fresh
     * listing, instead of calling updateItem() against a dead id.
     */
    public function delete(Product $product, SalesPlatformShop $shop): array
    {
        $itemId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        if (!$itemId) {
            throw new RuntimeException("Product '{$product->sku}' has never been pushed to '{$shop->name}' — nothing to delete.");
        }

        $result = $this->client->deleteItem((int) $itemId);

        DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->update(['platform_item_id' => null, 'status' => null, 'platform_status' => null, 'updated_at' => now()]);

        return $result;
    }

    /**
     * Real-time single-item status check against our cached platform_item_id
     * — see this class's docblock for why this can't ask Shopee to find the
     * item by SKU the way Lazada's checkLiveStatus() does. Read-only against
     * Shopee; the only write is refreshing our own cache.
     *
     * @return array{is_live: bool, never_pushed: bool, status: string|null}
     */
    public function checkLiveStatus(Product $product, SalesPlatformShop $shop): array
    {
        $itemId = DB::table('product_platform_shops')
            ->where('product_id', $product->id)
            ->where('sales_platform_shop_id', $shop->id)
            ->value('platform_item_id');

        if (!$itemId) {
            return ['is_live' => false, 'never_pushed' => true, 'status' => null];
        }

        $response = $this->client->getItemBaseInfo([(int) $itemId]);
        $item = $response['response']['item_list'][0] ?? null;

        $status = $item['item_status'] ?? null;
        $isLive = strtoupper((string) $status) === 'NORMAL';

        DB::table('product_platform_shops')->updateOrInsert(
            ['product_id' => $product->id, 'sales_platform_shop_id' => $shop->id],
            ['status' => $isLive ? 'live' : null, 'platform_status' => $status, 'platform_item_id' => (string) $itemId, 'last_synced_at' => now(), 'updated_at' => now()]
        );

        return ['is_live' => $isLive, 'never_pushed' => false, 'status' => $status];
    }

    /**
     * Refreshes product_platform_shops.status/last_synced_at for every row
     * already linked to this shop, from Shopee's own current item list.
     * FIRES A REAL WRITE, but only to our own database — reads from Shopee.
     *
     * Limitation vs. Lazada's equivalent (see this class's docblock): only
     * confirms rows we already have a platform_item_id for. Can't discover a
     * product pushed to this shop from outside this app.
     *
     * @return array{matched: int, total_live: int}
     */
    public function syncLiveStatus(SalesPlatformShop $shop): array
    {
        $liveItemIds = [];
        $offset = 0;
        $pageSize = 50;

        do {
            $response = $this->client->getItemList($offset, $pageSize, 'NORMAL');
            foreach ($response['response']['item'] ?? [] as $item) {
                $liveItemIds[] = (string) $item['item_id'];
            }

            $hasMore = (bool) ($response['response']['has_next_page'] ?? false);
            $offset += $pageSize;

            if ($hasMore) {
                usleep(300_000);
            }
        } while ($hasMore);

        $now = now();

        $matched = DB::table('product_platform_shops')
            ->where('sales_platform_shop_id', $shop->id)
            ->whereIn('platform_item_id', $liveItemIds)
            ->update(['status' => 'live', 'last_synced_at' => $now, 'updated_at' => $now]);

        // Anything previously marked live for this shop but not seen in this
        // sync is no longer live — same reset (not delete) reasoning as
        // LazadaProductSyncService::syncLiveStatus().
        DB::table('product_platform_shops')
            ->where('sales_platform_shop_id', $shop->id)
            ->where('status', 'live')
            ->whereNotIn('platform_item_id', $liveItemIds)
            ->update(['status' => null, 'platform_status' => null, 'last_synced_at' => $now]);

        return ['matched' => $matched, 'total_live' => count($liveItemIds)];
    }

    /**
     * Confirmed live, 2026-08-14: every logistics channel on the tested
     * account is fee_type=SIZE_INPUT (Shopee computes the buyer's shipping
     * cost from package size), so enabling a channel needs nothing beyond
     * its id — no shipping_fee to compute or supply.
     *
     * Also stashes id => name into $logisticsChannelNames for
     * withoutOverLimitChannel() — get_channel_list carries no price-limit
     * field for any channel (confirmed live checking the real response),
     * so that's the only use this raw list has beyond the ids themselves.
     */
    private function enabledLogisticsChannelIds(): array
    {
        $response = $this->client->getChannelList();
        $channels = collect($response['response']['logistics_channel_list'] ?? []);

        $this->logisticsChannelNames = $channels->pluck('logistics_channel_name', 'logistics_channel_id')->all();

        return $channels
            ->where('enabled', true)
            ->pluck('logistics_channel_id')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * Shopee's product.error_busi "The max price of the product is over max
     * limit" rejection (seen live pushing a high-priced item through a
     * COD/self-pickup channel — e.g. "SPX Express - ผู้ซื้อรับที่จุดบริการ
     * SPX") names the offending channel only as free text ("Channel detail:
     * <name>") — no channel_id, no threshold, nothing structured, and
     * get_channel_list exposes no price-limit field to check ahead of time
     * either (confirmed against the real response — only weight/dimension
     * limits are there). This can only be discovered by Shopee rejecting a
     * real attempt.
     *
     * Parses that name back out and maps it to the id buildPayload() sent
     * via $logisticsChannelNames (populated by enabledLogisticsChannelIds()
     * earlier in this same push()), returning a copy of $payload with just
     * that one channel dropped from logistic_info. Returns null — meaning
     * "don't retry, let the original exception surface" — when the message
     * doesn't match this exact error shape, the name doesn't resolve to a
     * channel we actually sent, or dropping it would leave zero channels
     * enabled (Shopee rejects that too, so retrying would just trade one
     * error for another).
     */
    private function withoutOverLimitChannel(array $payload, string $errorMessage): ?array
    {
        if (!str_contains($errorMessage, 'max price') || !preg_match('/Channel detail:\s*(.+)$/u', $errorMessage, $matches)) {
            return null;
        }

        $channelId = array_search(trim($matches[1]), $this->logisticsChannelNames, true);
        if ($channelId === false) {
            return null;
        }

        $remaining = array_values(array_filter(
            $payload['logistic_info'] ?? [],
            fn (array $entry) => $entry['logistic_id'] !== $channelId
        ));

        if (empty($remaining) || count($remaining) === count($payload['logistic_info'] ?? [])) {
            return null;
        }

        $payload['logistic_info'] = $remaining;

        return $payload;
    }

    /**
     * Wraps one live write call (addItem()/updateItem()) with exactly one
     * automatic retry via withoutOverLimitChannel() — see that method's
     * docblock for what it recognizes and why only one retry (not a loop
     * until success): a second distinct over-limit channel on the same
     * product is an edge case rare enough not to warrant the complexity/risk
     * of repeatedly re-parsing and stripping channels from a live payload.
     */
    private function submitToShopee(callable $call, array $payload): array
    {
        try {
            return $call($payload);
        } catch (\Throwable $e) {
            $retryPayload = $this->withoutOverLimitChannel($payload, $e->getMessage());
            if ($retryPayload === null) {
                throw $e;
            }

            Log::warning('Shopee rejected a logistics channel for exceeding its price limit — retrying without it.', [
                'error' => $e->getMessage(),
            ]);

            return $call($retryPayload);
        }
    }

    /**
     * Confirmed live, 2026-08-14: add_item rejected with
     * product.error_invalid_brand ("Brand information required") for a real
     * category on this shop without a `brand` object — get_brand_list's
     * `is_mandatory` flag is what actually determines whether that's
     * required, and it varies per category (unlike Lazada, which has one
     * universal "No Brand" string that works everywhere). This looks for
     * that category's own generic "no brand" entry — present as
     * brand_id=0/"NoBrand" for the category tested — and only sends a brand
     * object at all when one exists or the category doesn't require it.
     *
     * Returns null (omit `brand` entirely) when the category has no
     * mandatory brand requirement. Throws when it does but no generic
     * option exists — same "can't auto-fill, surface a clear error instead
     * of guessing a real brand" fallback Lazada's own buildPayload() accepts
     * for attributes outside its SKU_FIELD_SOURCE map.
     */
    /**
     * A product's own `shopee_brand_id` override (set directly from
     * Shopee's synced brand list on the Edit Product page) wins when
     * present; otherwise falls back to whichever marketplace brand this
     * product's `pbrand` attribute value's AttributeOption is mapped to
     * (the shared, brand-option-level default every product without its
     * own override still relies on) — same resolve-then-throw shape as
     * resolveShopeeCategoryId().
     */
    private function resolveShopeeBrandId(Product $product): int
    {
        if ($product->shopee_brand_id) {
            return (int) $product->shopee_brand_id;
        }

        $mapped = $this->mappedBrandOptionId($product, 'shopee_brand_id');
        if ($mapped === null) {
            $this->problem("Product '{$product->sku}' has no brand mapped to a Shopee brand yet.");

            return 0; // preview only — a push stopped above
        }

        return (int) $mapped;
    }

    /**
     * Confirmed live, 2026-08-14: add_item rejected with product_error_busi
     * ("Attribute \"TIS No.\" is mandatory required") for the Power
     * Generators category — a Thai TIS/มอก. safety-certification field this
     * app had no data source for at all at the time. Rather than let each
     * mandatory attribute surface one at a time across repeated live push
     * attempts (Shopee's add_item appears to validate and reject on the
     * first failing field, not report every gap at once), this checks the
     * category's full attribute schema up front — read-only, safe to call
     * anytime — building the real attribute_list from whatever's mapped via
     * ShopeeAttributeMapping (admin-configurable, see
     * ShopeeAttributeMappingController — replaces the old hardcoded
     * SHOPEE_ATTRIBUTE_SOURCE const), and collecting the rest (still
     * genuinely unfillable) into one clear error before ever attempting a
     * live write.
     *
     * FREE_TEXT_FILED (input_type 3) sends a plain `original_value_name`.
     * Dropdown/combo-box (input_type 1/2/4/5, opened up for mapping — see
     * ShopeeAttributeMappingController's docblock) sends `value_id` instead,
     * resolved via ShopeeAttributeOptionMapping — shape confirmed live
     * 2026-09-08 (see ShopeeAttribute's docblock): `{value_id: int}` per
     * entry, several entries for a multi-select. Falls through to treating
     * an unmapped/unresolvable select-type value as simply absent (same as
     * free text) rather than erroring — a PIM value with no chosen option
     * mapping isn't this method's problem to solve.
     *
     * @param \Illuminate\Support\Collection<int, ShopeeAttributeMapping> $mappings same collection buildPayload() already fetched
     * @return array{attribute_list: list<array{attribute_id: int, attribute_value_list: list<array{original_value_name: string}|array{value_id: int}>}>, missing: list<string>}
     */
    private function resolveAttributes(\Illuminate\Support\Collection $mappings, Product $product, ?int $channelId, int $categoryId): array
    {
        $response = $this->client->getAttributeTree([$categoryId]);
        $schema = $response['response']['list'][0]['attribute_tree'] ?? [];

        $mappingsByShopeeAttributeId = $mappings->where('target_field', 'shopee_attribute')->groupBy('shopee_attribute_id');

        $attributeList = [];
        $missing = [];

        foreach ($schema as $attr) {
            $attributeValueList = null;

            foreach ($mappingsByShopeeAttributeId->get($attr['attribute_id'], collect()) as $mapping) {
                if (!$mapping->attribute) {
                    continue;
                }

                // input_type comes from our own cached ShopeeAttribute row
                // (kept in sync by syncShopeeAttributes()), not re-parsed
                // from $attr here — same source
                // ShopeeAttributeMappingController::update() already
                // validated the mapped PIM attribute's type against.
                $inputType = (int) ($mapping->shopeeAttribute->input_type ?? 3);

                if (in_array($inputType, [4, 5], true)) {
                    // MULTI_DROP_DOWN / MULTI_COMBO_BOX
                    $values = $this->resolveMultiSelectOptionValues($mapping, $product, $channelId);
                    if ($values !== []) {
                        $attributeValueList = array_map(fn ($v) => ['value_id' => (int) $v], $values);
                        break;
                    }

                    continue;
                }

                if (in_array($inputType, [1, 2], true)) {
                    // SINGLE_DROP_DOWN / SINGLE_COMBO_BOX
                    $rawCode = $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');
                    $value = $this->resolveSingleSelectOptionValue($mapping, $rawCode);
                    if ($value !== null) {
                        $attributeValueList = [['value_id' => (int) $value]];
                        break;
                    }

                    continue;
                }

                // localeCode: 'th' matches every other attributeValue() call
                // in this class (e.g. pname) — a locale-based PIM attribute
                // mapped here would otherwise silently resolve to null
                // forever, the same class of bug already found and fixed
                // this session for WooCommerceProductSyncService::buildPayload().
                $candidate = $this->attributeValue($product, $mapping->attribute->code, $channelId, localeCode: 'th');
                if ($candidate !== null && $candidate !== '') {
                    // FREE_TEXT_FILED shape (input_type 3, confirmed live for
                    // all three TIS fields) — a plain original_value_name, no
                    // value_id since there's no predefined list to pick from.
                    $attributeValueList = [['original_value_name' => $candidate]];
                    break;
                }
            }

            if ($attributeValueList !== null) {
                $attributeList[] = [
                    'attribute_id' => $attr['attribute_id'],
                    'attribute_value_list' => $attributeValueList,
                ];

                continue;
            }

            if (!empty($attr['mandatory'])) {
                $missing[] = $attr['name'];
            }
        }

        return ['attribute_list' => $attributeList, 'missing' => $missing];
    }

    /**
     * Translates one product's stored AttributeOption code (the same
     * convention `pbrand` uses — see ResolvesProductAttributeValues::
     * mappedBrandOptionId()'s docblock) into the value_id Shopee's schema
     * expects for a SINGLE_DROP_DOWN/SINGLE_COMBO_BOX attribute, via the
     * admin-configured ShopeeAttributeOptionMapping row for this specific
     * (attribute -> Shopee attribute) mapping. Returns null (treated as "no
     * value", not an error) if the code doesn't resolve to a known option or
     * that option has no Shopee counterpart chosen yet — mirror of
     * LazadaProductSyncService::resolveSingleSelectOptionValue(), simplified
     * (no label needed here — unlike Lazada's `brand` field, nothing in this
     * class's push path reads a select-type attribute's label back out).
     */
    private function resolveSingleSelectOptionValue(ShopeeAttributeMapping $mapping, ?string $rawCode): ?string
    {
        if ($rawCode === null || $rawCode === '') {
            return null;
        }

        $optionId = AttributeOption::where('attribute_id', $mapping->attribute_id)->where('code', $rawCode)->value('id');
        if (!$optionId) {
            return null;
        }

        return ShopeeAttributeOptionMapping::where('shopee_attribute_mapping_id', $mapping->id)
            ->where('attribute_option_id', $optionId)
            ->value('shopee_option_value');
    }

    /**
     * Same idea as resolveSingleSelectOptionValue() but for MULTI_DROP_DOWN/
     * MULTI_COMBO_BOX, which store several option codes at once — mirror of
     * LazadaProductSyncService::resolveMultiSelectOptionValues().
     *
     * Reads the raw formatted value directly (not via attributeValue(),
     * which only ever returns an array-shaped value's first element) —
     * a multiselect PIM attribute's stored value is a JSON array of codes.
     */
    private function resolveMultiSelectOptionValues(ShopeeAttributeMapping $mapping, Product $product, ?int $channelId): array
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

        $shopeeValueByOptionId = ShopeeAttributeOptionMapping::where('shopee_attribute_mapping_id', $mapping->id)
            ->whereIn('attribute_option_id', $optionIdByCode->values())
            ->pluck('shopee_option_value', 'attribute_option_id');

        $resolved = [];
        foreach ($codes as $code) {
            $optionId = $optionIdByCode->get($code);
            $value = $optionId ? $shopeeValueByOptionId->get($optionId) : null;
            if ($value !== null) {
                $resolved[] = $value;
            }
        }

        return $resolved;
    }
}
