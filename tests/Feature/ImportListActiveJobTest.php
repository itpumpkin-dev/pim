<?php

use App\Http\Controllers\ImportExport\ImportConfigController;
use App\Models\ImportConfig;
use App\Models\JobTracker;
use Illuminate\Http\Request;

/**
 * The imports list tags each config with its unfinished run (queued or
 * running) so the page can show it and keep polling until it finishes.
 */
test('imports index exposes the active job of each config', function () {
    $queued = ImportConfig::create(['code' => 'imp_queued', 'type' => 'products', 'action' => 'create_update']);
    $running = ImportConfig::create(['code' => 'imp_running', 'type' => 'products', 'action' => 'create_update']);
    $idle = ImportConfig::create(['code' => 'imp_idle', 'type' => 'products', 'action' => 'create_update']);

    $track = fn (ImportConfig $c, string $status, int $rows = 0) => JobTracker::create([
        'job_type' => 'import', 'entity_type' => 'products', 'config_code' => $c->code,
        'import_config_id' => $c->id, 'status' => $status, 'total_rows_processed' => $rows,
    ]);
    $track($queued, 'pending');
    $job = $track($running, 'processing', 1200);
    $track($idle, 'completed', 50);

    $response = app(ImportConfigController::class)->index(Request::create('/import-export/imports'));
    $rows = collect($response->toResponse(Request::create('/'))->getOriginalContent()->getData()['page']['props']['configs']['data'])
        ->keyBy('code');

    expect($rows['imp_queued']['active_job']['status'])->toBe('pending')
        ->and($rows['imp_running']['active_job'])->toBe(['id' => $job->id, 'status' => 'processing', 'rows' => 1200])
        ->and($rows['imp_idle']['active_job'])->toBeNull();
});
