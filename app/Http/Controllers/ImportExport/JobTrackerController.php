<?php

namespace App\Http\Controllers\ImportExport;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\JobTracker;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\ImportExport\ImportExportRegistry;
use App\Services\Queue\QueueWorkerHeartbeat;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Inertia\Inertia;
use Inertia\Response;

class JobTrackerController extends Controller
{
    public function __construct(private readonly AttributeAccessPolicy $attributeAccess) {}

    public function index(Request $request): Response
    {
        $status = $request->input('status');
        $jobType = $request->input('job_type');

        // the column header filters and sort (TableQuery); the user as the rows show it (name, else username)
        $table = TableQuery::make($request, [
            'id' => TableColumn::text('job_trackers.id'),
            'job' => TableColumn::text('job_trackers.config_code'),
            'entityType' => TableColumn::option('job_trackers.entity_type'),
            'jobType' => TableColumn::option('job_trackers.job_type'),
            'status' => TableColumn::option('job_trackers.status'),
            'user' => TableColumn::text(DB::raw("(select coalesce(nullif(trim(concat_ws(' ', u.first_name, u.last_name)), ''), u.username) from users u where u.id = job_trackers.user_id)")),
            'startedAt' => TableColumn::date('job_trackers.started_at'),
            'completedAt' => TableColumn::date('job_trackers.completed_at'),
        ]);

        $jobs = JobTracker::with('user:id,username,first_name,last_name')
            ->when($status, fn ($q, $status) => $q->where('status', $status))
            ->when($jobType, fn ($q, $jobType) => $q->where('job_type', $jobType))
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('id', 'desc')))
            ->paginate(15)
            ->withQueryString();

        return Inertia::render('import-export/jobs/index', [
            'jobs' => $jobs,
            'types' => ImportExportRegistry::TYPES,
            'filters' => [...$request->only(['status', 'job_type']), ...$table->props()],
        ]);
    }

    public function show(JobTracker $jobTracker): Response
    {
        $this->assertCanViewJobData($jobTracker);

        $jobTracker->load('user:id,username,first_name,last_name');

        return Inertia::render('import-export/jobs/show', [
            'job' => $jobTracker->toArray() + ['queue_worker_alive' => QueueWorkerHeartbeat::aliveWorkerCount() > 0],
        ]);
    }

    public function status(JobTracker $jobTracker): JsonResponse
    {
        $this->assertCanViewJobData($jobTracker);

        return response()->json([
            'status' => $jobTracker->status,
            'total_records_created' => $jobTracker->total_records_created,
            'total_records_skipped' => $jobTracker->total_records_skipped,
            'total_rows_processed' => $jobTracker->total_rows_processed,
            'total_translations_queued' => $jobTracker->total_translations_queued,
            'total_translations_completed' => $jobTracker->total_translations_completed,
            // ISO 8601 with an explicit UTC offset, matching how the model
            // cast itself would serialize it on the initial page load —
            // toDateTimeString() strips the offset, so once a poll response
            // lands it would overwrite a correct value with an ambiguous one.
            'completed_at' => $jobTracker->completed_at?->toIso8601String(),
            'cancel_requested_at' => $jobTracker->cancel_requested_at?->toIso8601String(),
            'error_log' => $jobTracker->error_log,
            // หน้า show เตือน "ไม่มี queue worker" ตอนงานยังรอคิว — ดู QueueWorkerHeartbeat
            'queue_worker_alive' => $jobTracker->status === 'pending' ? QueueWorkerHeartbeat::aliveWorkerCount() > 0 : null,
        ]);
    }

    /**
     * Requests that a still-running job stop. This can only ever take effect
     * *between* rows (see ProcessImportJob/ProcessExportJob, which poll
     * cancel_requested_at every 25 rows alongside their progress-flush
     * write) — a row already being processed always finishes first, so the
     * job keeps showing 'processing' for a bit after this until it actually
     * notices and flips to 'cancelled'.
     *
     * Also allowed once the import itself already shows 'completed' but its
     * AI-translate dispatches are still trickling in (total_translations_completed
     * < total_translations_queued — see AutoTranslateProductValueJob) — those
     * are separate queued jobs that outlive the import job, so status alone
     * isn't enough to tell whether there's still real work (and provider API
     * cost) in flight.
     */
    public function cancel(JobTracker $jobTracker): RedirectResponse
    {
        $this->assertCanViewJobData($jobTracker);

        $translationsPending = $jobTracker->total_translations_completed < $jobTracker->total_translations_queued;
        abort_unless(in_array($jobTracker->status, ['pending', 'processing'], true) || $translationsPending, 422);

        if (!$jobTracker->cancel_requested_at) {
            // ยังรอคิวอยู่ (worker ยังไม่หยิบ) = ไม่มีแถวไหนให้รอจบ ปิดเป็น cancelled เลย ไม่งั้นค้าง
            // "กำลังยกเลิก" ไปจนกว่า worker จะว่าง — ตัว job เช็ค status นี้ตอนเริ่มแล้วข้ามไป
            // where status = pending ใน UPDATE เดียว ไม่ใช่เช็คจาก $jobTracker ที่อ่านมาก่อน — ถ้า worker
            // เพิ่งเปลี่ยนเป็น processing ไปในจังหวะนั้น จะได้ 0 แถว แล้วตกไปขอยกเลิกระหว่างรันแทน
            // ไม่งั้นหน้าจะขึ้นว่ายกเลิกแล้วทั้งที่งานยังรันอยู่
            $previousStatus = $jobTracker->status;
            $closed = JobTracker::where('id', $jobTracker->id)
                ->where('status', 'pending')
                ->update(['cancel_requested_at' => now(), 'status' => 'cancelled', 'completed_at' => now()]);
            if ($closed === 0) {
                JobTracker::where('id', $jobTracker->id)->update(['cancel_requested_at' => now()]);
            }
            $jobTracker->refresh();

            // JobTracker isn't Auditable — deliberately so, since
            // ProcessImportJob/ProcessExportJob's own frequent progress
            // ticks (see this method's docblock) would otherwise flood
            // audit_logs. This one human-initiated action is worth a
            // record on its own, though.
            AuditLog::record('job_cancelled', $jobTracker, null, [
                // สถานะตอนกดยกเลิก (ก่อนเปลี่ยน) — จะได้รู้ว่างานยังรอคิวหรือรันไปแล้ว
                'status' => $previousStatus,
                'job_type' => $jobTracker->job_type,
                'entity_type' => $jobTracker->entity_type,
            ]);
        }

        return back()->with('success', 'Cancellation requested — the job will stop shortly.');
    }

    /**
     * Polled by the "Creating file…" dialog (file-export-dialog.tsx) for a
     * queued export the current user started — owner only, so it needs no
     * job_trackers permission (unlike status()); download_url is the same
     * owner-scoped route the bell notification links to.
     */
    public function ownFileStatus(Request $request, JobTracker $jobTracker): JsonResponse
    {
        abort_unless($jobTracker->user_id === $request->user()?->id, 404);

        $downloadUrl = match ($jobTracker->config_code) {
            'product_export' => "/catalog/products/export-data/{$jobTracker->id}/download",
            'import_sample_data' => "/import-export/imports/sample-data/{$jobTracker->id}/download",
            'quick_export' => "/catalog/products/quick-export/{$jobTracker->id}/download",
            default => null,
        };
        $done = $jobTracker->status === 'completed' && $jobTracker->result_file_path;

        return response()->json([
            'status' => $jobTracker->status,
            'download_url' => $done ? $downloadUrl : null,
            'error' => $jobTracker->status === 'failed' ? $jobTracker->error_log : null,
            // progress line in the dialog — the job flushes this every 500 rows
            'rows_processed' => (int) $jobTracker->total_rows_processed,
            // still queued and nothing is consuming the queue → the dialog warns instead of spinning silently
            'queue_worker_alive' => $jobTracker->status === 'pending' ? QueueWorkerHeartbeat::aliveWorkerCount() > 0 : null,
        ]);
    }

    public function download(JobTracker $jobTracker): StreamedResponse
    {
        $this->assertCanViewJobData($jobTracker);

        abort_unless(
            $jobTracker->job_type === 'export' && $jobTracker->status === 'completed' && $jobTracker->result_file_path,
            404
        );

        return Storage::disk('local')->download($jobTracker->result_file_path);
    }

    /**
     * A job's `entity_type` is the only granularity we have — a 'products'
     * import/export always spans every non-locale/non-channel attribute
     * across every attribute group at once (see ProductRowImporter::columns()),
     * there's no per-job record of which specific groups/attributes it
     * touched. So this can't reuse ProductController's per-group check
     * (canUserViewAttributeGroup) — it can only ask the coarser question
     * "has this role been scoped to specific attribute groups at all", and
     * if so, hide every 'products' job's details rather than guess which
     * ones are actually safe to show.
     */
    private function assertCanViewJobData(JobTracker $jobTracker): void
    {
        $user = auth()->user();

        abort_if(
            $jobTracker->entity_type === 'products' && $user && $this->attributeAccess->hasAnyGroupRestriction($user),
            403,
            'Your role\'s Attribute Access restrictions prevent viewing product import/export job details.'
        );
    }
}
