<?php

namespace App\Services\Catalog;

use App\Models\AuditLog;
use App\Models\Category;

/**
 * ผูกตระกูลแอตทริบิวต์เข้ากับกลุ่มสินค้าตามลำดับที่ user จัด (category_attribute_family)
 * — ใช้ร่วมกันระหว่างหน้าแก้ไขกลุ่มสินค้าและหน้า "ตั้งค่าผูกตระกูลแอตทริบิวต์ตามกลุ่มสินค้า"
 *
 * ลำดับในลิสต์ = sort_order ตัวแรก (0) คือตระกูล "เริ่มต้น" ที่ใช้เดา family_id ตอนสร้าง
 * สินค้าใหม่ และหน้าแก้ไขสินค้าแสดงส่วนของแต่ละตระกูลตามลำดับนี้ (ดู
 * EffectiveFamilyAttributeResolver::familyIdsForCategoryIds())
 */
class ProductGroupFamilyBinder
{
    /**
     * @param  array<int, int|string>  $familyIds  ลำดับที่จะบันทึก — ลิสต์ว่าง = ถอดตระกูลออกทั้งหมด
     */
    public function sync(Category $group, array $familyIds): void
    {
        // ->sync() on a pivot never fires Category's own model events, so log the
        // full ordered list here — order matters (the first one is the default family)
        $oldFamilyIds = $group->attributeFamilies()->pluck('attribute_families.id')->map(fn ($id) => (int) $id)->all();

        $newFamilyIds = array_values(array_unique(array_map('intval', $familyIds)));
        $pivotData = [];
        foreach ($newFamilyIds as $index => $familyId) {
            $pivotData[$familyId] = ['sort_order' => $index];
        }

        $group->attributeFamilies()->sync($pivotData);

        if ($oldFamilyIds !== $newFamilyIds) {
            AuditLog::record('attribute_families_updated', $group, ['family_ids' => $oldFamilyIds], ['family_ids' => $newFamilyIds]);
        }
    }
}
