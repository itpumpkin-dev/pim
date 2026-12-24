<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Concerns\HasVersionHistory;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\AttributeFamilyTranslation;
use App\Models\AttributeGroup;
use App\Models\AuditLog;
use App\Models\Category;
use App\Models\FamilyAttribute;
use App\Models\Locale;
use App\Services\Catalog\AttributeFamilyBulkGenerator;
use App\Services\Catalog\DefaultAttributeFamilyAssigner;
use App\Services\Catalog\WooCommerceAttributeFamilyGenerator;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\GridManager;
use App\Services\ImportExport\BasicImportFamily;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AttributeFamilyController extends Controller
{
    use HasVersionHistory;

    /**
     * attribute ที่ไม่ควรถูกผูกเข้า group ไหนเลย — mirror ของ
     * ProductController::MASTER_CATEGORY_ATTRIBUTE_CODES/
     * PRODUCT_TYPE_ATTRIBUTE_CODE บวก producttype/price/qty (attribute
     * ควบคุมแกน variant ของสินค้า configurable) แก้คนละที่กันเพราะสอง
     * controller ไม่ได้ share constant กัน แต่ต้องอัปเดตพร้อมกันถ้ารายชื่อ
     * เปลี่ยน — ProductController มีแผงของตัวเองสำหรับ attribute พวกนี้แยกจาก
     * groupsData อยู่แล้ว (Master Categories panel / Product Type field /
     * variant price-qty) การให้ผูกเข้า family_attributes group เพิ่มอีกที
     * จะทำให้เห็นฟิลด์เดียวกันซ้ำสองที่ในหน้าแก้ไขสินค้า และ (ตั้งแต่
     * product_values มี attribute_group_id — migration
     * 2026_09_23_000001_add_attribute_group_id_to_product_values_table)
     * ทำให้ดีไซน์ "attribute พวกนี้ไม่มี group เสมอ = NULL sentinel" ที่โค้ด
     * หลายจุดพึ่งพาอยู่ (buildProductFormProps(), attributeValues() ฯลฯ)
     * ผิดไปด้วย
     */
    private const SYSTEM_ATTRIBUTE_CODES = ['pcatname', 'psubcatname', 'productgroupname', 'producttype', 'price', 'qty'];

    /**
     * WooCommerceAttributeFamilyGenerator finds its family by this fixed code —
     * renaming it would make the next sync create a second, duplicate family.
     */
    private const LOCKED_CODES = [WooCommerceAttributeFamilyGenerator::FAMILY_CODE];

    public function index(Request $request): Response
    {
        $grid = new GridManager('attribute_family_grid');

        // `name` เป็นคอลัมน์ fallback ที่ไม่ผูกกับภาษาไหนเป็นพิเศษ (ดู
        // accessor AttributeFamily::name()) — สิ่งที่ grid โชว์จริงๆ คือ
        // label ที่แปลแล้วของแต่ละ family ซึ่งอยู่ในตาราง translations
        // แยกต่างหาก ฟีเจอร์ search/filter ทั่วไปของ GridManager รู้แค่
        // วิธี LIKE-match กับคอลัมน์จริงเท่านั้น เลยต้องมาจัดการ match ด้วย
        // name ตรงนี้แทน โดยเอา block `filters.global` ใน
        // attribute_family_grid.yml ออกไปทั้งหมด (เพราะ GridManager จะเอา
        // search clause ของตัวเองมา AND กับสิ่งที่ closure นี้เพิ่มเข้าไป
        // ถ้ามี clause แคบๆ ที่ built-in ไว้แบบ `code` เท่านั้น มันจะกลืน
        // และทำลาย clause ที่กว้างกว่าด้านล่างนี้ไปเงียบๆ) แล้วก็ตัด
        // `name` ออกจาก input ของ per-column filters ก่อนที่ GridManager
        // จะเห็นมัน จากนั้นค่อยจัดการทั้งคู่ด้านล่างนี้กับทั้งคอลัมน์
        // fallback และตาราง translations
        $search = $request->input('search');
        // cast เป็น (array) — ดูคอมเมนต์ใน GridManager::getData() ประกอบ:
        // ถ้า query param `?filters=` ว่างเปล่า มันจะมาถึงตรงนี้เป็น null ตรงๆ
        $originalFilters = (array) $request->input('filters', []);
        $nameFilter = $originalFilters['name'] ?? null;

        if ($nameFilter !== null && $nameFilter !== '') {
            $request->merge(['filters' => collect($originalFilters)->except('name')->all()]);
        }

        $gridData = $grid->getData($request, function ($query) use ($search, $nameFilter) {
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->where('code', 'ilike', "%{$search}%")
                        ->orWhere('name', 'ilike', "%{$search}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"));
                });
            }

            if ($nameFilter) {
                $query->where(function ($q) use ($nameFilter) {
                    $q->where('name', 'ilike', "%{$nameFilter}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$nameFilter}%"));
                });
            }
        });

        return Inertia::render('catalog/attribute-families/index', [
            'gridConfig' => $grid->getConfig(),
            'gridData' => $gridData,
            // ใส่ key ตรงๆ แบบนี้ ไม่ใช้ only() — ดูเหตุผลได้ที่
            // ProductController::index() ว่าทำไม array ว่าง (เทียบกับ object)
            // ตรงนี้ถึงเป็นกับดักสำหรับ `filters.sort`
            'filters' => [
                'search' => $search ?? '',
                'sort' => $request->input('sort', ''),
                'dir' => $request->input('dir', ''),
                'filters' => $originalFilters,
                'f' => $grid->headerFilters($request),
            ],
            // ตัวเลือก "เริ่มจากเทมเพลต" ของไดอะล็อก "สร้างตามกลุ่มสินค้า" —
            // เหมือน otherFamilies ของ create()/edit() ทุกประการ
            'otherFamilies' => $this->familyOptions(),
            // the "ข้อมูล" column: which family the simple products import uses now (BasicImportFamily)
            'importBasic' => ($basic = BasicImportFamily::current())
                ? ['id' => $basic->id, 'marked' => (bool) $basic->is_import_basic]
                : null,
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/attribute-families/create', [
            'groups' => $this->groupOptions(),
            'attributes' => $this->attributeOptions(),
            // ตัวเลือกให้ปุ่ม "ใช้เทมเพลตจาก..." — ยังไม่มีตัวเองให้ยกเว้น (สินค้า
            // ยังไม่ถูกสร้าง) เลยเอาทุกตระกูลที่มีอยู่แล้วมาให้เลือกได้หมด
            'otherFamilies' => $this->familyOptions(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validator = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:255'],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
            'group_attributes' => ['nullable', 'array'],
            'group_attributes.*.attribute_id' => ['required', 'exists:attributes,id', Rule::notIn(Attribute::whereIn('code', self::SYSTEM_ATTRIBUTE_CODES)->pluck('id'))],
            'group_attributes.*.attribute_group_id' => ['required', 'exists:attribute_groups,id'],
        ]);
        $this->guardAgainstDuplicateGroupAssignment($validator, $request);
        $validated = $validator->validate();

        $translations = $validated['translations'] ?? [];
        $name = $this->resolveName($translations, $validated['name'] ?? null);

        $family = CodeGenerator::createWithRetry('attribute_families', 'family', fn ($code) => AttributeFamily::create([
            'code' => $code,
            'name' => $name,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]));

        $this->syncTranslations($family, $translations);

        $newTranslations = $this->currentTranslations($family);
        if (! empty($newTranslations)) {
            AuditLog::record('labels_set', $family, null, $newTranslations);
        }

        if (! empty($validated['group_attributes'])) {
            foreach ($validated['group_attributes'] as $index => $item) {
                FamilyAttribute::create([
                    'family_id' => $family->id,
                    'attribute_id' => $item['attribute_id'],
                    'attribute_group_id' => $item['attribute_group_id'],
                    'sort_order' => $index,
                ]);
            }
        }

        $newAssignments = $this->familyAttributesSnapshot($family->id);
        if (! empty($newAssignments)) {
            AuditLog::record('attributes_set', $family, null, ['attributes' => $newAssignments]);
        }

        AttributeFamily::bumpListVersion();

        return to_route('catalog.attributeFamilies.index')->with('success', 'Attribute Family created successfully.');
    }

    public function edit(AttributeFamily $attributeFamily): Response
    {
        return Inertia::render('catalog/attribute-families/edit', [
            'family' => $attributeFamily->only(['id', 'code', 'name']),
            'translations' => $attributeFamily->translations()->get()
                ->mapWithKeys(fn (AttributeFamilyTranslation $t) => [(string) $t->locale_id => $t->label]),
            'groups' => $this->groupOptions(),
            'attributes' => $this->attributeOptions(),
            'familyAttributes' => $this->familyAttributeRows($attributeFamily),
            // ตัวเลือกให้ปุ่ม "ใช้เทมเพลตจาก..." — ตระกูลอื่นทั้งหมดยกเว้นตัวเอง ส่งแค่ id/code/name
            // (ตอนนี้มีหลายร้อยตระกูล — ถ้าส่งทั้งโมเดลจะติดคำแปลทุกภาษามาด้วย ~1.2 MB)
            'otherFamilies' => $this->familyOptions($attributeFamily->id),
            'canViewHistory' => auth()->user()?->hasPermission('attribute_families', 'view_history') ?? false,
            'canAssignDefaultFamily' => auth()->user()?->hasPermission('attribute_families', 'assign_default_family') ?? false,
            'canEditCode' => CodeRenameGuard::canEdit('attribute_families', $attributeFamily->code, self::LOCKED_CODES),
            'codeLocked' => CodeRenameGuard::isLocked($attributeFamily->code, self::LOCKED_CODES),
            // the products import's "แบบง่าย" mode: whether it uses this family, and which it uses now
            'importBasic' => [
                'marked' => (bool) $attributeFamily->is_import_basic,
                'current' => BasicImportFamily::summary(),
            ],
        ]);
    }

    /** Makes this the family of the products import's "แบบง่าย" (simple) mode — the only one. */
    public function markImportBasic(AttributeFamily $attributeFamily): RedirectResponse
    {
        BasicImportFamily::mark($attributeFamily);

        return back()->with('success', __("':name' is now the family of the simple products import.", ['name' => $attributeFamily->name ?: $attributeFamily->code]));
    }

    /** The simple products import goes back to the family most product groups are bound to. */
    public function unmarkImportBasic(AttributeFamily $attributeFamily): RedirectResponse
    {
        BasicImportFamily::unmark($attributeFamily);
        $current = BasicImportFamily::summary();

        return back()->with('success', __('The simple products import now uses the family most product groups are bound to (:name).', ['name' => $current['name'] ?? '—']));
    }

    /**
     * โครงสร้าง group/attribute ของตระกูลอื่น (ไม่ใช่ตัวที่กำลังแก้ไขอยู่) ให้
     * ปุ่ม "ใช้เทมเพลตจาก..." โหลดมาพรีวิวก่อนกดยืนยัน — รูปแบบเดียวกับ
     * `familyAttributes` prop ของ edit() เป๊ะๆ (ใช้ grouping logic ฝั่ง
     * frontend ร่วมกันได้เลย) เพื่อให้ผู้ใช้เห็นว่ากำลังจะเพิ่ม group/attribute
     * อะไรเข้าไปบ้างก่อนกดยืนยันจริง — ตัวปุ่มเองแค่ "เพิ่มต่อท้าย" (merge) เข้า
     * โครงสร้างปัจจุบันที่ยังไม่ได้ save เท่านั้น ไม่ได้เขียนลง DB ตรงนี้เลย
     */
    public function templatePreview(AttributeFamily $attributeFamily): JsonResponse
    {
        return response()->json([
            'family' => $attributeFamily->only(['id', 'code', 'name']),
            'familyAttributes' => $this->familyAttributeRows($attributeFamily),
        ]);
    }

    /*
     * The create/edit pages and the template preview only read id/code/name(/type) of these.
     * Sending the models themselves also sent every locale's translations (`$with`), which
     * made the family edit page ~2 MB and ~2 s.
     */

    /** @return list<array{id: int, code: string, name: ?string}> */
    private function groupOptions(): array
    {
        return AttributeGroup::select('id', 'code', 'name')->get()
            ->map(fn (AttributeGroup $g) => ['id' => $g->id, 'code' => $g->code, 'name' => $g->name])
            ->all();
    }

    /** @return list<array{id: int, code: string, name: ?string, type: string}> */
    private function attributeOptions(): array
    {
        return Attribute::select('id', 'code', 'name', 'type')->whereNotIn('code', self::SYSTEM_ATTRIBUTE_CODES)->get()
            ->map(fn (Attribute $a) => ['id' => $a->id, 'code' => $a->code, 'name' => $a->name, 'type' => $a->type])
            ->all();
    }

    /** @return list<array{id: int, code: string, name: ?string}> */
    private function familyOptions(?int $exceptId = null): array
    {
        return AttributeFamily::select('id', 'code', 'name')
            ->when($exceptId, fn ($q) => $q->where('id', '!=', $exceptId))
            ->orderBy('name')
            ->get()
            ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name])
            ->all();
    }

    /** the family's group → attribute assignments, in their saved order */
    private function familyAttributeRows(AttributeFamily $family): array
    {
        return FamilyAttribute::with(['attribute', 'attributeGroup'])
            ->where('family_id', $family->id)
            ->orderBy('sort_order')
            ->get()
            ->map(fn (FamilyAttribute $fa) => [
                'attribute_id' => $fa->attribute_id,
                'attribute_group_id' => $fa->attribute_group_id,
                'attribute' => $fa->attribute
                    ? ['id' => $fa->attribute->id, 'code' => $fa->attribute->code, 'name' => $fa->attribute->name, 'type' => $fa->attribute->type]
                    : null,
                'attribute_group' => $fa->attributeGroup
                    ? ['id' => $fa->attributeGroup->id, 'code' => $fa->attributeGroup->code, 'name' => $fa->attributeGroup->name]
                    : null,
            ])
            ->all();
    }

    public function history(AttributeFamily $attributeFamily): JsonResponse
    {
        return response()->json(['history' => $this->versionHistoryFor($attributeFamily)]);
    }

    public function update(Request $request, AttributeFamily $attributeFamily): RedirectResponse
    {
        $newCode = CodeRenameGuard::resolve($request, $attributeFamily, 'attribute_families', self::LOCKED_CODES);

        $validator = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:255'],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
            'group_attributes' => ['nullable', 'array'],
            'group_attributes.*.attribute_id' => ['required', 'exists:attributes,id', Rule::notIn(Attribute::whereIn('code', self::SYSTEM_ATTRIBUTE_CODES)->pluck('id'))],
            'group_attributes.*.attribute_group_id' => ['required', 'exists:attribute_groups,id'],
        ]);
        $this->guardAgainstDuplicateGroupAssignment($validator, $request);
        $validated = $validator->validate();

        $translations = $validated['translations'] ?? [];
        $oldTranslations = $this->currentTranslations($attributeFamily);
        $oldAssignments = $this->familyAttributesSnapshot($attributeFamily->id);
        $oldCode = $attributeFamily->code;

        DB::transaction(function () use ($attributeFamily, $validated, $translations, $request, $newCode, $oldCode) {
            $attributeFamily->update([
                'code' => $newCode ?? $oldCode,
                'name' => $this->resolveName($translations, $validated['name'] ?? null),
                'updated_by' => $request->user()?->id,
            ]);

            // ตารางที่อ้าง family ด้วย code (string) ไม่ใช่ id — ตามไปเปลี่ยนด้วย
            // ไม่งั้น import config / WooCommerce conversion เดิมจะหา family ไม่เจอ
            if ($newCode !== null) {
                // import_configs.family_code is a comma-separated list of codes
                DB::table('import_configs')->where('family_code', 'like', '%'.$oldCode.'%')->get(['id', 'family_code'])
                    ->each(function ($config) use ($oldCode, $newCode) {
                        $codes = array_map('trim', explode(',', (string) $config->family_code));
                        $next = array_map(fn ($code) => $code === $oldCode ? $newCode : $code, $codes);
                        if ($next !== $codes) {
                            DB::table('import_configs')->where('id', $config->id)->update(['family_code' => implode(',', $next)]);
                        }
                    });
                DB::table('woo_conversions')->where('family_code', $oldCode)->update(['family_code' => $newCode]);
            }
        });

        $this->syncTranslations($attributeFamily, $translations);

        $newTranslations = $this->currentTranslations($attributeFamily);
        if ($oldTranslations !== $newTranslations) {
            AuditLog::record('labels_updated', $attributeFamily, $oldTranslations, $newTranslations);
        }

        // ซิงก์ความสัมพันธ์ pivot ของ family_attributes ให้ตรงกับข้อมูลใหม่
        FamilyAttribute::where('family_id', $attributeFamily->id)->delete();

        if (! empty($validated['group_attributes'])) {
            foreach ($validated['group_attributes'] as $index => $item) {
                FamilyAttribute::create([
                    'family_id' => $attributeFamily->id,
                    'attribute_id' => $item['attribute_id'],
                    'attribute_group_id' => $item['attribute_group_id'],
                    'sort_order' => $index,
                ]);
            }
        }

        $newAssignments = $this->familyAttributesSnapshot($attributeFamily->id);
        if ($oldAssignments !== $newAssignments) {
            AuditLog::record('attributes_updated', $attributeFamily, ['attributes' => $oldAssignments], ['attributes' => $newAssignments]);
        }

        AttributeFamily::bumpListVersion();

        return to_route('catalog.attributeFamilies.index')->with('success', 'Attribute Family updated successfully.');
    }

    /**
     * "Set as default for every product group" button on this page's edit
     * form — see DefaultAttributeFamilyAssigner for the shared logic (also
     * used by the `catalog:assign-default-family` artisan command). Always
     * overrides any product group's current default, never just fills in
     * empty ones — matches the CLI command's own default behavior.
     *
     * Gated on its own `attribute_families,assign_default_family` permission
     * (routes/catalog.php), separate from `edit_attribute_families` — this
     * mass-overwrites every product group's default at once, unlike editing
     * one family at a time.
     */
    public function setDefaultForAllGroups(AttributeFamily $attributeFamily, DefaultAttributeFamilyAssigner $assigner): RedirectResponse
    {
        $result = $assigner->assignToAllProductGroups($attributeFamily);

        if ($result['updated'] === 0) {
            return back()->with('success', "'{$attributeFamily->name}' was already the default for every product group.");
        }

        return back()->with('success', "Set '{$attributeFamily->name}' as the default attribute family for {$result['updated']} product group(s).");
    }

    /**
     * รายชื่อ "กลุ่มสินค้า" (leaf ระดับ 3 ของต้นไม้ categories — join เดียวกับ
     * ProductGroupController::index()) แบบค้นหา/แบ่งหน้าได้ พร้อม flag
     * is_default ต่อแถวว่าตระกูลนี้เป็นค่าเริ่มต้นของกลุ่มนั้นอยู่แล้วหรือยัง —
     * ให้ dialog "กำหนดค่าเริ่มต้นบางกลุ่มสินค้า" บนหน้าแก้ไขเรียกผ่าน fetch()
     * ไม่ใช้ Inertia::render() เพราะเป็นแค่ข้อมูลป้อน dialog บนหน้าเดิม ไม่ใช่
     * หน้าใหม่ทั้งหน้า
     */
    public function productGroupsForDefaultPicker(Request $request, AttributeFamily $attributeFamily): JsonResponse
    {
        $search = $request->input('search');
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $groups = Category::query()
            ->select('categories.*')
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->with(['parent:id,name,parent_id', 'parent.parent:id,name', 'attributeFamilies:id'])
            ->when($search, function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('categories.code', 'ilike', "%{$search}%")
                        ->orWhere('categories.name', 'ilike', "%{$search}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"));
                });
            })
            ->orderBy('root.name')
            ->orderBy('sub.name')
            ->orderBy('categories.name')
            ->paginate($perPage)
            ->withQueryString();

        $groups->getCollection()->transform(fn (Category $group) => [
            'id' => $group->id,
            'name' => $group->name,
            'subcategory_name' => $group->parent?->name,
            'category_name' => $group->parent?->parent?->name,
            // แถวแรกของ attributeFamilies (orderByPivot('sort_order') — ดู
            // Category::attributeFamilies()) คือ "ค่าเริ่มต้น" ปัจจุบันของกลุ่มนี้
            // เทียบตรรกะเดียวกับ DefaultAttributeFamilyAssigner
            'is_default' => $group->attributeFamilies->first()?->id === $attributeFamily->id,
        ]);

        return response()->json($groups);
    }

    /**
     * "กำหนดค่าเริ่มต้นบางกลุ่มสินค้า" — เหมือน setDefaultForAllGroups() ทุก
     * อย่างแต่จำกัดเฉพาะกลุ่มสินค้าที่เลือกไว้จาก picker เท่านั้น (ดู
     * DefaultAttributeFamilyAssigner::assignToProductGroups())
     */
    public function setDefaultForSelectedGroups(Request $request, AttributeFamily $attributeFamily, DefaultAttributeFamilyAssigner $assigner): RedirectResponse
    {
        $validated = $request->validate([
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['integer'],
        ]);

        // ต้องเป็นกลุ่มสินค้าจริงๆ (leaf ระดับ 3) เท่านั้น — กัน request ที่ยิง id
        // ของ category ระดับอื่น (root/subcategory) มาตรงๆ ข้าม UI ที่กรองไว้แล้ว
        $validCategoryIds = Category::query()
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->whereIn('categories.id', $validated['category_ids'])
            ->pluck('categories.id')
            ->all();

        $result = $assigner->assignToProductGroups($attributeFamily, $validCategoryIds);

        if ($result['updated'] === 0) {
            return back()->with('success', "'{$attributeFamily->name}' was already the default for every selected product group.");
        }

        return back()->with('success', "Set '{$attributeFamily->name}' as the default attribute family for {$result['updated']} selected product group(s).");
    }

    /**
     * "ยกเลิกตั้งตระกูลให้ทุกกลุ่มสินค้า" — คู่หูของ setDefaultForAllGroups() ถอด
     * family นี้ออกจากทุกกลุ่มสินค้าที่กำลังผูกอยู่ (ดู
     * DefaultAttributeFamilyAssigner::unassignFromAllProductGroups()) ใช้สิทธิ์
     * assign_default_family ตัวเดียวกัน เพราะเป็นความสามารถ mass-overwrite
     * เดียวกัน แค่ทิศทางตรงข้าม
     */
    public function unsetDefaultForAllGroups(AttributeFamily $attributeFamily, DefaultAttributeFamilyAssigner $assigner): RedirectResponse
    {
        $result = $assigner->unassignFromAllProductGroups($attributeFamily);

        if ($result['updated'] === 0) {
            return back()->with('success', "'{$attributeFamily->name}' was not assigned to any product group.");
        }

        return back()->with('success', "Removed '{$attributeFamily->name}' from {$result['updated']} product group(s).");
    }

    /**
     * รายชื่อ "กลุ่มสินค้า" ที่กำลังผูกกับตระกูลนี้อยู่เท่านั้น (ต่างจาก
     * productGroupsForDefaultPicker() ที่โชว์ทุกกลุ่ม) — dialog "ยกเลิกให้บาง
     * กลุ่มสินค้า" มีไว้ถอดออก เลยมีความหมายเฉพาะกลุ่มที่ผูกอยู่แล้วเท่านั้น
     */
    public function productGroupsForUnassignPicker(Request $request, AttributeFamily $attributeFamily): JsonResponse
    {
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $groups = $this->productGroupsForUnassignQuery($attributeFamily, $request->input('search'))
            ->with(['parent:id,name,parent_id', 'parent.parent:id,name', 'attributeFamilies:id'])
            ->paginate($perPage)
            ->withQueryString();

        $groups->getCollection()->transform(fn (Category $group) => [
            'id' => $group->id,
            'name' => $group->name,
            'subcategory_name' => $group->parent?->name,
            'category_name' => $group->parent?->parent?->name,
            'is_default' => $group->attributeFamilies->first()?->id === $attributeFamily->id,
        ]);

        return response()->json($groups);
    }

    /**
     * ทุก id ของกลุ่มสินค้าที่ผูกกับตระกูลนี้อยู่และตรงกับคำค้นปัจจุบัน (ไม่แบ่งหน้า)
     * — ให้ปุ่ม "เลือกทั้งหมด" ของ dialog "ยกเลิกให้บางกลุ่มสินค้า" เลือกกลุ่มที่
     * ค้นเจอได้ครบทุกหน้าในคลิกเดียว เหมือนปุ่มเดียวกันของ dialog "สร้างตามกลุ่ม
     * สินค้า" (ดู productGroupsForBulkGenerateIds())
     */
    public function productGroupsForUnassignPickerIds(Request $request, AttributeFamily $attributeFamily): JsonResponse
    {
        $ids = $this->productGroupsForUnassignQuery($attributeFamily, $request->input('search'))
            ->pluck('categories.id');

        return response()->json(['ids' => $ids]);
    }

    private function productGroupsForUnassignQuery(AttributeFamily $attributeFamily, ?string $search): Builder
    {
        return Category::query()
            ->select('categories.*')
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->whereHas('attributeFamilies', fn ($q) => $q->where('attribute_families.id', $attributeFamily->id))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('categories.code', 'ilike', "%{$search}%")
                        ->orWhere('categories.name', 'ilike', "%{$search}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"));
                });
            })
            ->orderBy('root.name')
            ->orderBy('sub.name')
            ->orderBy('categories.name');
    }

    /**
     * "ยกเลิกให้บางกลุ่มสินค้า" — เหมือน unsetDefaultForAllGroups() ทุกอย่างแต่
     * จำกัดเฉพาะกลุ่มสินค้าที่เลือกไว้จาก picker เท่านั้น (ดู
     * DefaultAttributeFamilyAssigner::unassignFromProductGroups())
     */
    public function unsetDefaultForSelectedGroups(Request $request, AttributeFamily $attributeFamily, DefaultAttributeFamilyAssigner $assigner): RedirectResponse
    {
        $validated = $request->validate([
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['integer'],
        ]);

        $validCategoryIds = Category::query()
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->whereIn('categories.id', $validated['category_ids'])
            ->pluck('categories.id')
            ->all();

        $result = $assigner->unassignFromProductGroups($attributeFamily, $validCategoryIds);

        if ($result['updated'] === 0) {
            return back()->with('success', "'{$attributeFamily->name}' was not assigned to any of the selected product group(s).");
        }

        return back()->with('success', "Removed '{$attributeFamily->name}' from {$result['updated']} selected product group(s).");
    }

    /**
     * แท็บ "จัดการ" บนหน้า index — หนึ่งแถวต่อหนึ่งกลุ่มสินค้า (leaf ระดับ 3 join
     * เดียวกับ productGroupsForDefaultPicker()) พร้อมตระกูลแอตทริบิวต์ที่เป็น
     * "ค่าเริ่มต้น" ของกลุ่มนั้นอยู่ตอนนี้ ซึ่งคือแถว sort_order ต่ำสุดใน pivot
     * category_attribute_family (ไม่มีคอลัมน์ is_default — ดู
     * DefaultAttributeFamilyAssigner) กลุ่มที่ยังไม่มีตระกูลผูกอยู่เลยจะไม่โผล่
     * ค้นได้ทั้งจาก code/ชื่อ ของตระกูลและของกลุ่มสินค้า
     */
    public function defaultAssignments(Request $request): JsonResponse
    {
        $search = $request->input('search');
        $familyId = $request->integer('family_id') ?: null;
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        // the column header filters and sort (f / sort / dir)
        $table = TableQuery::make($request, [
            'id' => TableColumn::text('af.id'),
            'code' => TableColumn::text('af.code'),
            'name' => TableColumn::text('af.name')->filterUsing(function ($query, string $value) {
                if (in_array($value, [TableColumn::EMPTY, TableColumn::FILLED], true)) {
                    $blank = "(af.name is null or btrim(af.name) = '')";
                    $query->whereRaw($value === TableColumn::EMPTY ? $blank : "not {$blank}");

                    return;
                }
                $like = '%'.TableQuery::escapeLike($value).'%';
                $query->where(fn ($q) => $q->where('af.name', 'ilike', $like)
                    ->orWhereExists(fn ($eq) => $eq->from('attribute_family_translations as aft')
                        ->whereColumn('aft.attribute_family_id', 'af.id')
                        ->where('aft.label', 'ilike', $like)));
            }),
            // the product group, found also by its category / subcategory name
            'group' => TableColumn::text(DB::raw("concat_ws(' ', categories.name, categories.code, sub.name, root.name)"))
                ->orTranslation()
                ->sortBy('categories.name'),
        ]);

        $rows = Category::query()
            ->without('translations')
            ->select([
                'categories.id as group_id',
                'af.id as family_id',
            ])
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->join('category_attribute_family as caf', 'caf.category_id', '=', 'categories.id')
            ->join('attribute_families as af', 'af.id', '=', 'caf.family_id')
            ->whereRaw('caf.family_id = (select c2.family_id from category_attribute_family c2 where c2.category_id = categories.id order by c2.sort_order, c2.family_id limit 1)')
            ->when($familyId, fn ($q) => $q->where('af.id', $familyId))
            ->when($search, function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('af.code', 'ilike', "%{$search}%")
                        ->orWhere('af.name', 'ilike', "%{$search}%")
                        ->orWhereExists(fn ($eq) => $eq->from('attribute_family_translations as aft')
                            ->whereColumn('aft.attribute_family_id', 'af.id')
                            ->where('aft.label', 'ilike', "%{$search}%"))
                        ->orWhere('categories.code', 'ilike', "%{$search}%")
                        ->orWhere('categories.name', 'ilike', "%{$search}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"));
                });
            })
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q
                ->orderBy('af.name')
                ->orderBy('root.name')
                ->orderBy('sub.name')
                ->orderBy('categories.name')))
            ->orderBy('categories.id')
            ->paginate($perPage)
            ->withQueryString();

        // โหลด model จริงทีหลังเพื่อให้ accessor name() คืน label ตามภาษาปัจจุบัน
        $groups = Category::with(['translations', 'parent:id,name,parent_id', 'parent.parent:id,name'])
            ->whereIn('id', $rows->getCollection()->pluck('group_id'))
            ->get()
            ->keyBy('id');
        $families = AttributeFamily::whereIn('id', $rows->getCollection()->pluck('family_id')->unique())
            ->get()
            ->keyBy('id');

        $rows->getCollection()->transform(function ($row) use ($groups, $families) {
            $group = $groups->get($row->group_id);
            $family = $families->get($row->family_id);

            return [
                'family_id' => $family?->id,
                'family_code' => $family?->code,
                'family_name' => $family?->name,
                'group_id' => $group?->id,
                'group_name' => $group?->name,
                'subcategory_name' => $group?->parent?->name,
                'category_name' => $group?->parent?->parent?->name,
            ];
        });

        return response()->json($rows);
    }

    /**
     * รายชื่อ "กลุ่มสินค้า" ทั้งหมด (ไม่กรองว่ามีตระกูลแอตทริบิวต์ผูกอยู่แล้วหรือไม่ —
     * ส่วนใหญ่มีตระกูล "เริ่มต้น" ผูกอยู่แล้วทั้งนั้น dialog นี้ไว้ "เพิ่ม" ตระกูล
     * ใหม่ต่อท้ายรายการเดิม ไม่ใช่ตั้งตระกูลแรกให้) — คู่หูของ
     * productGroupsForDefaultPicker() ด้านบน (join/search/pagination
     * เดียวกันเป๊ะ) ใช้โดย dialog "สร้างตามกลุ่มสินค้า" บนหน้า index
     */
    public function productGroupsForBulkGenerate(Request $request): JsonResponse
    {
        $perPage = (int) $request->input('per_page', 15);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 15;
        }

        $groups = $this->productGroupsForBulkGenerateQuery($request->input('search'), $request->boolean('without_generated'))
            ->paginate($perPage)
            ->withQueryString();

        // families already generated for each group — the page flags them so a group isn't generated twice by mistake
        $generated = AttributeFamily::whereIn('product_group_id', $groups->getCollection()->pluck('id'))
            ->get(['id', 'code', 'name', 'product_group_id'])
            ->groupBy('product_group_id');

        $groups->getCollection()->transform(fn (Category $group) => [
            'id' => $group->id,
            'code' => $group->code,
            'name' => $group->name,
            'subcategory_name' => $group->parent?->name,
            'category_name' => $group->parent?->parent?->name,
            'generated_families' => $generated->get($group->id, collect())
                ->map(fn (AttributeFamily $f) => ['id' => $f->id, 'code' => $f->code, 'name' => $f->name])
                ->values()
                ->all(),
        ]);

        return response()->json($groups);
    }

    /**
     * ทุก id ของกลุ่มสินค้าที่ตรงกับคำค้นปัจจุบัน (ไม่แบ่งหน้า) — ให้ปุ่ม
     * "เลือกทั้งหมด" ของ dialog "สร้างตามกลุ่มสินค้า" เลือกกลุ่มที่ค้นเจอได้
     * ครบทุกหน้าในคลิกเดียว แทนที่จะต้องไล่ติ๊กทีละหน้า (มีกลุ่มสินค้าเป็นร้อยๆ
     * ตามที่ผู้ใช้ต้องการ)
     */
    public function productGroupsForBulkGenerateIds(Request $request): JsonResponse
    {
        $ids = $this->productGroupsForBulkGenerateQuery($request->input('search'), $request->boolean('without_generated'))
            ->pluck('categories.id');

        return response()->json(['ids' => $ids]);
    }

    private function productGroupsForBulkGenerateQuery(?string $search, bool $withoutGenerated = false): Builder
    {
        return Category::query()
            ->select('categories.*')
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->with(['parent:id,name,parent_id', 'parent.parent:id,name'])
            ->when($search, function ($q) use ($search) {
                $q->where(function ($qq) use ($search) {
                    $qq->where('categories.code', 'ilike', "%{$search}%")
                        ->orWhere('categories.name', 'ilike', "%{$search}%")
                        ->orWhereHas('translations', fn ($tq) => $tq->where('label', 'ilike', "%{$search}%"));
                });
            })
            // only the groups no family has been generated for yet
            ->when($withoutGenerated, fn ($q) => $q->whereNotExists(fn ($eq) => $eq->from('attribute_families as gen')
                ->whereColumn('gen.product_group_id', 'categories.id')))
            ->orderBy('root.name')
            ->orderBy('sub.name')
            ->orderBy('categories.name');
    }

    /**
     * สร้างตระกูลแอตทริบิวต์หนึ่งตระกูลต่อกลุ่มสินค้าที่เลือกไว้ ตั้งชื่อตาม
     * $namePattern (ต้องมี token "{name}" ให้แทนที่ด้วยชื่อกลุ่มสินค้านั้นๆ)
     * แล้วเพิ่มต่อท้ายรายการตระกูลเดิมของกลุ่มสินค้านั้น (ไม่ได้แทนที่/ลบตระกูล
     * เดิมที่มีอยู่) — ดู AttributeFamilyBulkGenerator สำหรับตรรกะทั้งหมด
     * (สร้าง, clone จาก template ถ้ามี, ผูกต่อท้าย)
     */
    public function bulkGenerate(Request $request, AttributeFamilyBulkGenerator $generator): RedirectResponse
    {
        $validated = $request->validate([
            'category_ids' => ['required', 'array', 'min:1'],
            'category_ids.*' => ['integer'],
            'name_pattern' => ['required', 'string', 'max:255', function ($attribute, $value, $fail) {
                if (! str_contains($value, '{name}')) {
                    $fail('The name pattern must contain the {name} token.');
                }
            }],
            'template_family_id' => ['nullable', 'integer', 'exists:attribute_families,id'],
        ]);

        // ต้องเป็นกลุ่มสินค้าจริงๆ (leaf ระดับ 3) เท่านั้น — เหตุผลเดียวกับ
        // setDefaultForSelectedGroups() ด้านบน
        $validCategoryIds = Category::query()
            ->join('categories as sub', 'categories.parent_id', '=', 'sub.id')
            ->join('categories as root', 'sub.parent_id', '=', 'root.id')
            ->whereNull('root.parent_id')
            ->whereIn('categories.id', $validated['category_ids'])
            ->pluck('categories.id')
            ->all();

        $template = isset($validated['template_family_id'])
            ? AttributeFamily::find($validated['template_family_id'])
            : null;

        $result = $generator->generate($validCategoryIds, $validated['name_pattern'], $template, $request->user()?->id);

        // the create page's list: รายการตระกูลแอตทริบิวต์ตามกลุ่มสินค้า
        return to_route('catalog.productGroupFamilies.index')->with('success', "Created {$result['created']} attribute family/families.");
    }

    /**
     * สร้างตระกูลแอตทริบิวต์ใหม่โดย copy จากตัวเดิม: name/คำแปลทุกภาษา และชุด
     * attribute ที่ผูกกับ group ต่างๆ (family_attributes) เหมือนกันหมด แต่ใช้
     * code ใหม่ที่ auto-generate ต่อท้ายด้วย "-copy" — เหมือนแพทเทิร์นเดียวกับ
     * ProductController::duplicate()'s "{sku}-copy" ทุกประการ ผู้ใช้ต้องไป
     * ตรวจสอบ/ปรับแก้ที่หน้า Edit เอง (ซึ่งจะพาไปที่นั่นต่อ)
     */
    public function duplicate(Request $request, AttributeFamily $attributeFamily): RedirectResponse
    {
        $duplicate = DB::transaction(function () use ($attributeFamily, $request) {
            $newFamily = CodeGenerator::createWithRetry(
                'attribute_families',
                $attributeFamily->code.'-copy',
                fn ($code) => AttributeFamily::create([
                    'code' => $code,
                    'name' => $attributeFamily->name,
                    'created_by' => $request->user()?->id,
                    'updated_by' => $request->user()?->id,
                ]),
            );

            foreach ($attributeFamily->translations()->get() as $translation) {
                AttributeFamilyTranslation::create([
                    'attribute_family_id' => $newFamily->id,
                    'locale_id' => $translation->locale_id,
                    'label' => $translation->label,
                ]);
            }

            foreach (FamilyAttribute::where('family_id', $attributeFamily->id)->get() as $familyAttribute) {
                FamilyAttribute::create([
                    'family_id' => $newFamily->id,
                    'attribute_id' => $familyAttribute->attribute_id,
                    'attribute_group_id' => $familyAttribute->attribute_group_id,
                    'sort_order' => $familyAttribute->sort_order,
                ]);
            }

            return $newFamily;
        });

        AuditLog::record('duplicated', $duplicate, null, [
            'duplicated_from_id' => $attributeFamily->id,
            'duplicated_from_code' => $attributeFamily->code,
        ]);

        AttributeFamily::bumpListVersion();

        return to_route('catalog.attributeFamilies.edit', $duplicate)
            ->with('success', "Duplicated as \"{$duplicate->code}\". Review and update before use.");
    }

    /**
     * 1 attribute อยู่ได้หลาย group ภายใน family เดียวกันแล้ว (ดู migration
     * 2026_09_22_000002_allow_same_family_multi_group_family_attributes) แต่
     * คู่ (attribute_id, attribute_group_id) เดียวกันเป๊ะๆ ห้ามซ้ำ — มี unique
     * constraint คุมไว้ที่ DB อยู่แล้ว แต่ปล่อยให้ FamilyAttribute::create()
     * ชนเองจะกลายเป็น raw exception (500) แทนที่จะเป็น validation error ที่
     * อ่านรู้เรื่อง เช็คตรงนี้ก่อนเพื่อให้ error friendly เหมือนจุดอื่นๆ ในฟอร์มนี้
     * (ปกติ frontend เองก็กันไม่ให้ส่งคู่ซ้ำอยู่แล้ว — นี่คือด่านสุดท้ายเผื่อ
     * request ยิงตรงมาที่ endpoint เอง ข้าม UI ไปเลย)
     */
    private function guardAgainstDuplicateGroupAssignment($validator, Request $request): void
    {
        $validator->after(function ($validator) use ($request) {
            $seenPairs = [];

            foreach ((array) $request->input('group_attributes', []) as $index => $item) {
                $attributeId = $item['attribute_id'] ?? null;
                $groupId = $item['attribute_group_id'] ?? null;
                if ($attributeId === null || $groupId === null) {
                    continue;
                }

                $pairKey = $attributeId.'-'.$groupId;
                if (isset($seenPairs[$pairKey])) {
                    $validator->errors()->add(
                        "group_attributes.{$index}.attribute_id",
                        'This attribute is already assigned to this same group.'
                    );

                    continue;
                }

                $seenPairs[$pairKey] = true;
            }
        });
    }

    private function resolveName(array $translations, ?string $name, ?string $code = null): string
    {
        $defaultLocaleId = Locale::where('code', config('app.locale'))->value('id');

        if ($defaultLocaleId !== null && ! empty(trim((string) ($translations[$defaultLocaleId] ?? '')))) {
            return trim($translations[$defaultLocaleId]);
        }

        $firstNonEmpty = collect($translations)->first(fn ($label) => is_string($label) && trim($label) !== '');
        if ($firstNonEmpty !== null) {
            return trim($firstNonEmpty);
        }

        return $name ?? ($code !== null ? ucfirst($code) : 'Attribute Family');
    }

    /**
     * ดึง map locale_id => label ของ translation ปัจจุบันของ family
     * แบบสดๆ (ไม่ใช้ cache) — ใช้สำหรับ snapshot สถานะก่อน/หลัง เพื่อไปทำ
     * audit diff
     */
    private function currentTranslations(AttributeFamily $family): array
    {
        return $family->translations()->get()
            ->mapWithKeys(fn (AttributeFamilyTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();
    }

    /**
     * รายการ "attributeCode→groupCode" ของการจับคู่ attribute/group
     * ปัจจุบันของ family — ใช้สำหรับ snapshot สถานะก่อน/หลัง เพื่อไปทำ
     * audit diff
     */
    private function familyAttributesSnapshot(int $familyId): array
    {
        return FamilyAttribute::with(['attribute:id,code', 'attributeGroup:id,code'])
            ->where('family_id', $familyId)
            ->get()
            ->map(fn (FamilyAttribute $fa) => sprintf(
                '%s→%s',
                $fa->attribute->code ?? "attribute_{$fa->attribute_id}",
                $fa->attributeGroup->code ?? "group_{$fa->attribute_group_id}",
            ))
            ->sort()
            ->values()
            ->all();
    }

    private function syncTranslations(AttributeFamily $family, array $translations): void
    {
        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';

            if ($label === '') {
                AttributeFamilyTranslation::where('attribute_family_id', $family->id)
                    ->where('locale_id', $localeId)
                    ->delete();

                continue;
            }

            AttributeFamilyTranslation::updateOrCreate(
                ['attribute_family_id' => $family->id, 'locale_id' => $localeId],
                ['label' => $label]
            );
        }
    }

    /**
     * นับกลุ่มสินค้า/สินค้าที่กำลังใช้ตระกูลนี้อยู่ ให้หน้า index เรียกก่อนเปิด
     * ไดอะล็อกยืนยันลบ — category_attribute_family.family_id ผูก cascadeOnDelete
     * ไว้ (ดู migration create_category_attribute_family_table) ลบตระกูลปุ๊บ
     * ความผูกกับกลุ่มสินค้าเหล่านี้หายไปทันทีแบบเงียบๆ ไม่มี dialog เตือนอะไร
     * เลยก่อนนี้ — effectiveFamilyIds() ของสินค้าในกลุ่มนั้นก็จะไม่เห็นตระกูลนี้
     * อีกต่อไป (ค่า product_values ที่กรอกไว้ไม่ได้ถูกลบ แค่ไม่มี group ไหน
     * อ้างอิงให้แสดงในหน้าแก้ไขสินค้าอีกแล้ว) จำนวนสินค้านับจากกลุ่มสินค้าที่ผูกไว้
     * เท่านั้น (นิยามเดียวกับ effectiveFamilyIds()) ไม่ใช่จาก products.family_id
     * เดิมที่เป็น legacy column แล้ว
     */
    public function usage(AttributeFamily $attributeFamily): JsonResponse
    {
        $categoryIds = DB::table('category_attribute_family')
            ->where('family_id', $attributeFamily->id)
            ->pluck('category_id');

        $productCount = $categoryIds->isEmpty()
            ? 0
            : DB::table('product_category')
                ->whereIn('category_id', $categoryIds)
                ->distinct()
                ->count('product_id');

        return response()->json([
            'product_group_count' => $categoryIds->count(),
            'product_count' => $productCount,
        ]);
    }

    public function destroy(Request $request, AttributeFamily $attributeFamily): RedirectResponse
    {
        FamilyAttribute::where('family_id', $attributeFamily->id)->delete();
        $attributeFamily->delete();

        AttributeFamily::bumpListVersion();

        // deleted from "รายการตระกูลแอตทริบิวต์ตามกลุ่มสินค้า": stay on that list (its filters / page too)
        if ($request->input('from') === 'product-group-families') {
            return back()->with('success', 'Attribute Family deleted successfully.');
        }

        return to_route('catalog.attributeFamilies.index')->with('success', 'Attribute Family deleted successfully.');
    }
}
