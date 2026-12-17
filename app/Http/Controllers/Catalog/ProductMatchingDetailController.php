<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Services\Catalog\AttributeValueFormatter;
use App\Services\Catalog\LocaleFallback;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailService;
use App\Services\Marketplace\Listings\Details\MarketplaceListingPostmanExport;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use RuntimeException;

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
