<?php

use App\Models\Category;
use App\Models\ImportConfig;
use App\Models\Locale;
use App\Models\Role;
use App\Models\User;
use App\Services\ImportExport\Exporters\ErpCategoryLevelExporter;
use App\Services\ImportExport\ImportExportRegistry;
use App\Services\ImportExport\Importers\ErpCategoryLevelImporter;
use App\Services\ImportExport\RowImportException;
use App\Services\ImportExport\SampleTemplateBuilder;
use App\Models\ExportConfig;
use Illuminate\Support\Facades\DB;

/**
 * ProdMainCat / ProdCat / ProdSubCat masters — one import type per level,
 * all writing the single categories tree. Delete = deactivate, SeqNo = sort_order.
 */
function levelConfig(): ImportConfig
{
    return ImportConfig::create([
        'code' => 'erp_level_'.uniqid(), 'type' => 'main_categories', 'file_format' => 'xlsx', 'field_separator' => ',',
        'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'ai_translate' => false,
        'source_locale' => 'th', 'allowed_errors' => 0, 'source_file_path' => 'imports/x.xlsx',
    ]);
}

function levelUser(array $perms): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($perms as $p) {
        [$resource, $action] = explode('.', $p);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }

    return $user->fresh();
}

beforeEach(function () {
    Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true]);
    app()->setLocale('th');
});

it('registers the three level types with ERP headers', function () {
    expect(ImportExportRegistry::TYPES)->toContain('main_categories', 'subcategories', 'product_groups', 'categories');
    expect((new ErpCategoryLevelImporter(2))->headers())
        ->toBe(['SubCatId', 'SubCatName', 'SubCatStatus', 'SeqNo', 'CatId', 'CatName', 'MainCatId', 'MainCatName']);
    expect(ImportExportRegistry::importer('subcategories'))->toBeInstanceOf(ErpCategoryLevelImporter::class);
});

it('imports each level in order with lower-cased codes, SeqNo and status', function () {
    $config = levelConfig();
    (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'Z', 'maincatname' => 'หมวด Z', 'maincatstatus' => 'Active', 'seqno' => '7'], $config);
    (new ErpCategoryLevelImporter(1))->importRow(['catid' => 'Z001', 'catname' => 'ย่อย  Z1', 'catstatus' => 'Active', 'seqno' => '2', 'maincatid' => 'Z'], $config);
    (new ErpCategoryLevelImporter(2))->importRow(['subcatid' => 'Z001001', 'subcatname' => 'กลุ่ม Z11', 'subcatstatus' => 'Active', 'seqno' => '1', 'catid' => 'Z001'], $config);

    $z = Category::where('code', 'z')->firstOrFail();
    $z1 = Category::where('code', 'z001')->firstOrFail();
    $g = Category::where('code', 'z001001')->firstOrFail();
    expect($z->sort_order)->toBe(7)->and($z->parent_id)->toBeNull()
        ->and($z1->parent_id)->toBe($z->id)->and($z1->sort_order)->toBe(2)
        ->and($g->parent_id)->toBe($z1->id)->and($g->is_active)->toBeTrue();
});

it('deactivates on Delete instead of deleting, and skips Delete rows for unknown codes', function () {
    $config = levelConfig();
    $z = Category::create(['code' => 'z', 'name' => 'Z']);

    $warn = (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'Z', 'maincatname' => 'Z', 'maincatstatus' => 'Delete'], $config);
    expect($warn)->toBe([])->and($z->fresh()->is_active)->toBeFalse();

    $warn = (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'Y', 'maincatname' => 'Y', 'maincatstatus' => 'Delete'], $config);
    expect($warn)->toHaveCount(1)->and(Category::where('code', 'y')->exists())->toBeFalse();

    // blank status keeps the current flag
    (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'Z', 'maincatname' => 'Z', 'maincatstatus' => ''], $config);
    expect($z->fresh()->is_active)->toBeFalse();
});

it('rejects wrong levels, unknown parents, bad codes and unknown statuses', function () {
    $config = levelConfig();
    $z = Category::create(['code' => 'z', 'name' => 'Z']);
    Category::create(['code' => 'z001', 'name' => 'Z1', 'parent_id' => $z->id]);

    // z001 is a subcategory, not a main category
    expect(fn () => (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'Z001', 'maincatname' => 'x'], $config))->toThrow(RowImportException::class);
    // parent must exist
    expect(fn () => (new ErpCategoryLevelImporter(1))->importRow(['catid' => 'X001', 'catname' => 'x', 'maincatid' => 'X'], $config))->toThrow(RowImportException::class);
    // parent must be the level above (z001 is depth 1, a subcategory's parent must be depth 0)
    expect(fn () => (new ErpCategoryLevelImporter(1))->importRow(['catid' => 'Z002', 'catname' => 'x', 'maincatid' => 'Z001'], $config))->toThrow(RowImportException::class);
    expect(fn () => (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'T0est', 'maincatname' => 'x'], $config))->toThrow(RowImportException::class);
    expect(fn () => (new ErpCategoryLevelImporter(0))->importRow(['maincatid' => 'W', 'maincatname' => 'x', 'maincatstatus' => 'Maybe'], $config))->toThrow(RowImportException::class);
});

it('checks the level master page permission when run for a user', function () {
    $config = levelConfig();
    $z = Category::create(['code' => 'z', 'name' => 'Z']);

    $noSub = levelUser(['categories.create_categories']);
    expect(fn () => (new ErpCategoryLevelImporter(1, $noSub))->importRow(['catid' => 'Z001', 'catname' => 'x', 'maincatid' => 'Z'], $config))
        ->toThrow(RowImportException::class);

    $canSub = levelUser(['subcategories.create_subcategories']);
    (new ErpCategoryLevelImporter(1, $canSub))->importRow(['catid' => 'Z001', 'catname' => 'x', 'maincatid' => 'Z'], $config);
    expect(Category::where('code', 'z001')->value('parent_id'))->toBe($z->id);
});

it('exports a level in the ERP layout, ordered by SeqNo, round-tripping with the importer', function () {
    $z = Category::create(['code' => 'z', 'name' => 'Z', 'sort_order' => 2]);
    $a = Category::create(['code' => 'a', 'name' => 'A', 'sort_order' => 1]);
    Category::create(['code' => 'z001', 'name' => 'Z1', 'parent_id' => $z->id, 'is_active' => false]);
    Category::create(['code' => 'b', 'name' => 'B']);

    $mains = iterator_to_array((new ErpCategoryLevelExporter(0))->rows(new ExportConfig()), false);
    expect(array_column($mains, 'maincatid'))->toBe(['A', 'Z', 'B']);

    $subs = iterator_to_array((new ErpCategoryLevelExporter(1))->rows(new ExportConfig()), false);
    expect($subs)->toHaveCount(1)
        ->and($subs[0])->toMatchArray(['catid' => 'Z001', 'catstatus' => 'Delete', 'maincatid' => 'Z', 'maincatname' => 'Z']);

    $sample = SampleTemplateBuilder::build('subcategories', null, null, null, true);
    expect($sample['columns'])->toBe(['CatId', 'CatName', 'CatStatus', 'SeqNo', 'MainCatId', 'MainCatName']);
    expect(iterator_to_array($sample['rows'], false)[0]['CatId'])->toBe('Z001');
    expect($a->exists)->toBeTrue();
});
