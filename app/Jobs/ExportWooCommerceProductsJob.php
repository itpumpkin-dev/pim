<?php

namespace App\Jobs;

use App\Models\JobTracker;
use App\Models\SalesPlatformShop;
use App\Services\AppNotifier;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceProductCsvExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * "Export สินค้า" of a WooCommerce shop: fetches its site's products live (read-only) into a
 * WooCommerce-format CSV in the background — a store of thousands of products takes longer than a
 * request may (Cloudflare cuts at 100 s). JobTracker holds the state / file; the bell links to
 * MarketplaceExportController::download().
 */
class ExportWooCommerceProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * @param  array<string, mixed>  $filters  WooCommerce /products filters
     * @param  array<string, mixed>  $options  language, include_meta
     */
    public function __construct(public int $jobTrackerId, public int $shopId, public array $filters, public array $options) {}

    public function handle(WooCommerceProductCsvExporter $exporter): void
    {
        $tracker = JobTracker::find($this->jobTrackerId);
        $shop = SalesPlatformShop::find($this->shopId);
        if (! $tracker || ! $shop) {
            return;
        }

        // pending → processing only if not cancelled while queued (same guard as QuickExportProductsJob)
        if (JobTracker::where('id', $tracker->id)->where('status', 'pending')->update(['status' => 'processing', 'started_at' => now()]) === 0) {
            return;
        }

        $relativePath = "exports/{$tracker->id}/woocommerce_".Str::slug($shop->name ?: 'shop').'_'.now()->format('Ymd_His').'.csv';
        Storage::disk('local')->makeDirectory(dirname($relativePath));

        $progress = function (int $done) use ($tracker) {
            $tracker->update(['total_rows_processed' => $done]);
            if (JobTracker::where('id', $tracker->id)->whereNotNull('cancel_requested_at')->exists()) {
                throw new JobCancelledException;
            }
        };

        try {
            $rows = $exporter->write(WooCommerceClient::forShop($shop), $this->filters, $this->options, Storage::disk('local')->path($relativePath), $progress);
        } catch (JobCancelledException) {
            Storage::disk('local')->delete($relativePath);
            $tracker->update(['status' => 'cancelled', 'completed_at' => now()]);

            return;
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($relativePath); // no half-written file left behind; failed() records the error

            throw $e;
        }

        $tracker->update([
            'status' => 'completed',
            'completed_at' => now(),
            'total_rows_processed' => $rows,
            'total_records_created' => $rows,
            'result_file_path' => $relativePath,
        ]);

        AppNotifier::notify(
            $tracker->user_id,
            __('WooCommerce product export is ready'),
            __(':count row(s) exported from :shop — click to download.', ['count' => $rows, 'shop' => $shop->name]),
            'success',
            "/catalog/marketplace/export/{$tracker->id}/download",
        );
    }

    public function failed(\Throwable $exception): void
    {
        $tracker = JobTracker::find($this->jobTrackerId);
        if (! $tracker) {
            return;
        }

        $tracker->appendError(0, 'Job failed: '.$exception->getMessage());
        $tracker->status = 'failed';
        $tracker->completed_at = now();
        $tracker->save();

        AppNotifier::notify($tracker->user_id, __('WooCommerce product export failed'), $exception->getMessage(), 'failed', '/catalog/marketplace/export');
    }
}
