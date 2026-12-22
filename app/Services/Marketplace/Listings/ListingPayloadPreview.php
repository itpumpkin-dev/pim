<?php

namespace App\Services\Marketplace\Listings;

use App\Models\MarketplaceListing;
use App\Services\Lazada\LazadaProductSyncService;
use App\Services\Shopee\ShopeeProductSyncService;
use App\Services\TikTok\TikTokProductSyncService;
use App\Services\WooCommerce\WooCommerceProductSyncService;
use RuntimeException;

/**
 * What PIM would send if the product a marketplace listing is linked to were pushed to the
 * listing's shop now — the platform's buildPayload() in preview mode (PreviewsPayload: missing
 * data is listed as problems, not fatal; nothing is sent or uploaded). Raw JSON › Payload
 * (ProductMatchingDetailController) and the "จัดการ" dialog's Payload tab
 * (MarketplaceListingAttributeController).
 *
 * When PIM has no platform category for the product yet, the item's own category on the platform
 * is used — on an in-memory copy only, never saved.
 */
class ListingPayloadPreview
{
    /**
     * @return array{product: array{id: int, sku: string}, category_source: 'pim'|'listing', problems: list<string>, payload: array<string, mixed>}
     *
     * @throws RuntimeException the listing is not linked to a single PIM product, or the payload can't be built at all
     */
    public function preview(MarketplaceListing $listing): array
    {
        $listing->loadMissing('shop.platform');
        $platform = MarketplaceListingFetcherResolver::platformKey($listing->shop) ?? $listing->platform;
        $product = $listing->product;
        if (! $product) {
            throw new RuntimeException('รายการนี้ยังไม่ได้จับคู่กับสินค้าใน PIM — จับคู่ก่อนจึงจะดู Payload ได้');
        }
        // a variant goes out with its parent
        $product = $product->parent ?? $product;

        $categorySource = 'pim';
        $listingCategory = $listing->detail?->category_id;
        if ($platform !== 'woocommerce' && ! $product->{"{$platform}_category_id"} && $listingCategory
            && ! $product->categories()->whereNotNull("{$platform}_category_id")->exists()) {
            $product->{"{$platform}_category_id"} = (int) $listingCategory;
            $categorySource = 'listing';
        }

        $service = match ($platform) {
            'lazada' => LazadaProductSyncService::forShop($listing->shop),
            'shopee' => ShopeeProductSyncService::forShop($listing->shop),
            'tiktok' => TikTokProductSyncService::forShop($listing->shop),
            'woocommerce' => WooCommerceProductSyncService::forShop($listing->shop),
            default => throw new RuntimeException("ยังไม่รองรับแพลตฟอร์ม {$platform}"),
        };
        try {
            ['payload' => $payload, 'problems' => $problems] = $service->previewPayload($product, $listing->shop);
        } catch (RuntimeException $e) {
            // what stops the payload being built at all (no platform category, …), in Thai
            throw new RuntimeException(PushProblemTranslator::th($e->getMessage()), 0, $e);
        }

        return [
            'product' => ['id' => $product->id, 'sku' => $product->sku],
            'category_source' => $categorySource,
            'problems' => array_map(PushProblemTranslator::th(...), $problems),
            'payload' => $payload,
        ];
    }
}
