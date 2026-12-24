<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\SyncsAttributeOptionMirror;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AuditLog;
use App\Models\BusinessType;
use App\Models\BusinessTypeTranslation;
use App\Models\Locale;
use App\Services\CodeRenameGuard;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use App\Support\TranslationTracking;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ประเภทธุรกิจ" (Business Types) master — CRUD over the `business_types`
 * table (name + description + status). Same list / create-page / edit-page
 * shape as the other catalog master screens; `edit_business_types` covers
 * every write. `code` is auto-generated (never shown on the form, same as
 * Brands/Product Groups). Every write also mirrors into the `business_type`
 * attribute's options (see SyncsAttributeOptionMirror), so it drives that
 * dropdown in Edit Product.
 *
 * `name` มีคำแปลหลายภาษาจริงแล้ว (ดู BusinessTypeTranslation / migration
 * create_business_type_translations_table) — ฟอร์มรับ `translations` (array
 * locale_id => label) แบบเดียวกับ BaseUnitController/BrandController แทนที่
 * จะเป็นช่อง `name` เดี่ยวๆ เหมือนเดิม คอลัมน์ `name` ยังคงเก็บชื่อของ locale
 * เริ่มต้นของแอปไว้เป็น fallback (ที่อื่นในระบบยังอ้างอิงคอลัมน์นี้ตรงๆ อยู่)
 */
class BusinessTypeController extends Controller
{
    use SyncsAttributeOptionMirror;

    private const MIRROR_ATTRIBUTE = 'business_type';

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));

        // the column header filters and sort (TableQuery)
        $table = TableQuery::make($request, [
            'code' => TableColumn::text(),
            'name' => TableColumn::text()->orTranslation(),
            'description' => TableColumn::text(),
            'is_active' => TableColumn::boolean(),
        ]);

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $businessTypes = BusinessType::query()
            ->when($search !== '', function ($q) use ($search) {
                $q->where(fn ($w) => $w->where('code', 'ilike', "%{$search}%")->orWhere('name', 'ilike', "%{$search}%")->orWhere('description', 'ilike', "%{$search}%"));
            })
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('name')))
            ->paginate($perPage)
            ->withQueryString();

        // `name` ดิบเป็นแค่ fallback ของ locale เริ่มต้นของแอป — หน้า list เดิม
        // ส่งค่านี้ตรงๆ ไม่เคย resolve ตาม locale ปัจจุบันเลย ทับด้วยคำแปลของ
        // locale ปัจจุบันตรงนี้ก่อนส่งออกไป ถ้ามี (ไม่งั้นคงค่าดิบไว้เป็น fallback)
        $localeId = Locale::idForCode(app()->getLocale());
        $businessTypes->through(function (BusinessType $businessType) use ($localeId) {
            $label = $localeId ? $businessType->translations->firstWhere('locale_id', $localeId)?->label : null;
            if ($label !== null && trim($label) !== '') {
                $businessType->name = $label;
            }

            return $businessType;
        });

        return Inertia::render('catalog/business-types/index', [
            'businessTypes' => $businessTypes,
            'filters' => [
                'search' => $search,
                ...$table->props(),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/business-types/create');
    }

    public function store(Request $request): RedirectResponse
    {
        // typed on the create form; the edit form shows it read-only (update() never changes it)
        $request->validate(['code' => ['required', 'string', 'max:50', 'regex:'.CodeRenameGuard::PATTERN, Rule::unique('business_types', 'code')]]);

        $validated = $this->validatePayload($request);
        $translations = $validated['translations'];

        $businessType = BusinessType::create([
            'code' => $request->input('code'),
            'name' => $validated['name'],
            'description' => $validated['description'],
            'is_active' => $validated['is_active'],
        ]);

        $this->syncTranslations($businessType, $translations);
        $this->autoTranslate($businessType, $translations);

        $this->syncAttributeOptionMirror(self::MIRROR_ATTRIBUTE, null, $businessType->code, $businessType->name, $businessType->is_active);

        if ($attribute = $this->auditAttribute()) {
            AuditLog::record('business_type_created', $attribute, null, $this->auditFields($businessType));
        }

        return to_route('catalog.businessTypes.index')->with('success', 'Business type added successfully.');
    }

    public function edit(BusinessType $businessType): Response
    {
        $translations = $businessType->translations
            ->mapWithKeys(fn (BusinessTypeTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();

        return Inertia::render('catalog/business-types/edit', [
            'businessType' => [
                'id' => $businessType->id,
                'code' => $businessType->code,
                'name' => $businessType->name,
                'description' => $businessType->description,
                'is_active' => $businessType->is_active,
            ],
            'translations' => $translations,
        ]);
    }

    public function update(Request $request, BusinessType $businessType): RedirectResponse
    {
        $validated = $this->validatePayload($request, $businessType);
        $translations = $validated['translations'];

        $oldFields = $this->auditFields($businessType);

        $businessType->update([
            'name' => $validated['name'],
            'description' => $validated['description'],
            'is_active' => $validated['is_active'],
        ]);

        $this->syncTranslations($businessType, $translations);
        $this->autoTranslate($businessType, $translations);

        $this->syncAttributeOptionMirror(self::MIRROR_ATTRIBUTE, $businessType->code, $businessType->code, $businessType->name, $businessType->is_active);

        if ($attribute = $this->auditAttribute()) {
            $newFields = $this->auditFields($businessType->fresh());
            if ($oldFields !== $newFields) {
                AuditLog::record('business_type_updated', $attribute, $oldFields, $newFields);
            }
        }

        return to_route('catalog.businessTypes.index')->with('success', 'Business type updated successfully.');
    }

    public function destroy(BusinessType $businessType): RedirectResponse
    {
        $oldFields = $this->auditFields($businessType);
        $attribute = $this->auditAttribute();

        $businessType->delete();

        $this->removeAttributeOptionMirror(self::MIRROR_ATTRIBUTE, $businessType->code);

        if ($attribute) {
            AuditLog::record('business_type_deleted', $attribute, $oldFields, null);
        }

        return to_route('catalog.businessTypes.index')->with('success', 'Business type deleted successfully.');
    }

    /**
     * ตรวจ translations ก่อน (ต้องมีอย่างน้อยหนึ่งภาษาไม่ว่างเปล่า) แล้วค่อย
     * resolve เป็น `name` เดี่ยวๆ (ของ locale เริ่มต้นของแอป) เพื่อเช็ค unique
     * กับ business_types.name ต่อ — ต้องทำเป็น 2 ขั้นแบบนี้เพราะฟอร์มไม่ได้ส่ง
     * `name` มาตรงๆ อีกต่อไป (ส่งเป็น translations array แทน)
     *
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?BusinessType $businessType = null): array
    {
        $validated = $request->validate([
            'translations' => ['required', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
            'description' => ['nullable', 'string', 'max:4000'],
            'is_active' => ['boolean'],
        ]);

        $translations = $validated['translations'];
        $name = $this->resolveName($translations);

        Validator::make(
            ['translations' => $name],
            ['translations' => ['required', 'string', 'max:255', Rule::unique('business_types', 'name')->ignore($businessType?->id)]],
        )->validate();

        return [
            'name' => $name,
            'translations' => $translations,
            'description' => $request->input('description'),
            'is_active' => $request->boolean('is_active', true),
        ];
    }

    /**
     * คัดลอกมาจาก BaseUnitController::resolveName() — ทำให้คอลัมน์ `name`
     * ตรงกับคำแปลของ locale เริ่มต้นของแอปเสมอ
     */
    private function resolveName(array $translations): ?string
    {
        $defaultLocaleId = Locale::idForCode(config('app.locale'));

        if ($defaultLocaleId !== null && ! empty(trim((string) ($translations[$defaultLocaleId] ?? '')))) {
            return trim($translations[$defaultLocaleId]);
        }

        $firstNonEmpty = collect($translations)->first(fn ($label) => is_string($label) && trim($label) !== '');

        return $firstNonEmpty !== null ? trim($firstNonEmpty) : null;
    }

    /**
     * คัดลอกมาจาก BaseUnitController::autoTranslate() — ยึดตามแฟล็ก
     * "AI translate" ของ attribute แม่ (business_type) เหมือนกับ master อื่นๆ
     * ที่มีคำแปลหลายภาษา
     */
    private function autoTranslate(BusinessType $businessType, array $translations): void
    {
        $attribute = Attribute::where('code', self::MIRROR_ATTRIBUTE)->first();
        if (! $attribute || ! $attribute->is_ai_translate) {
            return;
        }

        [$sourceLocaleId, $sourceLabel] = $this->resolveAutoTranslateSource($translations);

        if ($sourceLocaleId === null || $sourceLabel === '') {
            return;
        }

        TranslationTracking::dispatchLabels(
            BusinessTypeTranslation::class,
            'business_type_id',
            $businessType->id,
            $sourceLocaleId,
            $sourceLabel,
            'business-types',
            $businessType->code,
            auth()->id(),
        );
    }

    /**
     * คัดลอกมาจาก BaseUnitController::resolveAutoTranslateSource()
     *
     * @param  array<int|string, mixed>  $translations
     * @return array{0: int|null, 1: string}
     */
    private function resolveAutoTranslateSource(array $translations): array
    {
        $defaultLocaleId = Locale::idForCode(config('app.locale'));
        $defaultLabel = trim((string) ($translations[$defaultLocaleId] ?? ''));

        if ($defaultLocaleId !== null && $defaultLabel !== '') {
            return [$defaultLocaleId, $defaultLabel];
        }

        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';
            if ($label !== '') {
                return [(int) $localeId, $label];
            }
        }

        return [null, ''];
    }

    /**
     * คัดลอกมาจาก BaseUnitController::syncTranslations()
     */
    private function syncTranslations(BusinessType $businessType, array $translations): void
    {
        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';

            if ($label === '') {
                BusinessTypeTranslation::where('business_type_id', $businessType->id)
                    ->where('locale_id', $localeId)
                    ->delete();

                continue;
            }

            BusinessTypeTranslation::updateOrCreate(
                ['business_type_id' => $businessType->id, 'locale_id' => $localeId],
                ['label' => $label]
            );
        }
    }

    /**
     * The `business_type` attribute this master mirrors into — logging audit
     * events onto it (rather than BusinessType, which has no History tab of
     * its own) surfaces business-type create/update/delete right on that
     * attribute's existing History tab, same as Brand/BaseUnit do for
     * `pbrand`/`pbaseunit` (see BrandController::auditFields()'s docblock).
     * Nullable defensively (matches autoTranslate()'s own lookup above) —
     * skips logging rather than fatal if the attribute is ever missing.
     */
    private function auditAttribute(): ?Attribute
    {
        return Attribute::where('code', self::MIRROR_ATTRIBUTE)->first();
    }

    /**
     * Same shape as BrandController::auditFields()/BaseUnitController::auditFields()
     * — prefixed business_type#{id}.* snapshot, translations included so an
     * edit to a non-default-locale label alone still registers as a change.
     */
    private function auditFields(BusinessType $businessType): array
    {
        $prefix = "business_type#{$businessType->id}";

        $fields = collect($businessType->only(['code', 'name', 'description', 'is_active']))
            ->mapWithKeys(fn ($value, $key) => ["{$prefix}.{$key}" => $value])
            ->all();

        $fields["{$prefix}.translations"] = $businessType->translations
            ->mapWithKeys(fn (BusinessTypeTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();

        return $fields;
    }
}
