<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Concerns\HasVersionHistory;
use App\Http\Controllers\Controller;
use App\Models\AttributeGroup;
use App\Models\AttributeGroupTranslation;
use App\Models\AuditLog;
use App\Models\Locale;
use App\Services\Catalog\AttributeAccessPolicy;
use App\Services\CodeGenerator;
use App\Services\CodeRenameGuard;
use App\Services\GridManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

class AttributeGroupController extends Controller
{
    use HasVersionHistory;

    /**
     * Group codes the app looks up directly, so they can't be renamed:
     * `general` / `pricing_packaging` are pinned by the product edit/show
     * pages (SKU field, variants table), and each marketplace family
     * generator does AttributeGroup::firstOrCreate(['code' => GROUP_CODE]) —
     * a renamed one would just be recreated next sync.
     */
    private const LOCKED_CODES = ['general', 'pricing_packaging', 'lazada', 'shopee', 'tiktok', 'woocommerce'];


    public function index(Request $request): Response
    {
        $grid = new GridManager('attribute_group_grid');

        // `name` เป็นคอลัมน์ fallback ที่ไม่ผูกกับภาษาไหนเป็นพิเศษ (ดู
        // accessor AttributeGroup::name()) — สิ่งที่ grid โชว์จริงๆ คือ
        // label ที่แปลแล้วของแต่ละ group ซึ่งอยู่ในตาราง translations
        // แยกต่างหาก ฟีเจอร์ search/filter ทั่วไปของ GridManager รู้แค่
        // วิธี LIKE-match กับคอลัมน์จริงเท่านั้น เลยต้องมาจัดการ match ด้วย
        // name ตรงนี้แทน โดยเอา block `filters.global` ใน
        // attribute_group_grid.yml ออกไปทั้งหมด (เพราะ GridManager จะเอา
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

        return Inertia::render('catalog/attribute-groups/index', [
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
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('catalog/attribute-groups/create');
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
        ]);

        $translations = $validated['translations'] ?? [];
        $name = $this->resolveName($translations, $validated['name'] ?? null);

        $group = CodeGenerator::createWithRetry('attribute_groups', 'group', fn ($code) => AttributeGroup::create([
            'code' => $code,
            'name' => $name,
            'created_by' => $request->user()?->id,
            'updated_by' => $request->user()?->id,
        ]));

        $this->syncTranslations($group, $translations);

        $newTranslations = $this->currentTranslations($group);
        if (!empty($newTranslations)) {
            AuditLog::record('labels_set', $group, null, $newTranslations);
        }

        return to_route('catalog.attributeGroups.index')->with('success', 'Attribute Group created successfully.');
    }

    public function edit(AttributeGroup $attributeGroup): Response
    {
        return Inertia::render('catalog/attribute-groups/edit', [
            'group' => $attributeGroup->only(['id', 'code', 'name']),
            'translations' => $attributeGroup->translations()->get()
                ->mapWithKeys(fn (AttributeGroupTranslation $t) => [(string) $t->locale_id => $t->label]),
            'canViewHistory' => auth()->user()?->hasPermission('attribute_groups', 'view_history') ?? false,
            'canEditCode' => CodeRenameGuard::canEdit('attribute_groups', $attributeGroup->code, self::LOCKED_CODES),
            'codeLocked' => CodeRenameGuard::isLocked($attributeGroup->code, self::LOCKED_CODES),
        ]);
    }

    public function history(AttributeGroup $attributeGroup): JsonResponse
    {
        return response()->json(['history' => $this->versionHistoryFor($attributeGroup)]);
    }

    public function update(Request $request, AttributeGroup $attributeGroup): RedirectResponse
    {
        // role_permissions.action is varchar(50) and stores 'view_{code}' / 'edit_{code}'
        $newCode = CodeRenameGuard::resolve($request, $attributeGroup, 'attribute_groups', self::LOCKED_CODES, maxLength: 45);

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:255'],
            'translations' => ['nullable', 'array'],
            'translations.*' => ['nullable', 'string', 'max:255'],
        ]);

        $translations = $validated['translations'] ?? [];
        $oldTranslations = $this->currentTranslations($attributeGroup);

        DB::transaction(function () use ($attributeGroup, $newCode, $translations, $validated, $request) {
            if ($newCode !== null) {
                AttributeAccessPolicy::renameCodePermissions('attribute_groups', $attributeGroup->code, $newCode);
            }

            $attributeGroup->update([
                'code' => $newCode ?? $attributeGroup->code,
                'name' => $this->resolveName($translations, $validated['name'] ?? null),
                'updated_by' => $request->user()?->id,
            ]);
        });

        $this->syncTranslations($attributeGroup, $translations);

        $newTranslations = $this->currentTranslations($attributeGroup);
        if ($oldTranslations !== $newTranslations) {
            AuditLog::record('labels_updated', $attributeGroup, $oldTranslations, $newTranslations);
        }

        return to_route('catalog.attributeGroups.index')->with('success', 'Attribute Group updated successfully.');
    }

    /**
     * ดึง map locale_id => label ของ translation ปัจจุบันของ group
     * แบบสดๆ (ไม่ใช้ cache) — ใช้สำหรับ snapshot สถานะก่อน/หลัง เพื่อไปทำ
     * audit diff
     */
    private function currentTranslations(AttributeGroup $group): array
    {
        return $group->translations()->get()
            ->mapWithKeys(fn (AttributeGroupTranslation $t) => [(string) $t->locale_id => $t->label])
            ->all();
    }

    private function resolveName(array $translations, ?string $name, ?string $code = null): string
    {
        $defaultLocaleId = Locale::where('code', config('app.locale'))->value('id');

        if ($defaultLocaleId !== null && !empty(trim((string) ($translations[$defaultLocaleId] ?? '')))) {
            return trim($translations[$defaultLocaleId]);
        }

        $firstNonEmpty = collect($translations)->first(fn ($label) => is_string($label) && trim($label) !== '');
        if ($firstNonEmpty !== null) {
            return trim($firstNonEmpty);
        }

        return $name ?? ($code !== null ? ucfirst($code) : 'Attribute Group');
    }

    private function syncTranslations(AttributeGroup $group, array $translations): void
    {
        foreach ($translations as $localeId => $label) {
            $label = is_string($label) ? trim($label) : '';

            if ($label === '') {
                AttributeGroupTranslation::where('attribute_group_id', $group->id)
                    ->where('locale_id', $localeId)
                    ->delete();

                continue;
            }

            AttributeGroupTranslation::updateOrCreate(
                ['attribute_group_id' => $group->id, 'locale_id' => $localeId],
                ['label' => $label]
            );
        }
    }

    /**
     * นับตระกูล/attribute/สินค้าที่กำลังใช้ group นี้อยู่ ให้หน้า index เรียก
     * ก่อนเปิดไดอะล็อกยืนยันลบ (mirror ของ
     * AttributeFamilyController::usage()) — family_attributes.attribute_group_id
     * เป็น cascadeOnDelete() (ดู migration create_family_attributes_table)
     * ลบ group ปุ๊บ ความผูกกับทุก family ที่ใช้ group นี้หายทันที และตั้งแต่
     * product_values มี attribute_group_id แล้ว (migration
     * 2026_09_23_000001_add_attribute_group_id_to_product_values_table,
     * nullOnDelete) การลบ group ตอนนี้กระทบถึงข้อมูลสินค้าจริงที่กรอกไว้แล้ว
     * ด้วย ไม่ใช่แค่โครงสร้าง pivot เหมือนเดิมอีกต่อไป — ต่าง blast radius
     * จาก AttributeFamilyController::usage() ตรงที่ต้องนับ "สินค้าที่มีค่า
     * กรอกไว้ใน group นี้" แยกจาก "สินค้าที่ family ซึ่งใช้ group นี้ผูกอยู่"
     * เพราะแม้ family จะถูกถอด group นี้ออกไปแล้ว ค่าเก่าที่เคยกรอกไว้ตอนยัง
     * ผูกอยู่ก็ยังอยู่ใน product_values (attribute_group_id นี้) เหมือนเดิม
     */
    public function usage(AttributeGroup $attributeGroup): JsonResponse
    {
        $familyIds = DB::table('family_attributes')
            ->where('attribute_group_id', $attributeGroup->id)
            ->pluck('family_id')
            ->unique();

        return response()->json([
            'family_count' => $familyIds->count(),
            'attribute_count' => DB::table('family_attributes')
                ->where('attribute_group_id', $attributeGroup->id)
                ->distinct()
                ->count('attribute_id'),
            'product_value_count' => DB::table('product_values')
                ->where('attribute_group_id', $attributeGroup->id)
                ->distinct()
                ->count('product_id'),
        ]);
    }

    public function destroy(AttributeGroup $attributeGroup): RedirectResponse
    {
        $attributeGroup->delete();

        return to_route('catalog.attributeGroups.index')->with('success', 'Attribute Group deleted successfully.');
    }
}
