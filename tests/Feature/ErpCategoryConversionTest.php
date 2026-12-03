<?php

use App\Jobs\ProcessImportJob;
use App\Models\Category;
use App\Models\ImportConfig;
use App\Models\Locale;
use App\Models\User;
use App\Services\ImportExport\ErpCategoryConverter;
use App\Services\ImportExport\SpreadsheetWriter;
use Illuminate\Support\Facades\Storage;

/**
 * ERP category master (flat MainCat/Cat/SubCat rows) → categories import file.
 * "อิงตาม MASTER": where the file contradicts itself the system's category
 * wins, unknown contradictory codes are skipped, consistent renames / moves
 * only apply when ticked.
 */
function erpFile(array $rows): string
{
    $headers = ['MainCatId', 'MainCatName', 'CatId', 'CatName', 'SubCatId', 'SubCatName'];
    $path = sys_get_temp_dir().'/erp_cat_test_'.uniqid().'.xlsx';
    SpreadsheetWriter::write($path, 'xlsx', $headers, array_map(fn ($r) => array_combine($headers, $r), $rows));

    return $path;
}

beforeEach(function () {
    Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true]);
    app()->setLocale('th');
    $root = Category::create(['code' => 'q', 'name' => 'ปั๊ม']);
    $sub = Category::create(['code' => 'q001', 'name' => 'ปั้มจุ่ม', 'parent_id' => $root->id]);
    Category::create(['code' => 'q001001', 'name' => 'ปั้มจุ่มดูดน้ำดี', 'parent_id' => $sub->id]);
    $sub2 = Category::create(['code' => 'q002', 'name' => 'ปั้มแช่', 'parent_id' => $root->id]);
    Category::create(['code' => 'q002001', 'name' => 'ปั๊มแช่ดูดน้ำดี  20 โวลต์', 'parent_id' => $sub2->id]);
    Category::create(['code' => 'q002002', 'name' => 'เก่า', 'parent_id' => $sub2->id]);
});

it('resolves contradictions from the master, skips unknown ones and offers consistent changes', function () {
    $path = erpFile([
        ['Q', 'ปั๊ม', 'Q001', 'ปั้มจุ่ม', 'Q001001', 'ปั้มจุ่มดูดน้ำดี'],
        ['Q', 'ปั๊ม', 'Q001', 'ปั้มน้ำหอยโข่ง', 'Q001001', 'ปั้มน้ำหอยโข่ง'],   // existing code, two names → master
        ['Q', 'ปั๊ม', 'Q002', 'ปั้มแช่', 'Q002001', 'ปั๊มแช่ดูดน้ำดี 20 โวลต์'], // only spacing differs → same
        ['Q', 'ปั๊ม', 'Q002', 'ปั้มแช่', 'Q002002', 'ใหม่'],                      // consistent rename
        ['Q', 'ปั๊ม', 'Q002', 'ปั้มแช่', 'Q001002', 'ย้ายมา'],                   // new, under q002 (prefix off but consistent)
        ['Q', 'ปั๊ม', 'Q003', 'ใหม่ A', 'Q003001', 'ก'],
        ['Q', 'ปั๊ม', 'Q003', 'ใหม่ B', 'Q003001', 'ก'],                          // new code, two names → skipped (+ child)
        ['Q', 'ปั๊ม', 'Q002', 'ปั้มแช่', 'T0est01', 'ทดสอบ'],                    // not a letter + digits code
    ]);

    $a = (new ErpCategoryConverter)->analyze($path, 'th');
    $byCode = collect($a['items'])->keyBy('code');

    expect($byCode['q001']['name'])->toBe('ปั้มจุ่ม')
        ->and($byCode['q001']['resolved'])->not->toBeNull()
        ->and($byCode['q001001']['name'])->toBe('ปั้มจุ่มดูดน้ำดี')
        ->and($byCode['q002001']['status'])->toBe('same')
        ->and($byCode['q002002']['status'])->toBe('rename')
        ->and($byCode['q002002']['old_name'])->toBe('เก่า')
        ->and($byCode['q001002']['status'])->toBe('new')
        ->and($byCode['q001002']['parent_code'])->toBe('q002')
        ->and($byCode->has('q003'))->toBeFalse()
        ->and($byCode->has('q003001'))->toBeFalse()
        ->and(collect($a['skipped'])->pluck('code')->sort()->values()->all())->toBe(['q003', 'q003001', 't0est01']);

    // unticked rename keeps the system's name; ticked one takes the file's
    $converter = new ErpCategoryConverter;
    $keep = collect($converter->importRows($a, [], 'th'))->keyBy('code');
    $take = collect($converter->importRows($a, ['q002002'], 'th'))->keyBy('code');
    expect($keep['q002002']['name'])->toBe('เก่า')
        ->and($take['q002002']['name'])->toBe('ใหม่')
        ->and($keep->keys()->first())->toBe('q'); // parents first
});

it('imports an ERP-layout file through the regular import job', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $path = erpFile([
        ['Q', 'ปั๊ม', 'Q002', 'ปั้มแช่', 'Q002002', 'ใหม่'],               // consistent rename → applied
        ['Q', 'ปั๊ม', 'Q001', 'ปั้มจุ่ม', 'Q001001', 'ปั้มจุ่มดูดน้ำดี'],
        ['Q', 'ปั๊ม', 'Q001', 'ปั้มน้ำหอยโข่ง', 'Q001001', 'ปั้มน้ำหอยโข่ง'], // contradiction → master
        ['Q', 'ปั๊ม', 'Q005', 'หมวดใหม่', 'Q005001', 'กลุ่มใหม่'],
        ['Q', 'ปั๊ม', 'Q006', 'A', 'Q006001', 'x'],
        ['Q', 'ปั๊ม', 'Q006', 'B', 'Q006001', 'x'],                         // unknown contradiction → skipped
    ]);
    Storage::disk('local')->put('imports/erp.xlsx', file_get_contents($path));

    $config = ImportConfig::create([
        'code' => 'categories_erp_test', 'type' => 'categories', 'file_format' => 'xlsx', 'field_separator' => ',',
        'action' => 'create_update', 'validation_strategy' => 'skip_errors', 'ai_translate' => false,
        'source_locale' => 'th', 'allowed_errors' => 0, 'source_file_path' => 'imports/erp.xlsx',
    ]);
    $tracker = App\Models\JobTracker::create([
        'job_type' => 'import', 'entity_type' => 'categories', 'config_code' => $config->code,
        'import_config_id' => $config->id, 'status' => 'pending', 'user_id' => $user->id,
    ]);

    (new ProcessImportJob($tracker->id))->handle();
    $tracker->refresh();

    $name = fn (string $code) => Category::where('code', $code)->first()?->name;
    expect($tracker->status)->toBe('completed')
        ->and($name('q002002'))->toBe('ใหม่')
        ->and($name('q001'))->toBe('ปั้มจุ่ม')
        ->and($name('q001001'))->toBe('ปั้มจุ่มดูดน้ำดี')
        ->and($name('q005001'))->toBe('กลุ่มใหม่')
        ->and(Category::where('code', 'q005001')->first()->parent->code)->toBe('q005')
        ->and(Category::where('code', 'q006')->exists())->toBeFalse()
        ->and($tracker->total_records_skipped)->toBe(2) // q006 + its child q006001
        ->and(json_encode($tracker->error_log, JSON_UNESCAPED_UNICODE))->toContain('q006');
});
