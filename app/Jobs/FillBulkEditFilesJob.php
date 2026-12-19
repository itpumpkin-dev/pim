<?php

namespace App\Jobs;

use App\Models\JobTracker;
use App\Models\SalesPlatformShop;
use App\Services\AppNotifier;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * "Export สินค้า", fill mode: a marketplace's own bulk-edit files the user uploaded
 * (exports/{tracker}/source), filled with PIM's data by the platform's filler — the files keep their
 * own names, one xlsx as is or several zipped. Same JobTracker / bell / owner-only download as the
 * other exports; rows PIM couldn't fill are listed as the job's warnings.
 */
abstract class FillBulkEditFilesJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 3600;

    /** @param  list<string>  $groups  the filler's GROUPS */
    public function __construct(public int $jobTrackerId, public int $shopId, public array $groups) {}

    /**
     * Runs the platform's filler over the files (rewritten in place).
     *
     * @param  array<string, string>  $paths  absolute path => file name
     * @param  callable(int): void  $progress
     * @return array{rows: int, changed_rows: int, changed_cells: int, unmatched_rows: int, warnings: list<string>}
     */
    abstract protected function fill(SalesPlatformShop $shop, array $paths, callable $progress): array;

    /** "Lazada" / "TikTok" in messages */
    abstract protected function platformName(): string;

    /** ?platform= of the export page */
    abstract protected function platformCode(): string;

    /** The zip's name when several files were uploaded. */
    abstract protected function bundleName(SalesPlatformShop $shop): string;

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
            $result = $this->fill($shop, $paths, $progress);
            $relativePath = $this->bundle(array_keys($paths), $dir, $this->bundleName($shop));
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
            __(':platform files are filled with PIM data', ['platform' => $this->platformName()]),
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
    private function bundle(array $paths, string $dir, string $name): string
    {
        if (count($paths) === 1) {
            return $dir.'/'.basename($paths[0]);
        }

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

        AppNotifier::notify(
            $tracker->user_id,
            __(':platform file fill failed', ['platform' => $this->platformName()]),
            $exception->getMessage(),
            'failed',
            '/catalog/marketplace/export?platform='.$this->platformCode(),
        );
    }
}
