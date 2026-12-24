<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Concerns\HasVersionHistory;
use App\Http\Controllers\Controller;
use App\Models\Category;
use App\Models\CategoryField;
use App\Models\Locale;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\GridManager;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use App\Support\TranslationTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class CategoryFieldController extends Controller
{
    use HasVersionHistory;


    /**
     * แสดงรายการ category field ทั้งหมด
     */
    public function index(Request $request): Response
    {
        $search = $request->input('search');

        $perPage = (int) $request->input('per_page', 15);
        if (!in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $filterColumns = [
            'code' => ['label' => 'Code', 'type' => 'string', 'filterable' => true],
            'type' => ['label' => 'Type', 'type' => 'string', 'filterable' => true],
            'is_required' => ['label' => 'Required', 'type' => 'boolean', 'filterable' => true],
            'status' => ['label' => 'Status', 'type' => 'boolean', 'filterable' => true],
        ];

        // the column header filters and sort (TableQuery); the labels are a JSON object locale id => label
        $table = TableQuery::make($request, [
            'id' => TableColumn::text(),
            'code' => TableColumn::text(),
            'label' => TableColumn::text()->sortBy(false)->filterUsing(fn ($q, string $value) => match ($value) {
                TableColumn::EMPTY => $q->whereRaw("not exists (select 1 from jsonb_each_text(coalesce(labels, '{}')::jsonb) as l where btrim(l.value) <> '')"),
                TableColumn::FILLED => $q->whereRaw("exists (select 1 from jsonb_each_text(coalesce(labels, '{}')::jsonb) as l where btrim(l.value) <> '')"),
                default => $q->whereRaw('exists (select 1 from jsonb_each_text(coalesce(labels, \'{}\')::jsonb) as l where l.value ilike ?)', ['%'.TableQuery::escapeLike($value).'%']),
            }),
            'type' => TableColumn::text(),
            'required' => TableColumn::boolean('is_required'),
            'status' => TableColumn::boolean(),
            'position' => TableColumn::text(),
        ]);

        $query = CategoryField::query()
            ->when($search, function ($query, $search) {
                $query->where(fn ($w) => $w->where('code', 'ilike', "%{$search}%")
                    ->orWhere('type', 'ilike', "%{$search}%")
                    ->orWhere('display_section', 'ilike', "%{$search}%"));
            })
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('position')))
            ->orderBy('id', 'desc');

        GridManager::applyFilters($query, $filterColumns, (array) $request->input('filters', []));

        $fields = $query->paginate($perPage)->withQueryString();

        return Inertia::render('catalog/categoryFields/index', [
            'fields' => $fields,
            'filters' => [...$request->only(['search', 'filters']), ...$table->props()],
            'filterColumns' => $filterColumns,
        ]);
    }

    /**
     * แสดงฟอร์มสำหรับสร้าง category field ใหม่
     */
    public function create(): Response
    {
        return Inertia::render('catalog/categoryFields/create');
    }

    /**
     * บันทึก category field ที่สร้างใหม่ลงฐานข้อมูล
     */
    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'in:Text,Textarea,Boolean,Select,Multiselect,Datetime,Date,Image,File,Checkbox'],
            'labels' => ['required', 'array'],
            'labels.*' => ['nullable', 'string', 'max:255'],
            'options' => ['nullable', 'array', 'required_if:type,Select,Multiselect'],
            'options.*' => ['string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'is_ai_translate' => ['nullable', 'boolean'],
            'status' => ['required', 'boolean'],
            'position' => ['required', 'integer'],
            'display_section' => ['nullable', 'string', 'max:100'],
        ]);

        $field = CodeGenerator::createWithRetry('category_fields', 'field', fn ($code) => CategoryField::create([
            ...$validated,
            'code' => $code,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]));

        $this->autoTranslate($field, $validated['labels']);

        return to_route('catalog.categoryFields.index')->with('success', 'Category field created successfully.');
    }

    /**
     * แสดงฟอร์มสำหรับแก้ไข category field ที่ระบุ
     */
    public function edit(CategoryField $categoryField): Response
    {
        return Inertia::render('catalog/categoryFields/edit', [
            'field' => $categoryField,
            'canViewHistory' => auth()->user()?->hasPermission('category_fields', 'view_history') ?? false,
            'canEditCode' => CodeRenameGuard::canEdit('category_fields'),
            'codeLocked' => false,
        ]);
    }

    public function history(CategoryField $categoryField): JsonResponse
    {
        return response()->json(['history' => $this->versionHistoryFor($categoryField)]);
    }

    /**
     * อัปเดต category field ที่ระบุในฐานข้อมูล
     */
    public function update(Request $request, CategoryField $categoryField): RedirectResponse
    {
        // categories.additional_data is keyed by field code, next to the
        // built-in 'name_eng' key (CategoryController / CategoryMatcher) —
        // renaming a field onto it would overwrite that value
        $newCode = CodeRenameGuard::resolve($request, $categoryField, 'category_fields', reservedCodes: ['name_eng']);

        $validated = $request->validate([
            'type' => ['required', 'in:Text,Textarea,Boolean,Select,Multiselect,Datetime,Date,Image,File,Checkbox'],
            'labels' => ['required', 'array'],
            'labels.*' => ['nullable', 'string', 'max:255'],
            'options' => ['nullable', 'array', 'required_if:type,Select,Multiselect'],
            'options.*' => ['string', 'max:255'],
            'is_required' => ['required', 'boolean'],
            'is_ai_translate' => ['nullable', 'boolean'],
            'status' => ['required', 'boolean'],
            'position' => ['required', 'integer'],
            'display_section' => ['nullable', 'string', 'max:100'],
        ]);

        DB::transaction(function () use ($categoryField, $validated, $newCode, $request) {
            if ($newCode !== null) {
                // move each category's stored value onto the new key
                // (jsonb_exists() rather than the `?` operator, which PDO
                // would read as a placeholder)
                DB::update(
                    'UPDATE categories SET additional_data = (additional_data - ?) || jsonb_build_object(?::text, additional_data -> ?) WHERE jsonb_exists(additional_data, ?)',
                    [$categoryField->code, $newCode, $categoryField->code, $categoryField->code],
                );
            }

            $categoryField->update([
                ...$validated,
                'code' => $newCode ?? $categoryField->code,
                'updated_by' => $request->user()?->id,
            ]);
        });

        if ($newCode !== null) {
            Category::bumpTreeCacheVersion();
        }

        $this->autoTranslate($categoryField, $validated['labels']);

        return to_route('catalog.categoryFields.index')->with('success', 'Category field updated successfully.');
    }

    /**
     * ถ้าเปิด "AI translate" ไว้ จะ queue job ไปเติม label ให้ทุก locale
     * ที่ active อยู่แล้วยังไม่มีค่า — ใช้ pattern เดียวกับ
     * AttributeController/AttributeOptionController แต่เขียนลงคอลัมน์
     * JSON `labels` แทนที่จะเป็นตาราง translations แยกต่างหาก (ดู
     * AttributeAutoTranslator::fillMissingJsonColumn())
     */
    private function autoTranslate(CategoryField $field, array $labels): void
    {
        if (!$field->is_ai_translate) {
            return;
        }

        [$sourceLocaleId, $sourceLabel] = $this->resolveAutoTranslateSource($labels);

        if ($sourceLocaleId === null || $sourceLabel === '') {
            return;
        }

        TranslationTracking::dispatchJsonLabels(
            CategoryField::class,
            $field->id,
            'labels',
            $sourceLocaleId,
            $sourceLabel,
            'category_fields',
            $field->code,
            auth()->id(),
        );
    }

    /**
     * เลือกว่าจะแปลจาก locale ไหน จะพยายามใช้ locale default ของแอปก่อน
     * ถ้ามีค่ากรอกไว้ แต่ถ้าไม่มีก็ fallback ไปใช้ locale ไหนก็ได้ที่มี
     * label อยู่ — ดู AttributeController::resolveAutoTranslateSource()
     * ประกอบว่าทำไมการบังคับให้ต้องมี locale default เท่านั้นถึงทำให้
     * auto-translation ถูกข้ามไปเงียบๆ สำหรับ field ที่กรอกไว้แค่ภาษาอื่น
     *
     * @param  array<int|string, mixed>  $labels
     * @return array{0: int|null, 1: string}
     */
    private function resolveAutoTranslateSource(array $labels): array
    {
        $defaultLocaleId = Locale::idForCode(config('app.locale'));
        $defaultLabel = trim((string) ($labels[$defaultLocaleId] ?? ''));

        if ($defaultLocaleId !== null && $defaultLabel !== '') {
            return [$defaultLocaleId, $defaultLabel];
        }

        foreach ($labels as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';
            if ($label !== '') {
                return [(int) $localeId, $label];
            }
        }

        return [null, ''];
    }

    /**
     * ลบ category field ที่ระบุออกจากฐานข้อมูล
     */
    public function destroy(CategoryField $categoryField): RedirectResponse
    {
        $categoryField->delete();

        return to_route('catalog.categoryFields.index')->with('success', 'Category field deleted successfully.');
    }
}
