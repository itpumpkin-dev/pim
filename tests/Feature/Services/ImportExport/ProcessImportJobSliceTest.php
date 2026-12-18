<?php

use App\Jobs\ProcessImportJob;
use App\Models\ImportConfig;
use App\Models\JobTracker;
use App\Models\Product;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/**
 * A long import stops after ProcessImportJob::$sliceSeconds and queues its own continuation from
 * the next row — the worker kills a job past its --timeout, and one import shouldn't hold the
 * only worker for an hour. Counts carry on across runs and error rows keep the file's row numbers.
 */
afterEach(fn () => ProcessImportJob::$sliceSeconds = 600);

function sliceTestTracker(int $rows, int $badRow): JobTracker
{
    Storage::fake('local');
    $csv = "sku,type\n";
    for ($i = 1; $i <= $rows; $i++) {
        $csv .= 'SLICE-'.$i.','.($i === $badRow ? 'bogus' : 'simple')."\n";
    }
    Storage::disk('local')->put('imports/slice.csv', $csv);

    $config = ImportConfig::create([
        'code' => 'products_slice_test', 'type' => 'products', 'file_format' => 'csv', 'field_separator' => ',',
        'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'ai_translate' => false,
        'source_locale' => 'th', 'allowed_errors' => 0, 'source_file_path' => 'imports/slice.csv',
    ]);

    return JobTracker::create([
        'job_type' => 'import', 'entity_type' => 'products', 'config_code' => $config->code,
        'import_config_id' => $config->id, 'status' => 'pending',
    ]);
}

it('continues a sliced import from the next row until the file is done', function () {
    Queue::fake();
    ProcessImportJob::$sliceSeconds = 0; // stop at every progress flush (25 rows)
    $tracker = sliceTestTracker(60, 40); // data row 40 = file row 41

    (new ProcessImportJob($tracker->id))->handle();

    $resumes = [];
    while ($next = Queue::pushed(ProcessImportJob::class)->last()) {
        if (in_array($next->resumeAfterRow, $resumes, true)) {
            break;
        }
        $resumes[] = $next->resumeAfterRow;
        expect($tracker->fresh()->status)->toBe('processing');
        $next->handle();
    }
    $tracker->refresh();

    expect($resumes)->toBe([26, 51])
        ->and($tracker->status)->toBe('completed')
        ->and($tracker->total_rows_processed)->toBe(60)
        ->and($tracker->total_records_created)->toBe(59)
        ->and($tracker->total_records_skipped)->toBe(1)
        ->and(collect($tracker->error_log)->where('level', 'error')->pluck('row')->all())->toBe([41])
        ->and(Product::where('sku', 'like', 'SLICE-%')->count())->toBe(59);
});

it('stops a continuation that was cancelled while waiting in the queue', function () {
    Queue::fake();
    $tracker = sliceTestTracker(10, 0);
    $tracker->update(['status' => 'processing', 'cancel_requested_at' => now()]);

    (new ProcessImportJob($tracker->id, 26))->handle();

    expect($tracker->fresh()->status)->toBe('cancelled')
        ->and(Product::where('sku', 'like', 'SLICE-%')->count())->toBe(0);
});
