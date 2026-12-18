<?php

namespace App\Jobs;

use App\Models\JobTracker;
use App\Models\SalesPlatformShop;
use App\Services\AppNotifier;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaProductListExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * "Export สินค้า" of a Lazada shop, to look at only: its products as they are on Lazada now
 * (read-only) in one plain xlsx (LazadaProductListExporter). Same JobTracker / bell / owner-only
 * download as ExportShopeeProductsJob.
 */
class ExportLazadaProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    public function __construct(public int $jobTrackerId, public int $shopId, public string $filter, public ?string $search = null) {}

    public function handle(LazadaProductListExporter $exporter): void
    {
        $tracker = JobTracker::find($this->jobTrackerId);
        $shop = SalesPlatformShop::find($this->shopId);
        if (! $tracker || ! $shop) {
            return;
        }

        if (JobTracker::where('id', $tracker->id)->where('status', 'pending')->update(['status' => 'processing', 'started_at' => now()]) === 0) {
            return;
        }

        $credentials = LazadaAccountResolver::forShop($shop) ?? throw new RuntimeException("Shop '{$shop->name}' has no usable Lazada token.");
        $disk = Storage::disk('local');
        $dir = "exports/{$tracker->id}";
        $disk->deleteDirectory($dir);
        $disk->makeDirectory($dir);
        $seller = preg_match('/^seller_(\d+)$/', (string) $shop->code, $m) ? $m[1] : (string) $shop->id;
        $relativePath = "{$dir}/lazada_products_{$seller}_".now('Asia/Bangkok')->format('YmdHis').'.xlsx';

        $progress = function (int $done) use ($tracker) {
            $tracker->update(['total_rows_processed' => $done]);
            if (JobTracker::where('id', $tracker->id)->whereNotNull('cancel_requested_at')->exists()) {
                throw new JobCancelledException;
            }
        };

        try {
            $result = $exporter->write(new LazadaClient($credentials), $this->filter, $this->search, $disk->path($relativePath), $progress);
        } catch (JobCancelledException) {
            $disk->deleteDirectory($dir);
            $tracker->update(['status' => 'cancelled', 'completed_at' => now()]);

            return;
        } catch (\Throwable $e) {
            $disk->deleteDirectory($dir);

            throw $e;
        }

        $tracker->update([
            'status' => 'completed',
            'completed_at' => now(),
            'total_rows_processed' => $result['items'],
            'total_records_created' => $result['items'],
            'result_file_path' => $relativePath,
        ]);

        AppNotifier::notify(
            $tracker->user_id,
            __('Lazada product export is ready'),
            __(':count product(s) exported from :shop — click to download.', ['count' => $result['items'], 'shop' => $shop->name]),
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

        AppNotifier::notify($tracker->user_id, __('Lazada product export failed'), $exception->getMessage(), 'failed', '/catalog/marketplace/export?platform=lazada');
    }
}
