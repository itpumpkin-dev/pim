<?php

namespace App\Jobs;

use App\Models\AuditLog;
use App\Models\MarketplaceListing;
use App\Models\ProductMarketplaceSyncJob;
use App\Services\AppNotifier;
use App\Services\Lazada\LazadaProductSyncService;
use App\Services\Marketplace\Listings\Details\MarketplaceListingDetailService;
use App\Services\Shopee\ShopeeProductSyncService;
use App\Services\TikTok\TikTokProductSyncService;
use App\Services\WooCommerce\WooCommerceProductSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Runs one push/deactivate to Lazada or Shopee off the request thread — these
 * calls used to happen synchronously inside ProductController, which held a
 * web worker open for however long the marketplace API took (no timeout was
 * even set until this same pass added one to ShopeeClient/LazadaClient).
 *
 * No retry: push()/deactivate() already make their own HTTP calls with
 * connection-level retry (see LazadaClient/ShopeeClient::request()), and a
 * whole-job retry would redo a create-vs-update decision and image uploads
 * that already happened — not worth the risk for a real live write.
 */
class SyncProductToMarketplaceJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $syncJobId, public ?int $userId = null) {}

    public function handle(): void
    {
        $record = ProductMarketplaceSyncJob::with(['product', 'shop'])->find($this->syncJobId);
        if (! $record || ! $record->product || ! $record->shop) {
            return;
        }

        $record->update(['status' => 'processing']);

        try {
            // ด่านสุดท้าย — สวิตช์ "การเผยแพร่" อาจถูกปิดระหว่างที่ job รอคิวอยู่
            if ($record->action === 'push' && ! $record->product->enabled) {
                throw new \RuntimeException(__('This product is not enabled for publishing — push cancelled.'));
            }
            // มาสเตอร์สินค้าออนไลน์: a listing of the product on the shop is managed on its store page (it may have
            // been taken while this waited, or the push came from auto-sync) — PIM must not write over it
            if ($record->action === 'push' && ($managed = MarketplaceListing::managedLabel($record->product_id, $record->sales_platform_shop_id)) !== null) {
                throw new \RuntimeException("รายการ {$managed} บนร้านนี้จัดการบนหน้าร้าน (มาสเตอร์สินค้าออนไลน์) — คืนให้ PIM ก่อนจึงส่งจาก PIM ได้");
            }

            $service = match ($record->platform) {
                'lazada' => LazadaProductSyncService::forShop($record->shop),
                'shopee' => ShopeeProductSyncService::forShop($record->shop),
                'tiktok' => TikTokProductSyncService::forShop($record->shop),
                'woocommerce' => WooCommerceProductSyncService::forShop($record->shop),
                default => throw new \RuntimeException("Unknown marketplace platform: {$record->platform}"),
            };

            // 'delete' is Shopee-only for now (see ShopeeProductSyncService::
            // delete()) — the other 3 services don't implement it, so
            // method_exists() turns "not supported on this platform" into a
            // clean failed-job message instead of a fatal error, the same
            // way ProductController::queueMarketplaceSync() never even lets
            // an unpublished shop reach this job in the first place.
            // the E-Commerce work grid's push: the listing that is there, its stock and status left as they are
            if ($record->action === 'push' && ! empty($record->options['content_only'])) {
                if (! method_exists($service, 'contentOnly')) {
                    throw new \RuntimeException("A push that leaves the stock as it is isn't supported on {$record->platform} yet.");
                }
                $service->contentOnly();
            }

            $result = match (true) {
                $record->action === 'deactivate' => $service->deactivate($record->product, $record->shop),
                $record->action === 'delete' && method_exists($service, 'delete') => $service->delete($record->product, $record->shop),
                $record->action === 'delete' => throw new \RuntimeException("Permanently deleting a listing isn't supported on {$record->platform} yet."),
                default => $service->push($record->product, $record->shop),
            };

            $verb = match ($record->action) {
                'deactivate' => 'Deactivated on',
                'delete' => 'Permanently deleted from',
                default => 'Pushed to',
            };
            $message = "{$verb} '{$record->shop->name}' successfully.";

            // Currently only ShopeeProductSyncService::push() ever sets this
            // (see its withVideoWarning()) — a non-fatal video-upload
            // failure that the rest of the push carried on through anyway.
            // Surfaced here so it doesn't just disappear into the `result`
            // JSON nobody's looking at.
            if (! empty($result['_video_upload_warning'])) {
                $message .= " Video upload skipped: {$result['_video_upload_warning']}";
            }

            // Only TikTokProductSyncService::push() ever sets this (see
            // ensureTikTokBrandMapped()/withAutoBrandMapping()) — a brand
            // this product's pbrand pointed to had no tiktok_brand_id
            // mapping yet, so push() auto-resolved it instead of failing.
            // Surfaced here for the same reason the video warning above is.
            if (! empty($result['_auto_mapped_tiktok_brand'])) {
                $brand = $result['_auto_mapped_tiktok_brand'];
                $message .= $brand['created']
                    ? " Auto-created TikTok brand '{$brand['name']}' (id {$brand['id']})."
                    : " Auto-mapped to existing TikTok brand '{$brand['name']}' (id {$brand['id']}).";
            }

            $record->update([
                'status' => 'completed',
                'message' => $message,
                'result' => $result,
            ]);

            // what the platform has now, for the E-Commerce work grid (read-only; a failure only
            // leaves the old details, MarketplaceListingDetailService never throws on a fetch)
            if (! empty($record->options['refresh_item_id'])) {
                try {
                    app(MarketplaceListingDetailService::class)->fetch($record->shop, (string) $record->options['refresh_item_id'], force: true);
                } catch (\Throwable $e) {
                    report($e);
                }
            }

            $event = match ($record->action) {
                'deactivate' => "deactivated_on_{$record->platform}",
                'delete' => "deleted_from_{$record->platform}",
                default => "pushed_to_{$record->platform}",
            };

            AuditLog::record($event, $record->product, null, [
                'shop_id' => $record->shop->id,
                'shop_name' => $record->shop->name,
            ], $this->userId);

            AppNotifier::notify(
                $this->userId,
                "{$verb} {$record->shop->name}",
                $message,
                'success',
                "/catalog/products/{$record->product->id}/edit"
            );
        } catch (\Throwable $e) {
            $record->update(['status' => 'failed', 'message' => $e->getMessage()]);

            AppNotifier::notify(
                $this->userId,
                "Failed — {$record->action} on {$record->shop->name}",
                $e->getMessage(),
                'failed',
                "/catalog/products/{$record->product->id}/edit"
            );
        }
    }

    public function failed(\Throwable $exception): void
    {
        $record = ProductMarketplaceSyncJob::with(['product', 'shop'])->find($this->syncJobId);
        $record?->update(['status' => 'failed', 'message' => "Job failed: {$exception->getMessage()}"]);

        if ($record?->product && $record->shop) {
            AppNotifier::notify(
                $this->userId,
                "Failed — {$record->action} on {$record->shop->name}",
                "Job failed: {$exception->getMessage()}",
                'failed',
                "/catalog/products/{$record->product->id}/edit"
            );
        }
    }
}
