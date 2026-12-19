<?php

namespace App\Jobs;

use App\Models\Category;
use App\Models\ImportConfig;
use App\Models\JobTracker;
use App\Models\Locale;
use App\Services\ImportExport\BasicImportFamily;
use App\Services\ImportExport\ErpCategoryConverter;
use App\Services\ImportExport\ImportExportRegistry;
use App\Services\ImportExport\RowHeaderNormalizer;
use App\Services\ImportExport\SpreadsheetReader;
use App\Services\Queue\QueueWorkerHeartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ProcessImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * A run stops after this many seconds and queues its own continuation from the next row: the
     * worker kills a job that runs past its --timeout (1800 s in `composer dev`) — a 44,000-row
     * product file takes about an hour — and one long import would hold the only worker so every
     * other job waits behind it.
     */
    public static int $sliceSeconds = 600;

    /**
     * File row this run continues after (0 = a fresh run; the header is row 1). A plain property
     * with a default, not a promoted one: a job queued before it existed unserializes without it.
     */
    public int $resumeAfterRow = 0;

    public function __construct(public int $jobTrackerId, int $resumeAfterRow = 0)
    {
        $this->resumeAfterRow = $resumeAfterRow;
    }

    public function handle(): void
    {
        $tracker = JobTracker::find($this->jobTrackerId);
        if (! $tracker || ! $tracker->import_config_id) {
            return;
        }

        $config = ImportConfig::find($tracker->import_config_id);
        if (! $config || ! $config->source_file_path) {
            $this->markFailed($tracker, 0, 'No source file uploaded for this import configuration.');

            return;
        }

        $absolutePath = Storage::disk('local')->path($config->source_file_path);
        if (! is_file($absolutePath)) {
            $this->markFailed($tracker, 0, "Source file not found: {$config->source_file_path}");

            return;
        }

        // ยกเลิกไปตั้งแต่ยังรอคิว (JobTrackerController::cancel()) — ไม่ต้องเริ่มทำ
        if ($tracker->status === 'cancelled') {
            return;
        }
        // กดยกเลิกระหว่างที่ช่วงต่อไปของงานยังรอคิวอยู่
        if ($this->resumeAfterRow > 0 && $tracker->cancel_requested_at !== null) {
            $tracker->update(['status' => 'cancelled', 'completed_at' => now()]);

            return;
        }

        $resuming = $this->resumeAfterRow > 0;
        $tracker->update($resuming ? ['status' => 'processing'] : ['status' => 'processing', 'started_at' => now()]);
        $sliceEndsAt = microtime(true) + static::$sliceSeconds;

        $importer = ImportExportRegistry::importer($config->type, $tracker->user, $tracker->id, BasicImportFamily::familyCodeFor($config));
        // หัวคอลัมน์ในไฟล์อาจเป็นภาษาไหนก็ได้ที่ผู้ใช้ดาวน์โหลด template มา
        // (เช่น "รหัสสินค้า (SKU)") — job นี้รันใต้ APP_LOCALE ของ worker เลย
        // ต้องรู้จัก label ของทุกภาษา ไม่ใช่แค่ภาษาเดียว
        $columnLabels = RowHeaderNormalizer::labelsForAllLocales(
            fn () => $importer->columnLabels(),
            array_merge(['th', 'en'], Locale::where('enabled', true)->pluck('code')->all()),
        );

        $rowNumber = 1; // header is row 1, data starts at row 2
        // a continuation carries on the counts of the runs before it
        $created = $resuming ? (int) $tracker->total_records_created : 0;
        $skipped = $resuming ? (int) $tracker->total_records_skipped : 0;
        $processed = $resuming ? (int) $tracker->total_rows_processed : 0;
        $sliced = false;
        $resumeAfterRow = $this->resumeAfterRow;
        if ($resuming && method_exists($importer, 'continueAfterRow')) {
            $importer->continueAfterRow($resumeAfterRow);
        }
        $aborted = false;
        $cancelled = false;

        // How often (in rows) to flush progress to the DB while the loop is
        // still running — without this, the counters/error log the frontend
        // polls every 2s (see JobTrackerController::status()) stay at their
        // initial values for the whole job and only jump to the final
        // numbers the instant it finishes, since the only other write was
        // the single save() after the loop. Also doubles as the interval at
        // which a cancellation request (JobTrackerController::cancel(), a
        // separate web request) gets noticed — cancelling can only ever stop
        // the loop *between* rows, never mid-row, so a row already being
        // written always finishes first.
        $progressFlushInterval = 25;

        $separator = $config->field_separator ?: ',';
        $source = (function () use ($absolutePath, $config, $separator, $columnLabels, $resumeAfterRow) {
            $line = 1;
            $keyMap = [];
            foreach (SpreadsheetReader::read($absolutePath, $config->file_format, $separator) as $row) {
                if (++$line <= $resumeAfterRow) {
                    continue; // done by an earlier run of this import
                }
                // The sample template ships with the localized label as its
                // header row (see SampleTemplateBuilder) rather than the raw
                // code — every importRow() implementation still only ever
                // sees code-keyed rows. The rows share the file's header, so
                // its keys are mapped once.
                if (array_diff_key($row, $keyMap) !== []) {
                    $keyMap = RowHeaderNormalizer::keyMap(array_keys($row), $columnLabels);
                }
                yield $line => RowHeaderNormalizer::rekey($row, $keyMap);
            }
        })();

        // Categories may come as the ERP's flat file (MainCatId … SubCatName,
        // one row per Product Group) — convert it to one row per category
        // first. Contradictions inside the file resolve to the system's
        // master; codes that can't be resolved are logged as skipped rows.
        $erpFile = $config->type === 'categories' && $this->isErpCategoryFile($absolutePath, $config->file_format, $separator);
        if ($erpFile) {
            [$source, $erpSkipped] = $this->convertErpCategories($absolutePath, $config, $separator);
            foreach ($erpSkipped as $skip) {
                $skipped++;
                $tracker->appendError($skip['rows'][0] ?? 0, "{$skip['code']}: {$skip['reason']}");
            }
        }

        foreach ($source as $rowNumber => $row) {
            $processed++;

            try {
                // one transaction per row: a row's writes (the product plus one product_values
                // write per column — ~75 for a new product) commit once instead of one by one,
                // which made first-time imports of new products crawl (300–700 ms a row), and a
                // row that fails part-way leaves nothing half-written
                $warnings = DB::transaction(fn () => $importer->importRow($row, $config));
                foreach ($warnings as $warning) {
                    $tracker->appendWarning($rowNumber, $warning);
                }
                $created++;
            } catch (\Throwable $e) {
                $skipped++;
                $tracker->appendError($rowNumber, $e->getMessage());

                if ($config->validation_strategy === 'stop_on_errors' && $skipped > $config->allowed_errors) {
                    $aborted = true;
                    break;
                }
            }

            if ($processed % $progressFlushInterval === 0) {
                $tracker->update([
                    'total_records_created' => $created,
                    'total_records_skipped' => $skipped,
                    'total_rows_processed' => $processed,
                ]);

                // Re-fetched fresh from the DB rather than read off $tracker
                // itself — the cancel request lands via a separate web
                // request/process and would never be visible on this
                // long-lived in-memory instance otherwise.
                if (JobTracker::where('id', $tracker->id)->whereNotNull('cancel_requested_at')->exists()) {
                    $cancelled = true;
                    break;
                }

                // a long row loop never gets back to the worker's own loop — say it's still alive
                QueueWorkerHeartbeat::tick();

                // ERP category files are converted as a whole, their rows can't be resumed mid-way
                if (! $erpFile && microtime(true) >= $sliceEndsAt) {
                    $sliced = true;
                    break;
                }
            }
        }

        if ($sliced) {
            // the counts are flushed above; the next run picks up after this row
            static::dispatch($tracker->id, $rowNumber);

            return;
        }

        $processed += isset($erpSkipped) ? count($erpSkipped) : 0;

        $tracker->status = $cancelled ? 'cancelled' : ($aborted ? 'failed' : 'completed');
        $tracker->completed_at = now();
        $tracker->total_records_created = $created;
        $tracker->total_records_skipped = $skipped;
        $tracker->total_rows_processed = $processed;
        $tracker->save();

        // One bump for the whole batch (not per-row — CategoryRowImporter can
        // touch hundreds of rows) so the cached tree the product edit page's
        // picker uses doesn't miss an imported/renamed/reparented category.
        if ($config->type === 'categories' && $created > 0) {
            Category::bumpTreeCacheVersion();
        }
    }

    private function isErpCategoryFile(string $path, string $format, string $separator): bool
    {
        foreach (SpreadsheetReader::read($path, $format, $separator) as $row) {
            return ErpCategoryConverter::isErpHeader(array_keys($row));
        }

        return false;
    }

    /**
     * @return array{0: \Generator<int, array<string, string>>, 1: list<array{code: string, reason: string, rows: list<int>}>}
     */
    private function convertErpCategories(string $path, ImportConfig $config, string $separator): array
    {
        $converter = new ErpCategoryConverter;
        $analysis = $converter->analyzeRows(SpreadsheetReader::read($path, $config->file_format, $separator), $config->source_locale ?: 'th');
        // through the import page the file is the instruction: apply every
        // consistent rename / move
        $changes = array_column(array_filter($analysis['items'], fn ($i) => $i['old_name'] !== null || $i['old_parent'] !== null), 'code');
        $sourceRow = array_column($analysis['items'], 'rows', 'code');

        $rows = (function () use ($converter, $analysis, $changes, $config, $sourceRow) {
            foreach ($converter->importRows($analysis, $changes, $config->source_locale ?: 'th') as $row) {
                // error log points at the first line of the ERP file the category appears on
                yield ($sourceRow[$row['code']][0] ?? 0) => $row;
            }
        })();

        return [$rows, $analysis['skipped']];
    }

    public function failed(\Throwable $exception): void
    {
        $tracker = JobTracker::find($this->jobTrackerId);
        if (! $tracker) {
            return;
        }

        $this->markFailed($tracker, 0, 'Job failed: '.$exception->getMessage());
    }

    private function markFailed(JobTracker $tracker, int $row, string $message): void
    {
        $tracker->appendError($row, $message);
        $tracker->status = 'failed';
        $tracker->completed_at = now();
        $tracker->save();
    }
}
