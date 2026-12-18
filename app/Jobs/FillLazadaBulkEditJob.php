<?php

namespace App\Jobs;

use App\Models\JobTracker;
use App\Models\SalesPlatformShop;
use App\Services\AppNotifier;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaBulkEditFiller;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaProductSyncService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * "Export สินค้า" of a Lazada shop: Seller Center's bulk-edit files the user uploaded
 * (exports/{tracker}/source), filled with PIM's data by LazadaBulkEditFiller — the files keep their
 * own names, one xlsx as is or several zipped. Same JobTracker / bell / owner-only download as the
 * WooCommerce and Shopee exports; rows PIM couldn't fill are listed as the job's warnings.
 */
class FillLazadaBulkEditJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    /** @param  list<string>  $groups  LazadaBulkEditFiller::GROUPS */
    public function __construct(public int $jobTrackerId, public int $shopId, public array $groups) {}

    public function handle(): void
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
        $sources = $disk->files("{$dir}/source");
        if ($sources === []) {
            throw new RuntimeException('No uploaded files to fill.');
        }

        $paths = [];
        foreach ($sources as $source) {
            $target = "{$dir}/".basename($source);
            $disk->copy($source, $target);
            $paths[$disk->path($target)] = basename($source);
        }

        $progress = function (int $done) use ($tracker) {
            $tracker->update(['total_rows_processed' => $done]);
            if (JobTracker::where('id', $tracker->id)->whereNotNull('cancel_requested_at')->exists()) {
                throw new JobCancelledException;
            }
        };

        try {
            $client = new LazadaClient($credentials);
            $result = (new LazadaBulkEditFiller($client, new LazadaProductSyncService($client), $shop))->fill($paths, $this->groups, $progress);
            $relativePath = $this->bundle(array_keys($paths), $dir, (string) $shop->code);
        } catch (JobCancelledException) {
            $disk->deleteDirectory($dir);
            $tracker->update(['status' => 'cancelled', 'completed_at' => now()]);

            return;
        } catch (\Throwable $e) {
            $disk->deleteDirectory($dir);

            throw $e;
        }
        $disk->deleteDirectory("{$dir}/source");

        foreach (array_slice($result['warnings'], 0, 400) as $warning) {
            $tracker->appendWarning(0, $warning);
        }
        $tracker->update([
            'status' => 'completed',
            'completed_at' => now(),
            'total_rows_processed' => $result['rows'],
            'total_records_created' => $result['changed_rows'],
            'total_records_skipped' => $result['unmatched_rows'],
            'result_file_path' => $relativePath,
        ]);

        AppNotifier::notify(
            $tracker->user_id,
            __('Lazada files are filled with PIM data'),
            __(':changed of :rows row(s) changed for :shop — click to download.', ['changed' => $result['changed_rows'], 'rows' => $result['rows'], 'shop' => $shop->name]),
            'success',
            "/catalog/marketplace/export/{$tracker->id}/download",
        );
    }

    /**
     * One file → it as is; several → a zip of them (the xlsx files are removed).
     *
     * @param  list<string>  $paths  absolute paths
     */
    private function bundle(array $paths, string $dir, string $shopCode): string
    {
        if (count($paths) === 1) {
            return $dir.'/'.basename($paths[0]);
        }

        $seller = preg_replace('/\D/', '', $shopCode) ?: 'shop';
        $name = "lazada_bulk_edit_{$seller}_".now('Asia/Bangkok')->format('YmdHis').'.zip';
        $zip = new ZipArchive;
        if ($zip->open(Storage::disk('local')->path("{$dir}/{$name}"), ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Could not create the zip file.');
        }
        foreach ($paths as $path) {
            $zip->addFile($path, basename($path));
        }
        $zip->close();
        foreach ($paths as $path) {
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

        Storage::disk('local')->deleteDirectory("exports/{$tracker->id}"); // the uploaded files
        $tracker->appendError(0, 'Job failed: '.$exception->getMessage());
        $tracker->status = 'failed';
        $tracker->completed_at = now();
        $tracker->save();

        AppNotifier::notify($tracker->user_id, __('Lazada file fill failed'), $exception->getMessage(), 'failed', '/catalog/marketplace/export?platform=lazada');
    }
}
