<?php

namespace App\Jobs;

use App\Models\JobTracker;
use App\Models\SalesPlatformShop;
use App\Services\AppNotifier;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeMassUpdateExporter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * "Export สินค้า" of a Shopee shop: its live products (read-only) as Seller Center's Mass Update
 * files (ShopeeMassUpdateExporter) — one xlsx, or a zip of them when several forms were picked.
 * Same JobTracker / bell / owner-only download as ExportWooCommerceProductsJob.
 */
class ExportShopeeProductsJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    /**
     * @param  array<string, mixed>  $filters  status (list), category, search
     * @param  list<string>  $forms  ShopeeMassUpdateExporter::FORMS
     */
    public function __construct(public int $jobTrackerId, public int $shopId, public array $filters, public array $forms) {}

    public function handle(ShopeeMassUpdateExporter $exporter): void
    {
        $tracker = JobTracker::find($this->jobTrackerId);
        $shop = SalesPlatformShop::find($this->shopId);
        if (! $tracker || ! $shop) {
            return;
        }

        if (JobTracker::where('id', $tracker->id)->where('status', 'pending')->update(['status' => 'processing', 'started_at' => now()]) === 0) {
            return;
        }

        $credentials = ShopeeAccountResolver::forShop($shop) ?? throw new RuntimeException("Shop '{$shop->name}' has no usable Shopee token.");
        $disk = Storage::disk('local');
        $dir = "exports/{$tracker->id}";
        $disk->deleteDirectory($dir);
        $disk->makeDirectory($dir);

        $progress = function (int $done) use ($tracker) {
            $tracker->update(['total_rows_processed' => $done]);
            if (JobTracker::where('id', $tracker->id)->whereNotNull('cancel_requested_at')->exists()) {
                throw new JobCancelledException;
            }
        };

        try {
            $result = $exporter->write(new ShopeeClient($credentials), (string) $credentials->shopId, $this->filters, $this->forms, $disk->path($dir), $progress);
            $relativePath = $this->bundle($result['files'], $dir, (string) $credentials->shopId);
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
            __('Shopee product export is ready'),
            __(':count product(s) exported from :shop — click to download.', ['count' => $result['items'], 'shop' => $shop->name]),
            'success',
            "/catalog/marketplace/export/{$tracker->id}/download",
        );
    }

    /**
     * One form → its xlsx as is; several → a zip of them (the xlsx files are removed).
     *
     * @param  array<string, string>  $files  form => absolute path
     */
    private function bundle(array $files, string $dir, string $shopeeShopId): string
    {
        if (count($files) === 1) {
            return $dir.'/'.basename(reset($files));
        }

        $name = "mass_update_{$shopeeShopId}_".now('Asia/Bangkok')->format('YmdHis').'.zip';
        $zip = new ZipArchive;
        if ($zip->open(Storage::disk('local')->path("{$dir}/{$name}"), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the zip file.');
        }
        foreach ($files as $path) {
            $zip->addFile($path, basename($path));
        }
        $zip->close();
        foreach ($files as $path) {
            @unlink($path);
        }

        return "{$dir}/{$name}";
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

        AppNotifier::notify($tracker->user_id, __('Shopee product export failed'), $exception->getMessage(), 'failed', '/catalog/marketplace/export');
    }
}
