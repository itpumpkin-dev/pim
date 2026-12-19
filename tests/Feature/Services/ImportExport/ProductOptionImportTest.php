<?php

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\ImportConfig;
use App\Models\Product;
use App\Models\ProductValue;
use App\Services\ImportExport\Importers\ProductRowImporter;
use App\Services\ImportExport\ProductImportTemplate;

/**
 * Option columns of a product file: an option's code or name, several separated by ";" like
 * Shopee's file ("ตัวเลือก1;ตัวเลือก2") — stored as codes, a multiselect as a JSON array.
 */
function poImport(array $row): array
{
    $config = ImportConfig::create([
        'code' => 'po_config_'.uniqid(), 'type' => 'products', 'file_format' => 'csv', 'field_separator' => ',',
        'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'ai_translate' => false, 'allowed_errors' => 10,
    ]);

    return (new ProductRowImporter)->importRow(['type' => 'simple', 'enabled' => '1'] + $row, $config);
}

function poValue(string $sku, Attribute $attribute): ?string
{
    return ProductValue::where('product_id', Product::where('sku', $sku)->value('id'))->where('attribute_id', $attribute->id)->value('value');
}

beforeEach(function () {
    $this->features = Attribute::create(['code' => 'po_features', 'type' => 'multiselect']);
    $this->color = Attribute::create(['code' => 'po_color', 'type' => 'select']);
    AttributeOption::create(['attribute_id' => $this->features->id, 'code' => 'waterproof', 'admin_label' => 'กันน้ำ', 'is_active' => true]);
    AttributeOption::create(['attribute_id' => $this->features->id, 'code' => 'insulated', 'admin_label' => 'หุ้มฉนวน', 'is_active' => true]);
    AttributeOption::create(['attribute_id' => $this->color->id, 'code' => 'red', 'admin_label' => 'แดง', 'is_active' => true]);
});

it('takes several options separated by ;, as codes or names', function () {
    $warnings = poImport(['sku' => 'PO-1', 'po_features' => 'waterproof; หุ้มฉนวน ;waterproof', 'po_color' => 'แดง']);

    expect(poValue('PO-1', $this->features))->toBe('["waterproof","insulated"]')
        ->and(poValue('PO-1', $this->color))->toBe('red')
        ->and(implode(' ', $warnings))->not->toContain('Option(s) not found');
});

it('still takes the JSON array PIM exports', function () {
    poImport(['sku' => 'PO-2', 'po_features' => '["insulated"]', 'po_color' => 'red']);

    expect(poValue('PO-2', $this->features))->toBe('["insulated"]')
        ->and(poValue('PO-2', $this->color))->toBe('red');
});

it('keeps an option it does not know as written, with a warning', function () {
    $warnings = poImport(['sku' => 'PO-3', 'po_features' => 'waterproof;glow']);

    expect(poValue('PO-3', $this->features))->toBe('["waterproof","glow"]')
        ->and(implode(' ', $warnings))->toContain('po_features "glow"');
});

it('writes a multiselect as option1;option2 in the files it hands out', function () {
    expect(ProductImportTemplate::forFile(['sku' => 'X', 'po_features' => '["waterproof","insulated"]', 'po_color' => 'red'], ProductImportTemplate::multiselectCodes()))
        ->toBe(['sku' => 'X', 'po_features' => 'waterproof;insulated', 'po_color' => 'red']);
});
