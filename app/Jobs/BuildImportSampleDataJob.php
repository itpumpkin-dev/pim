<?php

namespace App\Jobs;

use App\Models\JobTracker;
use App\Models\Product;
use App\Services\AppNotifier;
use App\Services\ImportExport\SampleTemplateBuilder;
use App\Services\ImportExport\SpreadsheetWriter;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

/**
 * Import wizard "sample file with this group's data" for products — built in
 * the background because a wide scope (every Product Group ≈ all products)
 * runs far past max_execution_time in a request. Same JobTracker + bell
 * notification flow as QuickExportProductsJob; the link points at
 * ImportConfigController::downloadSampleData().
 */
class BuildImportSampleDataJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  array{format: string, family: ?string, scope: 'all_groups'|'groups'|'families'|'products', categories: array<int, int>, products?: array<int, int>, scope_families: array<int, string>, locale: string}  $params
     *                                                                                                                                                                                                                           family = columns narrowing (may be null = every attribute); scope = which products go in
     */
    public function __construct(public int $jobTrackerId, public array $params) {}

    public function handle(): void
    {
        $tracker = JobTracker::with('user')->find($this->jobTrackerId);
        if (! $tracker) {
            return;
        }

        $started = JobTracker::where('id', $tracker->id)
            ->where('status', 'pending')
            ->update(['status' => 'processing', 'started_at' => now()]);
        if ($started === 0) {
            return;
        }

        // header labels in the language the user was looking at, not APP_LOCALE
        app()->setLocale($this->params['locale']);

        $products = match ($this->params['scope']) {
            'all_groups' => Product::whereHas('categories'),
            'groups' => Product::whereHas('categories', fn ($q) => $q->whereIn('categories.id', $this->params['categories'])),
            'families' => Product::whereHas('family', fn ($q) => $q->whereIn('code', $this->params['scope_families'])),
            // the products list's ticked rows / the rows its search and filters showed
            'products' => Product::whereIn('id', $this->params['products'] ?? []),
        };

        $format = $this->params['format'];
        $relativePath = "exports/{$tracker->id}/products_".($tracker->config_code === 'product_export' ? 'export_' : 'data_').now()->format('Ymd_His').".{$format}";
        Storage::disk('local')->makeDirectory(dirname($relativePath));

        $table = SampleTemplateBuilder::build('products', $tracker->user, $this->params['family'], $products);

        $rowCount = 0;
        $counted = (function () use ($table, &$rowCount, $tracker) {
            foreach ($table['rows'] as $row) {
                $rowCount++;
                if ($rowCount % 500 === 0) {
                    $tracker->update(['total_rows_processed' => $rowCount]);
                }
                yield $row;
            }
        })();

        SpreadsheetWriter::write(Storage::disk('local')->path($relativePath), $format, $table['columns'], $counted);

        $tracker->update([
            'status' => 'completed',
            'completed_at' => now(),
            'total_rows_processed' => $rowCount,
            'total_records_created' => $rowCount,
            'result_file_path' => $relativePath,
        ]);

        // the products list's export uses this same file (config_code
        // product_export) — its download route only needs products access
        $isProductExport = $tracker->config_code === 'product_export';
        AppNotifier::notify(
            $tracker->user_id,
            $isProductExport ? __('Product export is ready') : __('Import sample file is ready'),
            __(':count product(s) included — click to download.', ['count' => $rowCount]),
            'success',
            $isProductExport
                ? "/catalog/products/export-data/{$tracker->id}/download"
                : "/import-export/imports/sample-data/{$tracker->id}/download",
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

        $isProductExport = $tracker->config_code === 'product_export';
        AppNotifier::notify(
            $tracker->user_id,
            $isProductExport ? __('Product export failed') : __('Import sample file failed'),
            $exception->getMessage(),
            'failed',
            $isProductExport ? '/catalog/products' : '/import-export/imports/create',
        );
    }
}
