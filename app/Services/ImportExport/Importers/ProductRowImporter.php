<?php

namespace App\Services\ImportExport\Importers;

use App\Jobs\AutoTranslateProductValueJob;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeOption;
use App\Models\FamilyAttribute;
use App\Models\ImportConfig;
use App\Models\JobTracker;
use App\Models\Locale;
use App\Models\Product;
use App\Models\ProductValue;
use App\Models\User;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\Catalog\EffectiveFamilyAttributeResolver;
use App\Services\Catalog\ProductCategoryLinker;
use App\Services\ImportExport\RowImportException;

class ProductRowImporter implements RowImporterInterface
{
    // ไม่มี 'family_code' ในนี้ตั้งใจ — ไม่ตั้ง family_id จาก import อีกต่อไป
    // (ดู docblock ของ importRow() ตรง Product::updateOrCreate())
    public const FIXED_COLUMNS = ['sku', 'type', 'enabled', 'status'];

    // attribute ระบบที่ importRow() ใช้ผูกสินค้าเข้าต้นไม้หมวดหมู่ (ดู
    // ProductCategoryLinker::linkFromCodes()) — ไม่เคยอยู่ใน family ไหน เลยต้อง
    // เสนอเป็นคอลัมน์เองเสมอ ไม่งั้นพอ import แบบจำกัดตามตระกูล คอลัมน์ที่
    // ทำให้สินค้าได้ตระกูลนั้นจริงๆ กลับหายไปจากไฟล์ตัวอย่าง
    public const CATEGORY_COLUMNS = ['pcatname', 'psubcatname', 'productgroupname'];

    private ?array $allowedAttributeCodesCache = null;

    private ?array $editableAttributeCodesCache = null;

    /** importRow() calls so far on this instance — one per file row, in file order. */
    private int $rowsSeen = 0;

    /** @var array<string, int> sku => file row number where it first appeared */
    private array $firstRowBySku = [];

    /** @var array<string, true>|null importableAttributeCodes(), flipped — read once per import, not per row */
    private ?array $importableCodesCache = null;

    /** @var array<string, Attribute|null> attribute by code (null = no such attribute) — read once per import */
    private array $attributesByCode = [];

    /** @var array<string, int|null> "family ids|attribute id" => primaryGroupIdFor() — read once per import */
    private array $primaryGroupIds = [];

    /** @var array<int, array<string, string>> attribute id => [lowercased code / label => option code] */
    private array $optionCodes = [];

    /** user_id of this import's JobTracker (false = not read yet) */
    private int|false|null $trackerUserId = false;

    /** null = not resolved yet; false = no family scoping; array = the family's importable codes, in family order. */
    private array|false|null $familyAttributeCodesCache = null;

    /**
     * $user, when given, restricts columns()/importRow() to attributes this
     * user's role can *edit* (per AttributeAccessPolicy — both the
     * attribute itself and its Attribute Group, in every family it belongs
     * to) — null (the default) keeps every existing caller that doesn't
     * pass one unfiltered, matching the prior behavior.
     *
     * $jobTrackerId, when given, is the running import's own JobTracker row
     * — every AI-translate dispatch increments its total_translations_queued
     * counter, so the job status page can show live progress instead of
     * those translations running with no visibility at all.
     *
     * $familyCode is a single Attribute Family code, or a comma-separated
     * list of several (see familyAttributeCodes()) — the wizard resolves
     * these from the Category/Subcategory/Product Group the user picks,
     * since one Product Group can bind more than one family.
     */
    public function __construct(
        private readonly ?User $user = null,
        private readonly ?int $jobTrackerId = null,
        private readonly ?string $familyCode = null,
    ) {}

    /**
     * When the import is scoped to one or more Attribute Families (the
     * wizard's category picker can resolve several families for one Product
     * Group — see ImportConfigController::categoryAttributeFamilies()),
     * the union of those families' attributes this importer can actually
     * handle (see importableAttributeCodes()), in the order the families
     * lay them out (listed family order, then family_attributes.sort_order —
     * same order the product edit page shows them in). Returns null when no
     * family was chosen, meaning "don't narrow the column set at all".
     * $familyCode holds a single code or a comma-separated list.
     *
     * @return array<int, string>|null
     */
    private function familyAttributeCodes(): ?array
    {
        if ($this->familyAttributeCodesCache === null) {
            $codes = array_values(array_filter(array_map('trim', explode(',', (string) $this->familyCode))));
            if ($codes === []) {
                $this->familyAttributeCodesCache = false;
            } else {
                $familyIds = AttributeFamily::whereIn('code', $codes)->pluck('id', 'code');
                $attributeCodes = [];
                foreach ($codes as $code) {
                    if (! $familyIds->has($code)) {
                        continue;
                    }
                    array_push($attributeCodes, ...FamilyAttribute::where('family_id', $familyIds[$code])
                        ->join('attributes', 'attributes.id', '=', 'family_attributes.attribute_id')
                        ->orderBy('family_attributes.sort_order')
                        ->orderBy('family_attributes.id')
                        ->pluck('attributes.code')
                        ->all());
                }
                $importable = array_flip(self::importableAttributeCodes());
                $this->familyAttributeCodesCache = array_values(array_filter(
                    array_unique($attributeCodes),
                    fn (string $code) => isset($importable[$code])
                ));
            }
        }

        return $this->familyAttributeCodesCache === false ? null : $this->familyAttributeCodesCache;
    }

    /**
     * Every non-locale/non-channel attribute — what the product *exporter*
     * writes (it reads the global locale_id=null scope only). Not the
     * importer's own column list anymore: see importableAttributeCodes().
     */
    public static function baseAttributeCodes(): array
    {
        return Attribute::where('is_locale_based', false)
            ->where('is_channel_based', false)
            ->orderBy('code')
            ->pluck('code')
            ->all();
    }

    /**
     * Every attribute this importer can write: all but channel-based ones.
     * Locale-based values (which is nearly every attribute here) land in the
     * global scope (locale_id = null) — the product edit page and every read
     * path fall back to that scope for any locale with no value of its own,
     * and "AI translate" fans it out to the other locales. Only listing
     * non-locale attributes (the old v1 rule) left the sample/review step
     * with just sku/type/enabled even though importRow() always accepted
     * these columns anyway.
     */
    public static function importableAttributeCodes(): array
    {
        return Attribute::where('is_channel_based', false)
            ->orderBy('code')
            ->pluck('code')
            ->all();
    }

    public function columns(): array
    {
        return array_merge(self::FIXED_COLUMNS, $this->allowedAttributeCodes());
    }

    /**
     * Importable attributes this import's user may edit — the permission
     * gate importRow() enforces, independent of any family narrowing (a
     * file can carry attributes outside the chosen families, e.g. a product
     * group's own family, and those still import).
     */
    /**
     * A select / multiselect cell as it is stored: option codes — each part may be the option's code
     * or its name (any language). A multiselect cell lists them "code1;code2" (Shopee's way) or as
     * the JSON array PIM itself exports ["code1","code2"]; it is stored as that JSON array. A part
     * matching no option is kept as written and listed in $unknown.
     *
     * @param  list<string>  $unknown
     */
    private function optionValue(Attribute $attribute, string $value, array &$unknown): string
    {
        if (! isset($this->optionCodes[$attribute->id])) {
            $map = [];
            $options = AttributeOption::where('attribute_id', $attribute->id)->with('translations')->get();
            foreach ($options as $option) {
                foreach ([$option->getRawOriginal('admin_label'), ...$option->translations->pluck('label')->all()] as $label) {
                    if (trim((string) $label) !== '') {
                        $map[mb_strtolower(trim((string) $label))] ??= $option->code;
                    }
                }
            }
            foreach ($options as $option) {
                $map[mb_strtolower($option->code)] = $option->code; // a code wins over a name
            }
            $this->optionCodes[$attribute->id] = $map;
        }
        $map = $this->optionCodes[$attribute->id];
        $resolve = function (string $part) use ($map, $attribute, &$unknown): string {
            $code = $map[mb_strtolower($part)] ?? null;
            if ($code === null && $map !== []) {
                $unknown[] = "{$attribute->code} \"{$part}\"";
            }

            return $code ?? $part;
        };

        $value = trim($value);
        if ($attribute->type === 'select') {
            return $value === '' ? '' : $resolve($value);
        }

        $decoded = str_starts_with($value, '[') ? json_decode($value, true) : null;
        $parts = is_array($decoded) ? array_map(fn ($v) => trim((string) $v), $decoded) : array_map('trim', explode(';', $value));
        $codes = array_values(array_unique(array_map($resolve, array_filter($parts, fn ($p) => $p !== ''))));

        return $codes === [] ? '' : json_encode($codes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function editableAttributeCodes(): array
    {
        return $this->editableAttributeCodesCache ??= app(AttributeAccessPolicy::class)
            ->filterAttributeCodes($this->user, self::importableAttributeCodes(), 'edit');
    }

    /**
     * The column set offered for this import (sample file, review step,
     * header-label mapping): the category columns first, then either every
     * editable attribute or — when scoped to families — just theirs.
     */
    private function allowedAttributeCodes(): array
    {
        if ($this->allowedAttributeCodesCache === null) {
            $editable = $this->editableAttributeCodes();

            $familyCodes = $this->familyAttributeCodes();
            $codes = $familyCodes !== null
                ? array_values(array_intersect($familyCodes, $editable))
                : $editable;

            $categoryCodes = array_values(array_intersect(self::CATEGORY_COLUMNS, $editable));

            $this->allowedAttributeCodesCache = array_values(array_unique(array_merge($categoryCodes, $codes)));
        }

        return $this->allowedAttributeCodesCache;
    }

    /**
     * The locale an imported value is treated as being written in, for AI
     * translation purposes — resolved from the import config's own
     * `source_locale` (an explicit admin choice, defaulting to Thai) rather
     * than config('app.locale') (which is 'en' here, just Laravel's
     * untouched framework default and unrelated to what language the
     * imported text is actually in).
     */
    private function sourceLocaleId(ImportConfig $config): ?int
    {
        return Locale::idForCode($config->source_locale) ?? Locale::idForCode('th');
    }

    /**
     * FIXED_COLUMNS use the same static lang/{locale}/import.php labels as
     * the other importers; the dynamic attribute columns use that
     * attribute's own translated label (same source Category/Attribute
     * pages already show), falling back to its raw `name` column, then to
     * the code itself, if no translation exists for the active locale.
     */
    public function columnLabels(): array
    {
        $labels = [];
        foreach (self::FIXED_COLUMNS as $column) {
            $label = __("import.columns.{$column}");
            $labels[$column] = $label === "import.columns.{$column}" ? $column : $label;
        }

        $attributeCodes = $this->allowedAttributeCodes();
        $attributesByCode = Attribute::whereIn('code', $attributeCodes)
            ->with('translations')
            ->get()
            ->keyBy('code');

        $localeId = Locale::idForCode(app()->getLocale());

        foreach ($attributeCodes as $code) {
            $attribute = $attributesByCode->get($code);
            if (! $attribute) {
                $labels[$code] = $code;

                continue;
            }

            $translation = $localeId ? $attribute->translations->firstWhere('locale_id', $localeId) : null;
            $labels[$code] = ($translation && trim((string) $translation->label) !== '')
                ? $translation->label
                : ($attribute->name ?: $code);
        }

        return $labels;
    }

    public function requiredColumns(): array
    {
        $required = ['sku'];

        // With a family chosen in the wizard, surface that family's required
        // attributes too (limited to ones this import can actually write —
        // see allowedAttributeCodes()) so the review step lists every column
        // the file must carry a value for, not just the SKU.
        $familyCodes = $this->familyAttributeCodes();
        if ($familyCodes !== null) {
            $allowed = $this->allowedAttributeCodes();
            $requiredFamilyCodes = Attribute::whereIn('code', array_intersect($familyCodes, $allowed))
                ->where('is_required', true)
                ->pluck('code')
                ->all();
            $required = array_values(array_merge($required, $requiredFamilyCodes));
        }

        return $required;
    }

    /** A continued import run (ProcessImportJob::$sliceSeconds) starts after this file row, not at row 2. */
    public function continueAfterRow(int $rowNumber): void
    {
        $this->rowsSeen = max(0, $rowNumber - 1);
    }

    private function trackerUserId(): ?int
    {
        if ($this->trackerUserId === false) {
            $this->trackerUserId = $this->jobTrackerId ? JobTracker::whereKey($this->jobTrackerId)->value('user_id') : null;
        }

        return $this->trackerUserId;
    }

    public function importRow(array $row, ImportConfig $config): array
    {
        // ProcessImportJob เรียก importRow() ครั้งละแถวตามลำดับไฟล์บน instance
        // เดียวกันตลอดงาน — นับเองตรงนี้ได้ว่านี่คือแถวที่เท่าไหร่ของไฟล์
        // (แถว 1 = header เหมือนเลขแถวใน error/warning log ของงาน)
        $this->rowsSeen++;
        $rowNumber = $this->rowsSeen + 1;

        $sku = trim((string) ($row['sku'] ?? ''));
        if ($sku === '') {
            throw new RowImportException('sku is required');
        }

        if ($config->action === 'delete') {
            $product = Product::where('sku', $sku)->first();
            if (! $product) {
                throw new RowImportException("Product with sku '{$sku}' not found");
            }
            ProductValue::where('product_id', $product->id)->delete();
            $product->delete();

            return [];
        }

        $type = strtolower(trim((string) ($row['type'] ?? 'simple')));
        if (! in_array($type, ['simple', 'configurable'], true)) {
            throw new RowImportException("type must be 'simple' or 'configurable'");
        }

        $enabledRaw = strtolower(trim((string) ($row['enabled'] ?? '1')));
        $enabled = in_array($enabledRaw, ['1', 'true', 'yes'], true);

        // สถานะสินค้า (products.status) — ไม่บังคับ: ช่องว่าง/ไม่มีคอลัมน์ =
        // ไม่แตะค่าเดิมของสินค้าที่มีอยู่แล้ว ส่วนสินค้าใหม่ได้ 'new' ตาม
        // default ของคอลัมน์ (ดู Product::$attributes)
        $statusRaw = strtolower(trim((string) ($row['status'] ?? '')));
        if ($statusRaw !== '' && ! in_array($statusRaw, Product::STATUSES, true)) {
            throw new RowImportException('status must be one of: '.implode(', ', Product::STATUSES));
        }

        // SKU เดียวกันซ้ำในไฟล์เดียวกัน — ยัง import ตามปกติ (แถวหลังทับแถว
        // ก่อนเหมือนเดิม) แต่แจ้ง warning ให้รู้ตัว ไม่งั้นค่าของแถวแรกหายเงียบๆ
        $earlierRow = $this->firstRowBySku[$sku] ?? null;
        $this->firstRowBySku[$sku] ??= $rowNumber;

        // ไม่ตั้ง family_id จาก import อีกต่อไป (ตัดตามที่ user ขอ) — ให้ตรงกับหน้า
        // Create/Edit ที่ไม่มี family picker ให้เลือกตรงๆ มาตั้งแต่ตัด family_id/
        // category_id ออกจากฟอร์มไปแล้ว ตระกูลแอตทริบิวต์ที่ "มีผลจริง" คำนวณจาก
        // pcatname/psubcatname/productgroupname ด้านล่าง (ผ่าน ProductCategoryLinker
        // ผูกเข้าต้นไม้ categories) แทน — ดู ProductController::effectiveFamilyIds()
        // ซึ่งไม่ fallback ไปที่ family_id เดิมอีกต่อไปแล้วเช่นกัน ตั้งค่านี้ตรงๆ
        // ที่นี่จะโดนเพิกเฉยเงียบๆ ถ้าหมวดหมู่ที่ผูกไว้ยังไม่มีตระกูลผูกอยู่ ทำให้
        // สินค้าที่ import มาไม่เห็น attribute field ไหนเลยในหน้า Edit อย่างงงๆ
        // กติกาเดียวกับหน้าแก้ไข (ดู Product::canChangeStatus()/canPublishWithStatus()) — ออกจาก New
        // ไปแล้วย้อนกลับไม่ได้ และเผยแพร่ได้เฉพาะสถานะ Active (สถานะอื่น = ไม่เผยแพร่เสมอ)
        $existingStatus = Product::where('sku', $sku)->value('status');
        if ($statusRaw !== '' && ! Product::canChangeStatus($existingStatus, $statusRaw)) {
            throw new RowImportException("status cannot be changed back to 'new' (current status: '{$existingStatus}')");
        }
        $finalStatus = $statusRaw !== '' ? $statusRaw : ($existingStatus ?? Product::STATUS_NEW);

        $product = Product::updateOrCreate(
            ['sku' => $sku],
            [
                'type' => $type,
                'enabled' => $enabled && Product::canPublishWithStatus($finalStatus),
                ...($statusRaw !== '' ? ['status' => $statusRaw] : []),
            ]
        );

        // ต้องผูกหมวดหมู่ "ก่อน" คำนวณ effectiveFamilyIds() ด้านล่าง — ตระกูลที่
        // มีผลจริงมาจาก product_category → category_attribute_family ล้วนๆ ถ้า
        // ผูกทีหลัง (แบบเดิม) SKU ใหม่ที่ import รอบแรกจะยังไม่มีหมวดหมู่ตอนหา
        // group เลยได้ attribute_group_id = NULL ทุกแถว ไม่โผล่ใน panel ของ group
        // ไหนในหน้า Edit เลย ต้อง import ซ้ำอีกรอบถึงจะเข้า group ถูก (และทิ้งแถว
        // NULL ค้างไว้เป็นแถวซ้ำ)
        // product_category คือที่เก็บหมวดที่เดียว และสินค้าอยู่ได้สายเดียว (DB cleanup Phase 3b) — คอลัมน์
        // pcatname/psubcatname/productgroupname ใช้เลือกหมวด: หมวดลึกสุดที่ระบุชนะ แทนที่หมวดเดิมทั้งหมด (เดิม
        // เพิ่มอย่างเดียว ไม่เคยถอดหมวดเก่า สินค้าเลยค้างหลายหมวด) code ทั้ง 4 ตัวคำนวณตามหมวด ไม่ได้เขียนจาก
        // ไฟล์ตรงๆ (ดู loop ด้านล่าง) ไม่ระบุหมวดเลย = ไม่แตะหมวดเดิม
        // code ที่ไม่มีหมวดจริง (พิมพ์ผิด) ถูกข้าม ใช้ระดับลึกสุดที่หาเจอแทน + เตือน
        $unmatchedCategoryCodes = [];
        $categoryError = null;
        $chosenCategoryCodes = array_intersect_key($row, array_flip(self::CATEGORY_COLUMNS));
        if (array_filter($chosenCategoryCodes, fn ($code) => is_string($code) && trim($code) !== '')) {
            try {
                $categoryId = ProductCategoryLinker::categoryIdFromCodes($chosenCategoryCodes, $unmatchedCategoryCodes);
                if ($categoryId !== null) {
                    $categoriesBefore = $product->categories()->pluck('categories.id')->all();
                    $categoriesAfter = ProductCategoryLinker::assignCategory($product, $categoryId);
                    ProductCategoryLinker::recordChange(
                        $product,
                        $categoriesBefore,
                        $categoriesAfter,
                        ProductCategoryLinker::SOURCE_IMPORT,
                        array_filter(['job_id' => $this->jobTrackerId, 'config' => $config->code ?? null]),
                        $this->trackerUserId(),
                    );
                }
            } catch (\DomainException $e) {
                $categoryError = $e->getMessage();
            }
        }

        $unknownColumns = [];
        $restrictedColumns = [];
        $duplicateUniqueValues = [];
        $unknownOptions = [];
        // ตั้งแต่ 1 attribute อยู่ได้หลาย attribute_group_id พร้อมกัน (ดู
        // migration 2026_09_23_000001_add_attribute_group_id_to_product_values_table)
        // updateOrCreate() ด้านล่างต้องระบุ attribute_group_id ที่แน่นอนด้วย ไม่งั้น
        // ถ้า attribute นั้นมีมากกว่า 1 แถวอยู่แล้ว (คนละ group) จะไปจับคู่แถวไหน
        // มาอัปเดตก็ได้แบบสุ่ม (nondeterministic write, ไม่ใช่แค่อ่านค่าเก่าผิด) —
        // import ยังไม่รองรับคอลัมน์แยกตาม group (v1) เลยเลือก "ตำแหน่งหลัก" แบบ
        // เดียวกับทุกจุดที่ยังไม่ group-aware (ดู primaryGroupIdFor())
        $familyAttributeResolver = app(EffectiveFamilyAttributeResolver::class);
        $effectiveFamilyIds = $familyAttributeResolver->effectiveFamilyIds($product);
        // The permission check below covers every attribute this importer
        // lists (see importableAttributeCodes()) — checked against the
        // permission-only set, never the family-narrowed column set, so a
        // column outside the wizard's chosen families isn't wrongly blamed
        // as "no edit access". Channel-based attributes aren't listed and
        // keep landing in the global scope as before.
        $importableAttributeCodes = $this->importableCodesCache ??= array_flip(self::importableAttributeCodes());
        $editableAttributeCodes = array_flip($this->editableAttributeCodes());
        // a product this row just created has no values yet (the category codes written above are
        // skipped below) — its values go in with one insert instead of a select + insert each
        $newValues = [];
        $isNewProduct = $product->wasRecentlyCreated;

        foreach ($row as $key => $value) {
            if (in_array($key, self::FIXED_COLUMNS, true) || $value === null || $value === '') {
                continue;
            }
            // code หมวดคำนวณจากหมวดที่ผูก (ด้านบน) — ไม่เขียนค่าจากไฟล์ทับ
            if (in_array($key, self::CATEGORY_COLUMNS, true) || $key === 'pcatid') {
                continue;
            }

            if (! array_key_exists($key, $this->attributesByCode)) {
                $this->attributesByCode[$key] = Attribute::where('code', $key)->first();
            }
            $attribute = $this->attributesByCode[$key];
            if (! $attribute) {
                $unknownColumns[] = $key;

                continue;
            }

            // Present in the file but outside what this import's user is
            // allowed to edit (see AttributeAccessPolicy) — skipped exactly
            // like an unknown column, just with a distinct warning so it
            // doesn't read as a typo.
            if ($this->user && isset($importableAttributeCodes[$key]) && ! isset($editableAttributeCodes[$key])) {
                $restrictedColumns[] = $key;

                continue;
            }

            // ตัวเลือก: รับทั้งรหัสและชื่อตัวเลือก (เก็บเป็นรหัส) — เลือกได้หลายค่าเขียนแบบ
            // "ตัวเลือก1;ตัวเลือก2" เหมือนไฟล์ของ Shopee (เก็บเป็น JSON array แบบที่หน้าแก้ไขเก็บ)
            if (in_array($attribute->type, ['select', 'multiselect'], true)) {
                $value = $this->optionValue($attribute, (string) $value, $unknownOptions);
                if ($value === '') {
                    continue;
                }
            }

            // is_unique (pid, barcode_*) ต้องไม่ซ้ำกับสินค้าอื่น — เช็ค scope
            // เดียวกับที่ ProductController::update() เช็คตอนกด Save (channel/
            // locale เดียวกัน ไม่กรองด้วย group) ไม่งั้น import ใส่ barcode ซ้ำได้
            // เงียบๆ แล้วสินค้าทั้งคู่จะกด Save ในหน้าแก้ไขไม่ผ่านทีหลัง ข้ามแค่
            // ช่องนี้ ช่องอื่นของแถวยัง import ตามปกติ
            if ($attribute->is_unique) {
                $takenBySku = ProductValue::where('product_values.attribute_id', $attribute->id)
                    ->whereNull('product_values.channel_id')
                    ->where('product_values.locale_id', $attribute->is_locale_based && ! $attribute->is_unique ? $this->sourceLocaleId($config) : null)
                    ->where('product_values.value', (string) $value)
                    ->where('product_values.product_id', '!=', $product->id)
                    ->join('products', 'products.id', '=', 'product_values.product_id')
                    ->value('products.sku');

                if ($takenBySku !== null) {
                    $duplicateUniqueValues[] = "{$key} \"{$value}\" (SKU {$takenBySku})";

                    continue;
                }
            }

            $groupKey = implode(',', $effectiveFamilyIds).'|'.$attribute->id;
            $groupId = array_key_exists($groupKey, $this->primaryGroupIds)
                ? $this->primaryGroupIds[$groupKey]
                : ($this->primaryGroupIds[$groupKey] = $familyAttributeResolver->primaryGroupIdFor($attribute->id, $effectiveFamilyIds));

            // locale-based values land in the import's source locale (Thai by default) — every
            // locale-based row carries a locale_id (DB cleanup Phase 2b, LocaleFallback); only
            // non-locale and unique (code-like: pid, barcode_*) attributes use the locale-less row
            $scope = ['product_id' => $product->id, 'attribute_id' => $attribute->id, 'attribute_group_id' => $groupId, 'channel_id' => null, 'locale_id' => $attribute->is_locale_based && ! $attribute->is_unique ? $this->sourceLocaleId($config) : null];
            if ($isNewProduct) {
                $newValues[] = $scope + ['value' => (string) $value];
            } else {
                ProductValue::updateOrCreate($scope, ['value' => (string) $value]);
            }

            // With "AI translate" on, fan that value out to every other
            // enabled locale that doesn't already have one of its own, same
            // as ticking "AI translate" on an Attribute/Category label does.
            if ($config->ai_translate && $attribute->is_locale_based) {
                $sourceLocaleId = $this->sourceLocaleId($config);
                if ($sourceLocaleId !== null) {
                    // after the row's transaction (ProcessImportJob) commits — the job reads this value
                    AutoTranslateProductValueJob::dispatch($product->id, $attribute->id, $sourceLocaleId, (string) $value, $this->jobTrackerId)->afterCommit();

                    if ($this->jobTrackerId) {
                        JobTracker::where('id', $this->jobTrackerId)->increment('total_translations_queued');
                    }
                }
            }
        }

        if ($newValues !== []) {
            ProductValue::insert($newValues);
        }

        $product->applySmartDefaults();

        $warnings = [];

        if (! empty($unmatchedCategoryCodes)) {
            $warnings[] = 'Category code(s) not found, product not linked to them: '.implode(', ', $unmatchedCategoryCodes);
        }

        if ($categoryError !== null) {
            $warnings[] = 'Category not changed: '.$categoryError;
        }

        if (empty($effectiveFamilyIds)) {
            $warnings[] = "No Attribute Family resolved for this product (none of its categories is bound to one) — values were saved without an attribute group and won't show in the product edit page's group panels. Check pcatname/psubcatname/productgroupname.";
        }

        if (! empty($unknownColumns)) {
            $warnings[] = 'Column(s) ignored, no matching attribute found: '.implode(', ', $unknownColumns);
        }

        if (! empty($restrictedColumns)) {
            $warnings[] = "Column(s) skipped, your role doesn't have edit access to: ".implode(', ', $restrictedColumns);
        }

        if (! empty($unknownOptions)) {
            $warnings[] = 'Option(s) not found, saved as written: '.implode(', ', array_unique($unknownOptions));
        }

        if (! empty($duplicateUniqueValues)) {
            $warnings[] = 'Value(s) must be unique but are already used by another product, not imported: '.implode(', ', $duplicateUniqueValues);
        }

        if ($earlierRow !== null) {
            $warnings[] = "SKU {$sku} already appeared earlier in this file (row {$earlierRow}) — this row's values overwrite that row's.";
        }

        return $warnings;
    }
}
