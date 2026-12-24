<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\SyncsAttributeOptionMirror;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AuditLog;
use App\Models\Currency;
use App\Models\Locale;
use App\Models\Vendor;
use App\Models\VendorBusinessType;
use App\Models\VendorPaymentType;
use App\Models\VendorTranslation;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use App\Support\TranslationTracking;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "เวนเดอร์" (Vendors) master — CRUD over the `vendors` table. Field set and
 * layout mirror the supplied "สร้างเวนเดอร์" screenshot: vendor details +
 * a contact-info block. Same list / create-page / edit-page shape as the
 * other catalog master screens; `edit_vendors` covers every write. Every
 * write also mirrors into the `vendor` attribute's options (see
 * SyncsAttributeOptionMirror), so it drives that dropdown in Edit Product.
 *
 * `name` มีคำแปลหลายภาษาจริงแล้ว (ดู VendorTranslation / migration
 * create_vendor_translations_table) — ยุบเข้ามาแทนที่คอลัมน์ `name_en` เดิม
 * (ดู migration drop_vendor_name_en_column) ฟอร์มรับ `translations` (array
 * locale_id => label) แบบเดียวกับ BaseUnitController/BrandController แทนที่
 * จะเป็นช่อง name/name_en แยกกันสองช่องเหมือนเดิม คอลัมน์ `name` ยังคงเก็บชื่อ
 * ของ locale เริ่มต้นของแอปไว้เป็น fallback (ที่อื่นในระบบยังอ้างอิงคอลัมน์นี้
 * ตรงๆ อยู่)
 */
class VendorController extends Controller
{
    use SyncsAttributeOptionMirror;

    private const MIRROR_ATTRIBUTE = 'vendor';

    /** the columns the vendor form edits (vendors/vendor-form.tsx), besides name / translations / is_active */
    private const FORM_FIELDS = [
        'code', 'vendor_type', 'short_name', 'business_type_code', 'remark', 'ship_remark',
        'invoice_name', 'tax_invoice_address_1', 'tax_invoice_address_2',
        'invoice_sub_district', 'invoice_district', 'invoice_province', 'invoice_zipcode', 'invoice_country',
        'tax_id', 'branch',
        'payment_code', 'credit_term_days', 'credit_limit', 'currency_id',
        'line_discount_rate', 'doc_discount_rate', 'payment_terms',
        'contact_name', 'contact_position', 'contact_phone', 'contact_fax', 'contact_email',
    ];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->input('search', ''));

        // the column header filters and sort (TableQuery)
        $table = TableQuery::make($request, [
            'code' => TableColumn::text(),
            'name' => TableColumn::text()->orTranslation(),
            'vendor_group' => TableColumn::option(),
            'currency' => TableColumn::text()
                ->filterUsing(fn ($q, string $value) => $value === TableColumn::EMPTY ? $q->whereNull('currency_id')
                    : ($value === TableColumn::FILLED ? $q->whereNotNull('currency_id')
                        : $q->whereHas('currency', fn ($c) => $c->where('code', 'ilike', '%'.TableQuery::escapeLike($value).'%'))))
                ->sortBy(DB::raw('(select c.code from currencies as c where c.id = vendors.currency_id)')),
            'default_price_term' => TableColumn::text(),
            'is_active' => TableColumn::boolean(),
        ]);

        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $vendors = Vendor::query()
            ->with('currency:id,code')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(fn ($w) => $w->where('code', 'ilike', "%{$search}%")
                    ->orWhere('name', 'ilike', "%{$search}%")
                    ->orWhere('short_name', 'ilike', "%{$search}%")
                    ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%")));
            })
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderBy('name')))
            ->paginate($perPage)
            ->withQueryString();

        // name_en ไม่ใช่คอลัมน์จริงอีกต่อไป (ยุบเข้า translations แล้ว) — คำนวณ
        // ค่าเดิมกลับมาจากคำแปลของ locale อังกฤษแทน เพื่อให้ vendors/index.tsx
        // (ที่โชว์ชื่ออังกฤษเป็นข้อความรองใต้ชื่อหลัก) ไม่ต้องแก้อะไรเลย — คงไว้
        // เป็น 'en' ตายตัวเสมอ ไม่ผูกกับ locale ปัจจุบัน (เป็นข้อความรองสำหรับ
        // อ้างอิงข้าม locale ไม่ใช่ตัวเดียวกับ $localeId ด้านล่าง)
        $enLocaleId = Locale::idForCode('en');
        // `name` ดิบเป็นแค่ fallback ของ locale เริ่มต้นของแอป — หน้า list เดิม
        // ส่งค่านี้ตรงๆ ไม่เคย resolve ตาม locale ปัจจุบันเลย ทับด้วยคำแปลของ
        // locale ปัจจุบันตรงนี้ก่อนส่งออกไป ถ้ามี (ไม่งั้นคงค่าดิบไว้เป็น fallback)
        $localeId = Locale::idForCode(app()->getLocale());
        $vendors->getCollection()->transform(function (Vendor $vendor) use ($enLocaleId, $localeId) {
            $vendor->currency_code = $vendor->currency?->code;
            $vendor->name_en = $enLocaleId ? ($vendor->translations->firstWhere('locale_id', $enLocaleId)?->label ?? null) : null;

            $label = $localeId ? $vendor->translations->firstWhere('locale_id', $localeId)?->label : null;
            if ($label !== null && trim($label) !== '') {
                $vendor->name = $label;
            }

            return $vendor;
        });

        return Inertia::render('catalog/vendors/index', [
            'vendors' => $vendors,
            'filters' => [
                'search' => $search,
                ...$table->props(),
            ],
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/vendors/create', $this->formOptions());
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $this->validatePayload($request);
        $translations = $validated['translations'];
        unset($validated['translations']);

        $vendor = Vendor::create(['name' => $this->resolveName($translations)] + $validated);

        $this->syncTranslations($vendor, $translations);
        $this->autoTranslate($vendor, $translations);

        $this->syncAttributeOptionMirror(self::MIRROR_ATTRIBUTE, null, $vendor->code, $vendor->name, $vendor->is_active);

        if ($attribute = $this->auditAttribute()) {
            AuditLog::record('vendor_created', $attribute, null, $this->auditFields($vendor));
        }

        return to_route('catalog.vendors.index')->with('success', 'Vendor added successfully.');
    }

    public function edit(Vendor $vendor): Response
    {
        $translations = $vendor->translations
            ->mapWithKeys(fn (VendorTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();

        return Inertia::render('catalog/vendors/edit', [
            'vendor' => $vendor->only(['id', 'name', ...self::FORM_FIELDS, 'is_active']),
            'translations' => $translations,
            'canViewHistory' => auth()->user()?->hasPermission('vendors', 'view_history') ?? false,
            ...$this->formOptions($vendor),
        ]);
    }

    /**
     * ประวัติการสร้าง / แก้ไขของเวนเดอร์หนึ่งราย (แท็บ History ของหน้าแก้ไข) — same
     * `{ history: [...] }` shape as HasVersionHistory, for HistoryPanel. The vendor_* audit
     * logs hang off the `vendor` attribute (see store()/update()/destroy()), each a full
     * `vendor#{id}.*` snapshot, so this picks out the ones for this vendor and turns each into
     * a diff of only what changed (a creation lists the filled-in fields). `name` is left out —
     * it repeats the Thai translation — and translations / currency are shown readably.
     */
    public function history(Vendor $vendor): JsonResponse
    {
        $attribute = $this->auditAttribute();
        if (! $attribute) {
            return response()->json(['history' => []]);
        }

        $prefix = "vendor#{$vendor->id}.";
        // the snapshot always holds `code`: match that exact key (`vendor#5.` must not match `vendor#55.`)
        $needle = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], json_encode($prefix.'code')).'%';

        $logs = AuditLog::where('auditable_type', $attribute->getMorphClass())
            ->where('auditable_id', $attribute->getKey())
            ->whereIn('event', ['vendor_created', 'vendor_updated', 'vendor_deleted'])
            ->where(fn ($q) => $q->whereRaw('new_values::text like ?', [$needle])->orWhereRaw('old_values::text like ?', [$needle]))
            ->orderBy('created_at')
            ->orderBy('id')
            ->with('user:id,first_name,last_name,email')
            ->get();

        $localeCodes = Locale::pluck('code', 'id')->all();
        $currencyCodes = Currency::pluck('code', 'id')->all();

        $readable = function (?array $values) use ($prefix, $localeCodes, $currencyCodes): array {
            $fields = [];
            foreach ($values ?? [] as $key => $value) {
                if (! str_starts_with($key, $prefix)) {
                    continue;
                }
                $field = substr($key, strlen($prefix));
                if ($field === 'name') {
                    continue;
                }
                if ($field === 'translations') {
                    foreach ((array) $value as $localeId => $label) {
                        $fields['name.'.($localeCodes[$localeId] ?? $localeId)] = $label;
                    }

                    continue;
                }
                if ($field === 'currency_id' && $value !== null) {
                    $value = $currencyCodes[$value] ?? $value;
                }
                $fields[$field] = $value;
            }

            return $fields;
        };

        $history = $logs->values()->map(function (AuditLog $log, int $index) use ($readable) {
            $old = $readable($log->old_values);
            $new = $readable($log->new_values);

            $diff = collect(array_unique(array_merge(array_keys($old), array_keys($new))))
                ->map(fn ($key) => ['key' => $key, 'old' => $old[$key] ?? null, 'new' => $new[$key] ?? null])
                // loose compare on purpose: "10.00" vs 10 is no change; blank-to-blank either
                ->reject(fn ($row) => (string) $row['old'] === (string) $row['new'])
                ->values();

            return [
                'version' => $index + 1,
                'event' => $log->event,
                'created_at' => $log->created_at?->toIso8601String(),
                'user' => $log->user ? ($log->user->name ?: $log->user->email) : 'System',
                'diff' => $diff,
            ];
        })->reverse()->values();

        return response()->json(['history' => $history]);
    }

    public function update(Request $request, Vendor $vendor): RedirectResponse
    {
        $oldCode = $vendor->code;

        $validated = $this->validatePayload($request, $vendor);
        $translations = $validated['translations'];
        unset($validated['translations']);

        $oldFields = $this->auditFields($vendor);

        $vendor->update(['name' => $this->resolveName($translations) ?? $vendor->name] + $validated);

        $this->syncTranslations($vendor, $translations);
        $this->autoTranslate($vendor, $translations);

        $this->syncAttributeOptionMirror(self::MIRROR_ATTRIBUTE, $oldCode, $vendor->code, $vendor->name, $vendor->is_active);

        if ($attribute = $this->auditAttribute()) {
            $newFields = $this->auditFields($vendor->fresh());
            if ($oldFields !== $newFields) {
                AuditLog::record('vendor_updated', $attribute, $oldFields, $newFields);
            }
        }

        return to_route('catalog.vendors.index')->with('success', 'Vendor updated successfully.');
    }

    public function destroy(Vendor $vendor): RedirectResponse
    {
        $oldFields = $this->auditFields($vendor);
        $attribute = $this->auditAttribute();

        $vendor->delete();

        $this->removeAttributeOptionMirror(self::MIRROR_ATTRIBUTE, $vendor->code);

        if ($attribute) {
            AuditLog::record('vendor_deleted', $attribute, $oldFields, null);
        }

        return to_route('catalog.vendors.index')->with('success', 'Vendor deleted successfully.');
    }

    /**
     * Options of the vendor form (vendors/vendor-form.tsx): the ERP code lists, currencies,
     * countries (the ones vendors use + common ones) and the locale ids of the two name fields.
     *
     * @return array<string, mixed>
     */
    private function formOptions(?Vendor $vendor = null): array
    {
        $countries = Vendor::query()->whereNotNull('invoice_country')->distinct()->pluck('invoice_country')
            ->map(fn ($country) => trim((string) $country))
            ->merge(Vendor::COMMON_COUNTRIES)
            ->filter()
            ->unique()
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values();

        $nameLocaleId = $this->nameLocaleId();
        $englishLocaleId = Locale::idForCode('en');

        return [
            'currencies' => Currency::orderBy('code')->get(['id', 'code', 'name']),
            'countries' => $countries,
            'vendorTypes' => array_keys(Vendor::VENDOR_TYPES),
            // "งานตั้งค่าข้อมูลด้านเวนเดอร์" masters (VendorLookupController): the active codes, plus
            // the vendor's own one even if it has been deactivated since
            'businessTypes' => VendorBusinessType::ordered()
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('code', $vendor?->business_type_code))
                ->get(['code', 'name']),
            'paymentCodes' => VendorPaymentType::ordered()
                ->where(fn ($q) => $q->where('is_active', true)->orWhere('code', $vendor?->payment_code))
                ->get(['code', 'name']),
            'nameLocales' => [
                'name' => $nameLocaleId,
                'english' => $englishLocaleId !== $nameLocaleId ? $englishLocaleId : null,
            ],
        ];
    }

    /**
     * "ชื่อเวนเดอร์" is the Thai name (ERP VendName — VendorRowImporter writes it to the th row
     * too); the app's default locale only when there is no Thai locale.
     */
    private function nameLocaleId(): ?int
    {
        return Locale::idForCode('th') ?? Locale::idForCode(config('app.locale'));
    }

    /**
     * ตรวจ translations ก่อน (ต้องมีอย่างน้อยหนึ่งภาษาไม่ว่างเปล่า) แล้วค่อย
     * resolve เป็น `name` เดี่ยวๆ ทีหลังตอนสร้าง/บันทึกจริง (ดู store()/update())
     * — ต้องทำแบบนี้เพราะฟอร์มไม่ได้ส่ง `name`/`name_en` แยกกันสองช่องมาตรงๆ
     * อีกต่อไป (ส่งเป็น translations array แทน)
     *
     * @return array<string, mixed>
     */
    private function validatePayload(Request $request, ?Vendor $vendor = null): array
    {
        $nameLocaleId = $this->nameLocaleId();

        $validated = $request->validate([
            'code' => [
                'required',
                'string',
                'max:50',
                Rule::unique('vendors', 'code')->ignore($vendor?->id),
            ],
            'vendor_type' => ['required', Rule::in(array_keys(Vendor::VENDOR_TYPES))],
            'translations' => ['required', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
            ...($nameLocaleId !== null ? ["translations.{$nameLocaleId}" => ['required', 'string', 'max:255']] : []),
            'short_name' => ['nullable', 'string', 'max:255'],
            'business_type_code' => ['required', Rule::exists('vendor_business_types', 'code')],
            'remark' => ['nullable', 'string', 'max:2000'],
            'ship_remark' => ['nullable', 'string', 'max:2000'],
            'invoice_name' => ['required', 'string', 'max:255'],
            'tax_invoice_address_1' => ['nullable', 'string', 'max:255'],
            'tax_invoice_address_2' => ['nullable', 'string', 'max:255'],
            'invoice_sub_district' => ['nullable', 'string', 'max:255'],
            'invoice_district' => ['nullable', 'string', 'max:255'],
            'invoice_province' => ['nullable', 'string', 'max:255'],
            'invoice_zipcode' => ['nullable', 'string', 'max:20'],
            'invoice_country' => ['nullable', 'string', 'max:255'],
            'tax_id' => ['nullable', 'string', 'max:50'],
            'branch' => ['nullable', 'string', 'max:255'],
            'payment_code' => ['required', Rule::exists('vendor_payment_types', 'code')],
            'credit_term_days' => ['required', 'integer', 'min:0', 'max:3650'],
            'credit_limit' => ['required', 'numeric', 'min:0', 'max:9999999999999'],
            'currency_id' => ['required', 'integer', Rule::exists('currencies', 'id')],
            'line_discount_rate' => ['nullable', 'string', 'max:50'],
            'doc_discount_rate' => ['nullable', 'string', 'max:50'],
            'payment_terms' => ['nullable', 'string', 'max:255'],
            'contact_name' => ['nullable', 'string', 'max:255'],
            'contact_position' => ['nullable', 'string', 'max:255'],
            'contact_phone' => ['nullable', 'string', 'max:50'],
            'contact_fax' => ['nullable', 'string', 'max:50'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'is_active' => ['boolean'],
        ], [], [
            "translations.{$nameLocaleId}" => __('validation.attributes.name'),
        ]);

        Validator::make(
            ['translations' => $this->resolveName($validated['translations'])],
            ['translations' => ['required', 'string', 'max:255']],
        )->validate();

        $validated['is_active'] = $request->boolean('is_active', true);

        // derived the same way VendorRowImporter does, so the list page / export / older screens
        // that read these columns keep working
        $validated['vendor_group'] = Vendor::VENDOR_TYPES[$validated['vendor_type']];
        $validated['default_price_term'] = $validated['payment_code'];
        $validated['tax_invoice_address_3'] = trim(($validated['invoice_sub_district'] ?? '').' '.($validated['invoice_district'] ?? '')) ?: null;
        $validated['tax_invoice_address_4'] = trim(($validated['invoice_province'] ?? '').' '.($validated['invoice_zipcode'] ?? '')) ?: null;
        $validated['contact_country'] = $validated['invoice_country'] ?? null;

        return $validated;
    }

    /**
     * คัดลอกมาจาก BaseUnitController::resolveName() — ทำให้คอลัมน์ `name`
     * ตรงกับคำแปลของ locale เริ่มต้นของแอปเสมอ
     */
    private function resolveName(array $translations): ?string
    {
        $defaultLocaleId = $this->nameLocaleId();

        if ($defaultLocaleId !== null && ! empty(trim((string) ($translations[$defaultLocaleId] ?? '')))) {
            return trim($translations[$defaultLocaleId]);
        }

        $firstNonEmpty = collect($translations)->first(fn ($label) => is_string($label) && trim($label) !== '');

        return $firstNonEmpty !== null ? trim($firstNonEmpty) : null;
    }

    /**
     * คัดลอกมาจาก BaseUnitController::autoTranslate() — ยึดตามแฟล็ก
     * "AI translate" ของ attribute แม่ (vendor) เหมือนกับ master อื่นๆ ที่มี
     * คำแปลหลายภาษา
     */
    private function autoTranslate(Vendor $vendor, array $translations): void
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
            VendorTranslation::class,
            'vendor_id',
            $vendor->id,
            $sourceLocaleId,
            $sourceLabel,
            'vendors',
            $vendor->code,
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
    private function syncTranslations(Vendor $vendor, array $translations): void
    {
        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';

            if ($label === '') {
                VendorTranslation::where('vendor_id', $vendor->id)
                    ->where('locale_id', $localeId)
                    ->delete();

                continue;
            }

            VendorTranslation::updateOrCreate(
                ['vendor_id' => $vendor->id, 'locale_id' => $localeId],
                ['label' => $label]
            );
        }
    }

    /**
     * The `vendor` attribute this master mirrors into — see
     * BusinessTypeController::auditAttribute()'s docblock for why events are
     * logged onto it instead of Vendor (which has no History tab).
     */
    private function auditAttribute(): ?Attribute
    {
        return Attribute::where('code', self::MIRROR_ATTRIBUTE)->first();
    }

    /**
     * Same shape as BrandController::auditFields() — prefixed vendor#{id}.*
     * snapshot covering every column on the edit form, translations included.
     */
    private function auditFields(Vendor $vendor): array
    {
        $prefix = "vendor#{$vendor->id}";

        $fields = collect($vendor->only(['name', ...self::FORM_FIELDS, 'is_active']))
            ->mapWithKeys(fn ($value, $key) => ["{$prefix}.{$key}" => $value])
            ->all();

        $fields["{$prefix}.translations"] = $vendor->translations
            ->mapWithKeys(fn (VendorTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();

        return $fields;
    }
}
