<?php

namespace App\Http\Controllers\ImportExport;

use App\Http\Controllers\Controller;
use App\Jobs\BuildImportSampleDataJob;
use App\Jobs\ProcessImportJob;
use App\Models\AttributeFamily;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\ImportConfig;
use App\Models\JobTracker;
use App\Models\Locale;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\ImportExport\BasicImportFamily;
use App\Services\ImportExport\ErpCategoryConverter;
use App\Services\ImportExport\ImportExportRegistry;
use App\Services\ImportExport\ProductImportTemplate;
use App\Services\ImportExport\SampleTemplateBuilder;
use App\Services\ImportExport\SpreadsheetWriter;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImportConfigController extends Controller
{
    public function index(Request $request): Response
    {
        $search = $request->input('search');

        // the column header filters and sort (TableQuery); the file column shows the uploaded name
        $table = TableQuery::make($request, [
            'id' => TableColumn::text('id'),
            'code' => TableColumn::text('code'),
            'type' => TableColumn::option('type'),
            'action' => TableColumn::option('action'),
            'uploadedFile' => TableColumn::text(DB::raw("coalesce(source_file_name, regexp_replace(source_file_path, '^.*/', ''))")),
        ]);

        $configs = ImportConfig::query()
            ->when($search, fn ($q, $search) => $q->where('code', 'ilike', "%{$search}%"))
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('id', 'desc')))
            ->paginate(15)
            ->withQueryString();

        // งานที่ยังไม่จบ (รอคิว / กำลังทำงาน) ของแต่ละ config บนหน้านี้ — หน้า
        // ลิสต์แสดงสถานะ + poll ซ้ำจนจบ; ถ้ามีหลายงานค้าง ใช้งานล่าสุด
        $active = JobTracker::query()
            ->whereIn('import_config_id', $configs->getCollection()->pluck('id'))
            ->whereIn('status', ['pending', 'processing'])
            ->orderBy('id')
            ->get(['id', 'import_config_id', 'status', 'total_rows_processed'])
            ->keyBy('import_config_id');

        $configs->getCollection()->transform(function (ImportConfig $config) use ($active) {
            $job = $active->get($config->id);
            $config->setAttribute('active_job', $job ? [
                'id' => $job->id,
                'status' => $job->status,
                'rows' => (int) $job->total_rows_processed,
            ] : null);

            return $config;
        });

        return Inertia::render('import-export/imports/index', [
            'configs' => $configs,
            'types' => ImportExportRegistry::TYPES,
            'filters' => [...$request->only(['search']), ...$table->props()],
        ]);
    }

    /**
     * Import types held back from the create wizard — none anymore. Master
     * data types (categories/attributes/attribute_families/attribute_options)
     * were gated off here while the wizard only supported products; the
     * Master/Product split in imports/create.tsx now covers them properly
     * (edit() already exposed the full, unrestricted type list, so an
     * existing master-data import config could always be edited — only
     * *creating* a new one was blocked).
     */
    private const CREATE_DISABLED_TYPES = [];

    public function create(): Response
    {
        return Inertia::render('import-export/imports/create', [
            'types' => collect(ImportExportRegistry::TYPES)
                ->reject(fn (string $type) => in_array($type, self::CREATE_DISABLED_TYPES, true))
                ->values(),
            'requiredColumnsByType' => $this->requiredColumnsByType(),
            'columnLabelsByType' => $this->columnLabelsByType(),
            // "แบบง่าย": the basic family's columns, no category to pick (BasicImportFamily)
            'basicFamily' => BasicImportFamily::summary(),
        ]);
    }

    /**
     * Column schema for one import type, resolved for the current user and
     * (products only) the Attribute Family/Families resolved for the wizard's
     * chosen Category/Subcategory/Product Group — powers the wizard's
     * "review" step: which columns exist, which are required, their labels,
     * and a one-row sample preview. Kept as a plain JSON endpoint so the
     * wizard can refetch it when the selection changes without a full reload.
     *
     * $family may hold several comma-separated Attribute Family codes (the
     * union of every family bound to the selected Product Group — see
     * categoryAttributeFamilies() below) — ProductRowImporter resolves the
     * union of their attributes, same as it always did for a single code.
     */
    public function schema(Request $request, string $type): JsonResponse
    {
        abort_unless(in_array($type, ImportExportRegistry::TYPES, true), 404);

        $family = $type === 'products' ? $request->string('family')->toString() : '';
        $family = $family !== '' ? $family : null;

        $importer = ImportExportRegistry::importer($type, $request->user(), null, $family);
        $sample = SampleTemplateBuilder::build($type, $request->user(), $family);

        $standard = [
            'columns' => $importer->columns(),
            'required' => $importer->requiredColumns(),
            'labels' => $importer->columnLabels(),
        ];

        if ($type === 'categories') {
            // ERP layout first (what the sample now is); the one-row-per-node
            // layout is still accepted — the preflight checks whichever the
            // uploaded file's header matches
            return response()->json(self::erpCategorySchema() + ['alternate' => $standard, 'sample' => $sample]);
        }

        return response()->json($standard + ['sample' => $sample]);
    }

    /**
     * Nested Category/Subcategory/Product Group tree for the product-import
     * wizard's "family" step — same cached payload CategoryController::tree()
     * serves to CategoryCascadeSelect (see Category::treeArray()), just
     * exposed under an import_configs-gated route so import-only roles
     * (without the separate `categories` permission) can still use it.
     */
    public function categoryTree(): JsonResponse
    {
        return response()->json(Category::treeArray());
    }

    /**
     * Attribute Family/Families bound to one Product Group (a leaf Category)
     * via `category_attribute_family` — resolves what the wizard's "family"
     * step shows once the user finishes drilling down the cascade, ordered
     * the same way Category::attributeFamilies() always has (sort_order).
     */
    public function categoryAttributeFamilies(Category $category): JsonResponse
    {
        return response()->json(
            $category->attributeFamilies()
                ->get(['attribute_families.code', 'attribute_families.name'])
                ->map(fn (AttributeFamily $family) => ['code' => $family->code, 'name' => $family->name])
                ->values()
        );
    }

    /**
     * Union of the Attribute Families bound to many Product Groups at once —
     * the wizard's multi-select picker can tick every group (~900), which is
     * one request here instead of one per group.
     */
    public function categoryAttributeFamiliesBulk(Request $request): JsonResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array', 'max:5000'],
            'ids.*' => ['integer'],
        ])['ids'];

        $families = AttributeFamily::query()
            ->whereIn('id', DB::table('category_attribute_family')->whereIn('category_id', $ids)->select('family_id'))
            ->orderBy('name')
            ->get(['code', 'name']);

        // "แบบละเอียด" needs the basic family's fields on every picked group: the groups that
        // aren't bound to it block the wizard until they're bound (family bindings page)
        $basic = BasicImportFamily::current();
        $missingBasic = $basic
            ? Category::whereIn('id', $ids)
                ->whereDoesntHave('children')
                ->whereNotExists(fn ($q) => $q->from('category_attribute_family as caf')
                    ->whereColumn('caf.category_id', 'categories.id')
                    ->where('caf.family_id', $basic->id))
                ->orderBy('code')
                ->get(['id', 'code', 'name'])
                ->map(fn (Category $c) => ['id' => $c->id, 'code' => $c->code, 'name' => $c->name])
                ->values()
            : [];

        return response()->json([
            'families' => $families->map(fn (AttributeFamily $f) => ['code' => $f->code, 'name' => $f->name])->values(),
            'basic' => $basic ? ['code' => $basic->code, 'name' => $basic->name ?: $basic->code] : null,
            'missing_basic' => $missingBasic,
        ]);
    }

    /**
     * ทุก Attribute Family สำหรับโหมด "ตามตระกูลแอตทริบิวต์" ของขั้นตอน
     * family ใน wizard — ไฟล์ที่มีหลายกลุ่มสินค้าแต่ใช้ตระกูลเดียวกัน (เช่น
     * ตระกูลพื้นฐานที่ผูกอยู่กับหลายร้อยกลุ่ม) เลือกตระกูลได้ตรงๆ แทนการต้อง
     * เลือกกลุ่มสินค้าสักกลุ่มมาแทน groups_count = จำนวนกลุ่มสินค้าที่ผูก
     * ตระกูลนั้นอยู่ เรียงมากไปน้อยให้ตระกูลที่ใช้ร่วมกันหลายกลุ่มขึ้นก่อน
     */
    public function attributeFamilies(): JsonResponse
    {
        $groupsCount = DB::table('category_attribute_family')
            ->select('family_id', DB::raw('count(*) as groups_count'))
            ->groupBy('family_id')
            ->pluck('groups_count', 'family_id');

        return response()->json(
            AttributeFamily::cachedList()
                ->map(fn (AttributeFamily $family) => [
                    'code' => $family->code,
                    'name' => $family->name,
                    'groups_count' => (int) ($groupsCount[$family->id] ?? 0),
                ])
                ->sortBy([['groups_count', 'desc'], ['name', 'asc']])
                ->values()
        );
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validateConfig($request);
        // a simple products import follows the basic family whenever it runs (BasicImportFamily::familyCodeFor())
        $validated['use_basic_family'] = $validated['type'] === 'products' && $request->boolean('use_basic_family');
        if ($validated['use_basic_family']) {
            $validated['family_code'] = BasicImportFamily::current()?->code;
        }

        $config = CodeGenerator::createWithRetry('import_configs', $validated['type'], fn ($code) => ImportConfig::create([
            ...collect($validated)->except('file')->all(),
            'code' => $code,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]));

        $this->storeUploadedFile($request, $config);

        if ($request->boolean('run')) {
            return $this->dispatchImportJob($request, $config->fresh());
        }

        return to_route('importExport.imports.index')->with('success', 'Import configuration saved.');
    }

    public function edit(ImportConfig $importConfig): Response
    {
        return Inertia::render('import-export/imports/edit', [
            'config' => $importConfig,
            'canEditCode' => CodeRenameGuard::canEdit('import_configs'),
            'codeLocked' => false,
            'types' => ImportExportRegistry::TYPES,
            'requiredColumnsByType' => $this->requiredColumnsByType(),
            'columnLabelsByType' => $this->columnLabelsByType(),
        ]);
    }

    public function update(Request $request, ImportConfig $importConfig): RedirectResponse
    {
        $newCode = CodeRenameGuard::resolve($request, $importConfig, 'import_configs');

        $validated = $this->validateConfig($request);
        // the edit page doesn't switch simple/detailed mode; a stray null must not hit the NOT NULL column
        if (array_key_exists('use_basic_family', $validated)) {
            $validated['use_basic_family'] = $importConfig->type === 'products' && (bool) $validated['use_basic_family'];
        }

        if ($newCode !== null) {
            DB::transaction(function () use ($importConfig, $newCode) {
                $importConfig->update(['code' => $newCode]);
                // job history shows the profile by this snapshot — match on the
                // FK, since config_code also holds unrelated labels for other jobs
                DB::table('job_trackers')->where('import_config_id', $importConfig->id)->update(['config_code' => $newCode]);
            });
        }

        $importConfig->update([
            ...collect($validated)->except('file')->all(),
            'updated_by' => $request->user()?->id,
        ]);

        $this->storeUploadedFile($request, $importConfig);

        if ($request->boolean('run')) {
            return $this->dispatchImportJob($request, $importConfig->fresh());
        }

        return to_route('importExport.imports.index')->with('success', 'Import configuration saved.');
    }

    public function destroy(ImportConfig $importConfig): RedirectResponse
    {
        if ($importConfig->source_file_path) {
            Storage::disk('local')->delete($importConfig->source_file_path);
        }
        $importConfig->delete();

        return to_route('importExport.imports.index')->with('success', 'Import configuration deleted.');
    }

    public function run(Request $request, ImportConfig $importConfig): RedirectResponse
    {
        return $this->dispatchImportJob($request, $importConfig);
    }

    private function dispatchImportJob(Request $request, ImportConfig $importConfig): RedirectResponse
    {
        if (! $importConfig->source_file_path) {
            return back()->withErrors(['file' => 'Upload a file before running the import.']);
        }

        $tracker = JobTracker::create([
            'job_type' => 'import',
            'entity_type' => $importConfig->type,
            'config_code' => $importConfig->code,
            'import_config_id' => $importConfig->id,
            'status' => 'pending',
            'user_id' => $request->user()?->id,
        ]);

        ProcessImportJob::dispatch($tracker->id);

        // งาน import แก้ข้อมูลจำนวนมากแบบ bulk (บางส่วนผ่าน upsert ที่ไม่ยิง
        // model event) เลยบันทึกไว้ที่นี่ว่าใครสั่งรัน config ไหน ด้วยไฟล์อะไร
        AuditLog::record('import_run', $importConfig, null, [
            'job_tracker_id' => $tracker->id,
            'type' => $importConfig->type,
            'source_file_path' => $importConfig->source_file_path,
        ]);

        return to_route('importExport.jobs.show', $tracker->id)->with('success', 'Import job queued.');
    }

    public function sample(Request $request, string $type): BinaryFileResponse
    {
        abort_unless(in_array($type, ImportExportRegistry::TYPES, true), 404);

        $validated = $request->validate([
            'format' => ['nullable', Rule::in(['csv', 'xlsx'])],
            'family' => ['nullable', 'string'],
            // master types only: every existing record instead of the example
            // row (small tables — synchronous; products go through queueSampleData)
            'with_data' => ['nullable', 'boolean'],
        ]);
        $format = $validated['format'] ?? 'csv';
        $family = $type === 'products' ? ($validated['family'] ?? null) : null;
        $withData = $type !== 'products' && $request->boolean('with_data');

        $tempPath = sys_get_temp_dir().'/import_sample_'.Str::uuid().'.'.$format;
        if ($type === 'products' && $format === 'xlsx') {
            // the blank products file with its instructions and example products, like Shopee's
            ProductImportTemplate::write($tempPath, auth()->user(), $family);
        } else {
            $table = SampleTemplateBuilder::build($type, auth()->user(), $family, null, $withData);
            SpreadsheetWriter::write($tempPath, $format, $table['columns'], $table['rows']);
        }

        return response()->download($tempPath, ($withData ? "{$type}_data" : "{$type}_sample").".{$format}")->deleteFileAfterSend(true);
    }

    /**
     * Products import template pre-filled with the existing products of the
     * wizard's scope — the ticked Product Groups (or all of them), or the
     * chosen Attribute Families. Queued (BuildImportSampleDataJob) because a
     * wide scope runs far past max_execution_time in a request; the user gets
     * a bell notification with the download link. POST so a long scope (many
     * group ids / family codes) travels in the body, not the URL.
     */
    public function queueSampleData(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'format' => ['required', Rule::in(['csv', 'xlsx'])],
            // columns narrowing, same as the GET template (null = every attribute)
            'family' => ['nullable', 'string'],
            'scope' => ['required', Rule::in(['all_groups', 'groups', 'families'])],
            'categories' => ['required_if:scope,groups', 'array'],
            'categories.*' => ['integer'],
            'scope_families' => ['required_if:scope,families', 'array'],
            'scope_families.*' => ['string'],
        ]);

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => 'import_sample_data',
            'status' => 'pending',
            'user_id' => $request->user()?->id,
        ]);

        BuildImportSampleDataJob::dispatch($tracker->id, [
            'format' => $validated['format'],
            'family' => ($validated['family'] ?? '') !== '' ? $validated['family'] : null,
            'scope' => $validated['scope'],
            'categories' => array_map('intval', $validated['categories'] ?? []),
            'scope_families' => array_values($validated['scope_families'] ?? []),
            'locale' => app()->getLocale(),
        ]);

        // the "Creating file…" dialog posts with fetch and polls ownFileStatus
        if ($request->wantsJson()) {
            return response()->json([
                'tracker_id' => $tracker->id,
                'status_url' => route('importExport.jobs.ownFileStatus', $tracker, false),
            ]);
        }

        return back()
            ->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'))
            ->with('flash_link', JobTracker::downloadQueueLink($request->user()));
    }

    /** Download link from BuildImportSampleDataJob's notification — owner only. */
    public function downloadSampleData(Request $request, JobTracker $jobTracker): StreamedResponse
    {
        abort_unless(
            $jobTracker->config_code === 'import_sample_data'
                && $jobTracker->user_id === $request->user()?->id
                && $jobTracker->status === 'completed'
                && $jobTracker->result_file_path
                && Storage::disk('local')->exists($jobTracker->result_file_path),
            404
        );

        return Storage::disk('local')->download($jobTracker->result_file_path, basename($jobTracker->result_file_path));
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function requiredColumnsByType(): array
    {
        return collect(ImportExportRegistry::TYPES)
            ->mapWithKeys(fn (string $type) => [$type => $type === 'categories'
                ? self::erpCategorySchema()['required']
                : ImportExportRegistry::importer($type)->requiredColumns()])
            ->all();
    }

    /**
     * Categories import in the ERP layout — codes are the lower-cased ERP
     * headers, labels the headers themselves (the ERP's own names).
     *
     * @return array{columns: list<string>, required: list<string>, labels: array<string, string>}
     */
    private static function erpCategorySchema(): array
    {
        $labels = [];
        foreach (ErpCategoryConverter::HEADERS as $header) {
            $labels[strtolower($header)] = $header;
        }

        return ['columns' => array_keys($labels), 'required' => ['maincatid', 'maincatname'], 'labels' => $labels];
    }

    /**
     * code => localized label, per type — lets the "Required fields" chips
     * show e.g. "Product Name" instead of the raw `pname` code.
     *
     * @return array<string, array<string, string>>
     */
    private function columnLabelsByType(): array
    {
        return collect(ImportExportRegistry::TYPES)
            ->mapWithKeys(fn (string $type) => [$type => $type === 'categories'
                ? self::erpCategorySchema()['labels'] + ImportExportRegistry::importer($type)->columnLabels()
                : ImportExportRegistry::importer($type)->columnLabels()])
            ->all();
    }

    private function validateConfig(Request $request): array
    {
        return $request->validate([
            'type' => ['required', 'in:'.implode(',', ImportExportRegistry::TYPES)],
            'file_format' => ['required', 'in:csv,xls,xlsx'],
            'field_separator' => ['nullable', 'string', 'max:5'],
            'action' => ['required', 'in:create_update,delete'],
            'validation_strategy' => ['required', 'in:skip_errors,stop_on_errors'],
            'ai_translate' => ['nullable', 'boolean'],
            'use_basic_family' => ['nullable', 'boolean'],
            'source_locale' => ['required', 'string', Rule::in(Locale::active()->pluck('code')->all())],
            // Comma-separated list of Attribute Family codes (the wizard's
            // category picker may resolve more than one family for a single
            // Product Group) — Rule::exists() only checks a single scalar,
            // so each code is validated individually here instead.
            'family_code' => ['nullable', 'string', function (string $attribute, mixed $value, \Closure $fail) {
                $codes = array_values(array_filter(array_map('trim', explode(',', (string) $value))));
                if ($codes === []) {
                    return;
                }
                $missing = array_diff($codes, AttributeFamily::whereIn('code', $codes)->pluck('code')->all());
                if ($missing !== []) {
                    $fail("The {$attribute} contains unknown Attribute Family code(s): ".implode(', ', $missing));
                }
            }],
            'allowed_errors' => ['required', 'integer', 'min:0'],
            'image_directory_path' => ['nullable', 'string', 'max:255'],
            'file' => ['nullable', 'file', 'max:20480'],
        ]);
    }

    private function storeUploadedFile(Request $request, ImportConfig $config): void
    {
        if (! $request->hasFile('file')) {
            return;
        }

        if ($config->source_file_path) {
            Storage::disk('local')->delete($config->source_file_path);
        }

        $file = $request->file('file');
        $path = $file->store("imports/{$config->id}", 'local');
        $config->update([
            'source_file_path' => $path,
            'source_file_name' => $file->getClientOriginalName(),
        ]);
    }
}
