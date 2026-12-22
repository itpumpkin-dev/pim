<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\LocaleFallback;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaProductSyncService;
use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailService;
use App\Services\Marketplace\Listings\Details\MarketplaceListingPostmanExport;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeProductSyncService;
use App\Services\TikTok\TikTokClient;
use App\Services\TikTok\TikTokProductSyncService;
use App\Services\WooCommerce\WooCommerceProductSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

/**
 * "รายละเอียด" dialog of the Product Matching page — JSON endpoints.
 *
 *  - show:    the listing item's full detail (marketplace_listing_details),
 *             fetched on demand (read-only marketplace calls) when missing
 *             or older than the TTL — products.list_products.
 *  - refresh: the same, always re-fetched — products.edit_products.
 *
 * Both need access to the listing's shop (403 otherwise) and answer 200
 * even when the marketplace call failed: `detail.fetch_error` is set and the
 * previous good data (if any) is still returned. Plus, when the listing is
 * linked, a light PIM summary of the linked product(s) for side-by-side
 * comparison. `raw` is not part of these payloads (it runs to tens of KB).
 *
 *  - raw / rawRefresh: the marketplace API responses as stored (raw, keyed
 *             by endpoint) plus the listing row the listing sync saved — for
 *             the "Raw JSON" dialog, asked for one listing at a time. Same
 *             access rules as show / refresh.
 *
 *  - postman: a Postman collection of the same read-only calls, signed
 *             here and carrying the shop's access token (never the app
 *             secret) — Administrators only, password re-entered on every
 *             download, audit-logged, throttled.
 */
class ProductMatchingDetailController extends Controller
{
    private const PLATFORM_LABEL = ['lazada' => 'Lazada', 'shopee' => 'Shopee', 'tiktok' => 'TikTok', 'woocommerce' => 'WooCommerce'];

    public function __construct(private readonly MarketplaceListingDetailService $service) {}

    public function show(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeShop($request, $listing);

        return response()->json($this->payload($listing, $this->service->fetch($listing->shop, (string) $listing->item_id)));
    }

    public function refresh(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeShop($request, $listing);

        return response()->json($this->payload($listing, $this->service->fetch($listing->shop, (string) $listing->item_id, force: true)));
    }

    public function raw(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeShop($request, $listing);

        return response()->json($this->rawPayload($listing, $this->service->fetch($listing->shop, (string) $listing->item_id)));
    }

    public function rawRefresh(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeShop($request, $listing);

        return response()->json($this->rawPayload($listing, $this->service->fetch($listing->shop, (string) $listing->item_id, force: true)));
    }

    /**
     * Raw JSON › Attributes: the platform's attribute schema for the item's category, fetched from
     * its API (read-only, kept 10 minutes) — the listing's own category from the platform, else the
     * matched product's. Shown as the API returned it.
     */
    public function rawAttributes(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeShop($request, $listing);
        $platform = MarketplaceListingFetcherResolver::platformKey($listing->shop) ?? $listing->platform;
        $detail = $listing->detail;
        $categoryId = $detail?->category_id ?: ($platform !== 'woocommerce' ? $listing->product?->{"{$platform}_category_id"} : null);

        if ($platform === 'woocommerce') {
            return response()->json(['message' => 'WooCommerce ไม่มีแอตทริบิวต์ตามหมวดหมู่'], 422);
        }
        if (! $categoryId) {
            return response()->json(['message' => 'ยังไม่รู้หมวดหมู่ของสินค้านี้บนแพลตฟอร์ม — กด "ดึงใหม่จาก API" ก่อน'], 422);
        }

        $shop = $listing->shop;
        try {
            [$endpoint, $response] = Cache::remember(
                "raw-json:category-attributes:{$platform}:{$shop->id}:{$categoryId}",
                now()->addMinutes(10),
                fn () => match ($platform) {
                    'lazada' => ['/category/attributes/get', (new LazadaClient($shop->lazadaCredentials() ?? throw new RuntimeException('ร้านนี้ยังไม่ได้เชื่อมบัญชี Lazada')))
                        ->getCategoryAttributes((int) $categoryId, 'th_TH')],
                    'shopee' => ['/api/v2/product/get_attribute_tree', (new ShopeeClient($shop->shopeeCredentials() ?? throw new RuntimeException('ร้านนี้ยังไม่ได้เชื่อมบัญชี Shopee')))
                        ->getAttributeTree([(int) $categoryId], 'th')],
                    'tiktok' => ["/product/202309/categories/{$categoryId}/attributes", (new TikTokClient($shop->tiktokCredentials() ?? throw new RuntimeException('ร้านนี้ยังไม่ได้เชื่อมบัญชี TikTok')))
                        ->getAttributes((string) $categoryId)],
                    default => throw new RuntimeException("ยังไม่รองรับแพลตฟอร์ม {$platform}"),
                },
            );
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'ดึงแอตทริบิวต์จาก API ไม่สำเร็จ: '.$e->getMessage()], 422);
        }

        return response()->json([
            'category_id' => (string) $categoryId,
            'category_name' => $detail?->category_name,
            'response' => [$endpoint => $this->redact($response)],
        ]);
    }

    /**
     * Raw JSON › Payload: what PIM would send if the matched product were pushed to this shop now —
     * the platform's buildPayload(), which only reads the database (images / video are uploaded by
     * push() itself). Nothing is sent.
     */
    public function rawPushPayload(Request $request, MarketplaceListing $listing): JsonResponse
    {
        $this->authorizeShop($request, $listing);
        $platform = MarketplaceListingFetcherResolver::platformKey($listing->shop) ?? $listing->platform;
        $product = $listing->product;
        if (! $product) {
            return response()->json(['message' => 'รายการนี้ยังไม่ได้จับคู่กับสินค้าใน PIM — จับคู่ก่อนจึงจะดู Payload ได้'], 422);
        }
        // a variant goes out with its parent
        $product = $product->parent ?? $product;

        // no platform category in PIM yet (neither on the product nor through its categories): use
        // the one the item has on the platform — on this in-memory copy only, never saved
        $categorySource = 'pim';
        $listingCategory = $listing->detail?->category_id;
        if ($platform !== 'woocommerce' && ! $product->{"{$platform}_category_id"} && $listingCategory
            && ! $product->categories()->whereNotNull("{$platform}_category_id")->exists()) {
            $product->{"{$platform}_category_id"} = (int) $listingCategory;
            $categorySource = 'listing';
        }

        try {
            $service = match ($platform) {
                'lazada' => LazadaProductSyncService::forShop($listing->shop),
                'shopee' => ShopeeProductSyncService::forShop($listing->shop),
                'tiktok' => TikTokProductSyncService::forShop($listing->shop),
                'woocommerce' => WooCommerceProductSyncService::forShop($listing->shop),
                default => throw new RuntimeException("ยังไม่รองรับแพลตฟอร์ม {$platform}"),
            };
            // what is still missing (name, price, brand, a mandatory attribute, …) is listed, not fatal
            ['payload' => $payload, 'problems' => $problems] = $service->previewPayload($product, $listing->shop);
        } catch (Throwable $e) {
            report($e);

            return response()->json(['message' => 'สร้าง Payload ไม่สำเร็จ: '.$e->getMessage()], 422);
        }

        return response()->json([
            'product' => ['id' => $product->id, 'sku' => $product->sku],
            // 'listing': the category came from the platform item, PIM has none set yet
            'category_source' => $categorySource,
            // what a push would still stop on
            'problems' => $problems,
            'payload' => $this->redact($payload),
        ]);
    }

    public function postman(Request $request, MarketplaceListing $listing, MarketplaceListingPostmanExport $export): JsonResponse
    {
        $this->authorizeShop($request, $listing);
        $user = $request->user();
        abort_unless($user->isAdministrator(), 403, 'ดาวน์โหลดไฟล์ Postman ได้เฉพาะผู้ดูแลระบบ (Administrator)');

        $request->validate(['password' => ['required', 'string']]);
        if (! Auth::guard('web')->validate(['email' => $user->email, 'password' => $request->string('password')->toString()])) {
            throw ValidationException::withMessages(['password' => 'รหัสผ่านไม่ถูกต้อง']);
        }

        try {
            $collection = $export->build($listing);
        } catch (InvalidArgumentException|RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        // what was exported, never the token itself
        AuditLog::record('postman_export', $listing, null, [
            'platform' => $listing->platform,
            'shop_id' => $listing->sales_platform_shop_id,
            'item_id' => (string) $listing->item_id,
        ]);

        return response()->json($collection, 200, [
            'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'attachment; filename="postman-'.$listing->platform.'-'.$listing->item_id.'.json"',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Field names blanked in the raw responses before they leave the server. */
    private const RAW_REDACTED_KEYS = ['post_password'];

    private function rawPayload(MarketplaceListing $listing, MarketplaceListingDetail $detail): array
    {
        return [
            'listing' => $listing->only([
                'id', 'platform', 'sales_platform_shop_id', 'item_id', 'variant_id', 'seller_sku', 'name', 'status',
                'is_active', 'price', 'quantity', 'image_url', 'url', 'product_id', 'match_method', 'matched_at',
                'pack_quantity', 'last_synced_at', 'data_changed_at', 'ignored_at', 'ignore_reason',
            ]),
            'shop' => ['id' => $listing->shop->id, 'name' => $listing->shop->name],
            'fetched_at' => $detail->fetched_at?->toIso8601String(),
            'fetch_error' => $detail->fetch_error,
            'raw' => $this->redact($detail->raw ?? []),
        ];
    }

    private function redact(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }
        foreach ($value as $key => $item) {
            $value[$key] = in_array($key, self::RAW_REDACTED_KEYS, true) && $item !== '' && $item !== null ? '[redacted]' : $this->redact($item);
        }

        return $value;
    }

    private function authorizeShop(Request $request, MarketplaceListing $listing): void
    {
        $listing->loadMissing('shop.platform');
        if (! $listing->shop || ! $request->user()?->canAccessShop($listing->shop)) {
            abort(403);
        }
    }

    private function payload(MarketplaceListing $listing, MarketplaceListingDetail $detail): array
    {
        $platform = MarketplaceListingFetcherResolver::platformKey($listing->shop) ?? $listing->platform;

        return [
            'listing' => [
                'id' => $listing->id,
                'item_id' => $listing->item_id,
                'variant_id' => $listing->variant_id,
                'seller_sku' => $listing->seller_sku,
                'name' => $listing->name,
                'url' => $listing->url,
                'platform' => $platform,
                'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
                'shop' => ['id' => $listing->shop->id, 'name' => $listing->shop->name],
            ],
            'detail' => [
                'has_data' => $detail->hasData(),
                'is_stale' => $detail->hasData() && ! $this->service->isFresh($detail),
                'name' => $detail->name,
                'description_text' => $detail->description_text,
                'brand_id' => $detail->brand_id,
                'brand_name' => $detail->brand_name,
                'category_id' => $detail->category_id,
                'category_name' => $detail->category_name,
                'images' => $detail->images ?? [],
                'video_url' => $detail->video_url,
                'attributes' => $detail->getAttribute('attributes') ?? [],
                'package' => $detail->package,
                'variants' => array_map(fn ($v) => ['options' => (object) ($v['options'] ?? [])] + $v, $detail->variants ?? []),
                'status' => $detail->status,
                'listing_url' => $detail->listing_url ?? $listing->url,
                'fetched_at' => $detail->fetched_at?->toIso8601String(),
                'fetch_error' => $detail->fetch_error,
                'fetch_duration_ms' => $detail->fetch_duration_ms,
            ],
            'pim' => $this->pimSummary($listing),
        ];
    }

    /**
     * Linked product(s): sku, name (pname, th first), price / brand (from
     * product_match_index — as of its last rebuild), first image value.
     */
    private function pimSummary(MarketplaceListing $listing): ?array
    {
        $quantities = $listing->product_id !== null
            ? [$listing->product_id => 1]
            : $listing->components()->orderBy('id')->pluck('quantity', 'product_id')->all();
        if ($quantities === []) {
            return null;
        }
        $ids = array_keys($quantities);

        $products = DB::table('products')->whereIn('id', $ids)->pluck('sku', 'id');
        $index = DB::table('product_match_index')->whereIn('product_id', $ids)->get(['product_id', 'price', 'brand_label'])->keyBy('product_id');
        $names = $this->names($ids);
        $images = $this->images($ids);

        $items = [];
        foreach ($ids as $id) {
            if (! isset($products[$id])) {
                continue;
            }
            $items[] = [
                'id' => (int) $id,
                'sku' => $products[$id],
                'name' => $names[$id] ?? null,
                'price' => isset($index[$id]) && $index[$id]->price !== null ? (float) $index[$id]->price : null,
                'brand' => $index[$id]->brand_label ?? null,
                'image_url' => $images[$id] ?? null,
                'quantity' => (int) $quantities[$id],
            ];
        }

        return $items === [] ? null : [
            'type' => $listing->product_id !== null ? 'single' : 'bundle',
            'pack_quantity' => $listing->pack_quantity,
            'products' => $items,
        ];
    }

    /** @return array<int, string> */
    private function names(array $ids): array
    {
        return ProductNameLookup::names($ids, LocaleFallback::baseLocaleId());
    }

    /** @return array<int, string> first non-empty value of an image-type attribute */
    private function images(array $ids): array
    {
        $images = [];
        $rows = DB::table('product_values')
            ->join('attributes', 'attributes.id', '=', 'product_values.attribute_id')
            ->whereIn('product_values.product_id', $ids)
            ->where('attributes.type', 'image')
            ->whereNull('attributes.deleted_at')
            ->whereNull('product_values.channel_id')
            ->whereNotNull('product_values.value')->where('product_values.value', '<>', '')
            ->orderBy('attributes.id')
            ->get(['product_values.product_id', 'product_values.value']);
        foreach ($rows as $row) {
            if (isset($images[$row->product_id])) {
                continue;
            }
            $value = $row->value;
            if (str_starts_with($value, '[')) {
                $decoded = json_decode($value, true);
                $value = is_array($decoded) && is_string($decoded[0] ?? null) ? $decoded[0] : null;
            }
            if (($url = AttributeValueFormatter::resolveStorageUrl($value)) !== null) {
                $images[$row->product_id] = $url;
            }
        }

        return $images;
    }
}
