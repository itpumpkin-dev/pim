<?php

use App\Jobs\ExportLazadaProductsJob;
use App\Jobs\FillLazadaBulkEditJob;
use App\Models\JobTracker;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Lazada\LazadaBulkEditFiller;
use App\Services\Lazada\LazadaClient;
use App\Services\Lazada\LazadaProductListExporter;
use App\Services\Lazada\LazadaProductSyncService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * "Export สินค้า" for Lazada: Seller Center's own bulk-edit files, uploaded and filled with PIM's
 * data (LazadaBulkEditFiller) — only cells PIM has a different value for change; every hidden sheet
 * and the md5 column stay as Lazada wrote them.
 */
function lzShop(string $code = 'seller_101204176088', bool $withToken = false): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['code' => 'lazada'], ['name' => 'Lazada']);
    $tokenId = null;
    if ($withToken) {
        $app = MarketplaceApp::firstOrCreate(['platform' => 'lazada', 'environment' => 'live'], ['partner_id' => '100100', 'partner_key' => 'lz-secret']);
        $tokenId = MarketplaceToken::create([
            'marketplace_app_id' => $app->id, 'platform' => 'lazada', 'shop_id' => '101204176088', 'shop_name' => 'Texus', 'region' => 'TH',
            'access_token' => 'lz-access', 'refresh_token' => 'lz-refresh', 'access_token_expires_at' => now()->addDays(3),
            'refresh_token_expires_at' => now()->addDays(25), 'status' => MarketplaceToken::STATUS_ACTIVE,
        ])->id;
    }

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => $code, 'name' => 'Texus Lazada', 'is_active' => true, 'marketplace_token_id' => $tokenId]);
}

/**
 * A Seller Center bulk-edit file: the data sheet (headers in rows 1-4, data from row 5), its hidden
 * twin with each column's field key in row 3, and global_hide.
 *
 * @param  array<string, array{keys: list<string>, rows: list<list<string>>}>  $sheets  data sheet name => keys + data rows
 */
function lzFile(string $path, string $type, array $sheets): void
{
    $book = new Spreadsheet;
    $book->removeSheetByIndex(0);
    foreach ($sheets as $name => $sheet) {
        $data = new Worksheet($book, $name);
        $book->addSheet($data);
        $data->fromArray([$sheet['keys'], array_fill(0, count($sheet['keys']), 'ไม่บังคับการกรอกข้อมูล'), [], []], null, 'A1', true);
        foreach ($sheet['rows'] as $i => $row) {
            $row[] = md5(implode('', $row));
            foreach ($row as $c => $value) {
                $data->setCellValueExplicit([$c + 1, 5 + $i], $value, DataType::TYPE_STRING);
            }
        }
        $hidden = new Worksheet($book, $name === 'template' ? 'template_hide' : $name.'_hide');
        $book->addSheet($hidden);
        $hidden->fromArray([[], [], [...$sheet['keys'], 'md5key']], null, 'A1', true);
        $hidden->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    }
    $global = new Worksheet($book, 'global_hide');
    $book->addSheet($global);
    $global->fromArray([['version', 'excelActionType', 'requestActionType'], ['1.0.0', 'EXPORT', $type]]);
    $global->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    (new Xlsx($book))->save($path);
}

/** @return array<int, array<int, string|null>> the data sheet's rows from row 5 */
function lzRead(string $path, string $sheet = 'template'): array
{
    return array_slice(IOFactory::load($path)->getSheetByName($sheet)->toArray(null, false, false, false), 4);
}

function lzValues(array $overrides = []): array
{
    return array_merge([
        'name' => null, 'name_en' => null, 'price' => null, 'qty' => null, 'weight' => null, 'length' => null, 'width' => null,
        'height' => null, 'images' => [], 'brand' => null, 'attributes' => [],
    ], $overrides);
}

/** A filler whose PIM values and Lazada category attributes come from the given arrays. */
function lzFiller(SalesPlatformShop $shop, array $valuesBySku, array $categoryAttributes = []): LazadaBulkEditFiller
{
    foreach (array_keys($valuesBySku) as $sku) {
        Product::create(['sku' => $sku, 'type' => 'simple']);
    }
    $sync = Mockery::mock(LazadaProductSyncService::class);
    $sync->shouldReceive('rememberLookups')->andReturnSelf();
    $sync->shouldReceive('bulkEditValues')->andReturnUsing(fn (Product $p) => lzValues($valuesBySku[$p->sku]));
    $client = Mockery::mock(LazadaClient::class);
    $client->shouldReceive('getCategoryAttributes')->andReturn(['data' => $categoryAttributes]);

    return new LazadaBulkEditFiller($client, $sync, $shop);
}

const LZ_PRICESTOCK_KEYS = ['id', 'catId', 'title.th_TH', 'sku.skuId', 'sku.quantity', 'sku.price', 'sku.SellerSku'];

it('writes only the cells PIM has a different value for, keeping hidden sheets and the md5 column', function () {
    $path = tempnam(sys_get_temp_dir(), 'lz').'.xlsx';
    lzFile($path, 'pricestock', ['template' => ['keys' => LZ_PRICESTOCK_KEYS, 'rows' => [
        ['111', '12146', 'Saw', '9001', '5', '90.00', 'TX-A'],
        ['222', '12146', 'Drill', '9002', '7', '90.00', 'TX-B'],
        ['333', '12146', 'Other', '9003', '1', '10.00', 'NOT-IN-PIM'],
    ]]]);
    $before = lzRead($path);

    $result = lzFiller(lzShop(), [
        'TX-A' => ['price' => '120', 'qty' => '40', 'name' => 'New saw'],
        'TX-B' => ['price' => '90'],          // same as the file's 90.00
    ])->fill([$path => 'pricestock101204176088export1_x.xlsx'], ['price', 'name']);

    $after = lzRead($path);
    $book = IOFactory::load($path);
    unlink($path);

    expect($after[0][5])->toBe('120.00')             // price changed
        ->and($after[0][4])->toBe('5')               // stock not picked — left alone
        ->and($after[0][2])->toBe('Saw')             // a SKU file's title is only shown — names go through basic
        ->and($after[0][7])->toBe($before[0][7])     // md5 untouched, so Lazada sees the row changed
        ->and($after[1])->toBe($before[1])           // same value — untouched
        ->and($after[2])->toBe($before[2])
        ->and($book->getSheetByName('template_hide')->getSheetState())->toBe(Worksheet::SHEETSTATE_HIDDEN)
        ->and($book->getSheetByName('global_hide')->getCell('C2')->getValue())->toBe('pricestock')
        ->and($result)->toMatchArray(['rows' => 3, 'changed_rows' => 1, 'changed_cells' => 1, 'unmatched_rows' => 1])
        ->and(implode("\n", $result['warnings']))->toContain('NOT-IN-PIM');
});

it('fills product-level files through the SKUs of the other files, and attributes as the dropdown shows them', function () {
    $dir = sys_get_temp_dir().'/lz'.uniqid();
    mkdir($dir);
    lzFile("{$dir}/pricestock.xlsx", 'pricestock', ['template' => ['keys' => LZ_PRICESTOCK_KEYS, 'rows' => [
        ['111', '12146', 'Saw', '9001', '5', '90.00', 'TX-A'],
        ['222', '12146', 'Kit', '9002', '5', '90.00', 'TX-B1'],
        ['222', '12146', 'Kit', '9003', '5', '90.00', 'TX-B2'],
    ]]]);
    lzFile("{$dir}/basic.xlsx", 'basic', ['template' => ['keys' => ['id', 'catId', 'title.th_TH', 'title.en_TH', 'description'], 'rows' => [
        ['111', '12146', 'Old saw name', '', '<p>old</p>'],
        ['222', '12146', 'Kit', '', ''],
    ]]]);
    lzFile("{$dir}/attribute.xlsx", 'attribute', ['เลื่อย' => ['keys' => ['id', 'catId', 'title.th_TH', 'catProperty.p-20000', 'catProperty.p-30600', 'catProperty.p-40387'], 'rows' => [
        ['111', '12146', 'Old saw name', 'No Brand', '', 'ประเทศไทย'],
    ]]]);

    $result = lzFiller(lzShop(), [
        'TX-A' => ['name' => 'เลื่อยใหม่', 'name_en' => 'New saw', 'brand' => 'TEXUS BULL - เท็กซัส บูล', 'attributes' => [
            'description' => ['value' => '<p>new</p>', 'label' => null, 'wire_value' => '<p>new</p>', 'attribute_type' => 'normal'],
            'style' => ['value' => '258', 'label' => 'Glamour', 'wire_value' => 'Glamour', 'attribute_type' => 'normal'],
            'country_origin_hb' => ['value' => '9999', 'label' => 'Atlantis', 'wire_value' => 'Atlantis', 'attribute_type' => 'normal'],
        ]],
        'TX-B1' => ['name' => 'should not be used'],
        'TX-B2' => ['name' => 'should not be used'],
    ], [
        ['id' => 30600, 'name' => 'style', 'input_type' => 'singleSelect', 'options' => [['id' => 258, 'name' => 'เสน่ห์', 'en_name' => 'Glamour']]],
        ['id' => 40387, 'name' => 'country_origin_hb', 'input_type' => 'singleSelect', 'options' => [['id' => 1, 'name' => 'ประเทศไทย', 'en_name' => 'Thailand']]],
    ])->fill([
        "{$dir}/pricestock.xlsx" => 'pricestock.xlsx',
        "{$dir}/basic.xlsx" => 'basic.xlsx',
        "{$dir}/attribute.xlsx" => 'attribute.xlsx',
    ], ['name', 'description', 'attributes']);

    $basic = lzRead("{$dir}/basic.xlsx");
    $attribute = lzRead("{$dir}/attribute.xlsx", 'เลื่อย');
    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);

    expect(array_slice($basic[0], 2, 3))->toBe(['เลื่อยใหม่', 'New saw', '<p>new</p>'])
        ->and($basic[1][2])->toBe('Kit')                         // 2 SKUs — product-level fields left alone
        ->and(array_slice($attribute[0], 3, 3))->toBe(['TEXUS BULL - เท็กซัส บูล', 'เสน่ห์', 'ประเทศไทย']) // not an option → kept
        ->and(implode("\n", $result['warnings']))->toContain('has 2 SKUs');
});

it('refuses a file of another Lazada seller', function () {
    $path = tempnam(sys_get_temp_dir(), 'lz').'.xlsx';
    lzFile($path, 'pricestock', ['template' => ['keys' => LZ_PRICESTOCK_KEYS, 'rows' => []]]);

    expect(fn () => lzFiller(lzShop(), [])->fill([$path => 'pricestock999export1_x.xlsx'], ['price']))
        ->toThrow(RuntimeException::class, 'belongs to Lazada seller 999');
    unlink($path);
});

it('refuses a workbook that is not a Seller Center bulk-edit export', function () {
    $path = tempnam(sys_get_temp_dir(), 'lz').'.xlsx';
    (new Xlsx(new Spreadsheet))->save($path);

    expect(fn () => lzFiller(lzShop(), [])->fill([$path => 'mine.xlsx'], ['price']))
        ->toThrow(RuntimeException::class, 'not a Lazada Seller Center bulk-edit export');
    unlink($path);
});

it('stores the uploaded files, unzipping a zip, and queues the fill', function () {
    Storage::fake('local');
    Queue::fake();
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'marketplace', 'action' => 'list_marketplace', 'granted' => true]);
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
    $shop = lzShop(withToken: true);

    $zipPath = tempnam(sys_get_temp_dir(), 'lzz');
    $zip = new ZipArchive;
    $zip->open($zipPath, ZipArchive::OVERWRITE);
    $zip->addFromString('folder/basic101204176088export1_x.xlsx', 'x');
    $zip->addFromString('notes.txt', 'ignored');
    $zip->close();

    $this->post('/catalog/marketplace/export/lazada', [
        'shop_id' => $shop->id,
        'groups' => ['name', 'price'],
        'files' => [
            UploadedFile::fake()->createWithContent('pricestock101204176088export2_y.xlsx', 'y'),
            UploadedFile::fake()->createWithContent('basic101204176088export1_x.xlsx', 'x'), // also in the zip
            new UploadedFile($zipPath, 'files.zip', 'application/zip', null, true),
        ],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $tracker = JobTracker::where('config_code', 'lazada_bulk_edit_fill')->sole();
    expect(collect(Storage::disk('local')->files("exports/{$tracker->id}/source"))->map(fn ($f) => basename($f))->sort()->values()->all())
        ->toBe(['basic101204176088export1_x.xlsx', 'pricestock101204176088export2_y.xlsx']);
    Queue::assertPushed(FillLazadaBulkEditJob::class, fn ($job) => $job->jobTrackerId === $tracker->id && $job->shopId === $shop->id && $job->groups === ['name', 'price']);
    @unlink($zipPath);
});

it('exports the shop\'s products as they are on Lazada, one row per SKU, attributes on their own sheet', function () {
    Product::create(['sku' => 'TX-A', 'type' => 'simple']);
    $page = fn (array $products) => ['data' => ['total_products' => 2, 'products' => $products]];
    $client = Mockery::mock(LazadaClient::class);
    $client->shouldReceive('getProducts')->with('live', 0, 50, 'saw')->once()->andReturn($page([
        [
            'item_id' => 111, 'status' => 'Active', 'primary_category' => 12146, 'created_time' => '1786007339116', 'updated_time' => '1796349041104',
            'images' => ['https://img/1.jpg', 'https://img/2.jpg'],
            'attributes' => ['name' => 'เลื่อย', 'brand' => 'TEXUS', 'description' => '<p>Line 1</p><p>A &amp; B</p>', 'power' => '150'],
            'skus' => [
                ['SkuId' => 9001, 'SellerSku' => 'TX-A', 'ShopSku' => '111_TH-9001', 'Status' => 'active', 'price' => 630, 'special_price' => 542, 'quantity' => 100,
                    'sellableStock' => 98, 'package_weight' => '1.0', 'package_length' => '35.0', 'package_width' => '11.0', 'package_height' => '15.0',
                    'saleProp' => ['color_family' => 'Red'], 'Images' => [], 'Url' => 'https://www.lazada.co.th/products/x'],
                ['SkuId' => 9002, 'SellerSku' => 'TX-B', 'Status' => 'inactive', 'price' => 700, 'quantity' => 0],
            ],
        ],
    ]));

    $path = tempnam(sys_get_temp_dir(), 'lzl').'.xlsx';
    $result = (new LazadaProductListExporter)->write($client, 'live', 'saw', $path);
    $book = IOFactory::load($path);
    unlink($path);

    $rows = $book->getSheet(0)->toArray(null, false, false, false);
    $attributes = $book->getSheet(1)->toArray(null, false, false, false);
    expect($result)->toBe(['items' => 1, 'skus' => 2])
        ->and(count($rows))->toBe(3)
        ->and(array_slice($rows[1], 0, 20))->toEqual([
            '111', 'Active', '12146', null, 'เลื่อย', 'TEXUS', '9001', 'TX-A', '111_TH-9001', 'active', 'color_family: Red',
            630, 542, 100, 98, 1, 35, 11, 15, $rows[1][19],
        ])
        ->and($rows[1][19])->toBe(__('Yes'))                 // TX-A is a PIM product
        ->and($rows[2][19])->toBe(__('No'))
        ->and($rows[1][20])->toBe('https://img/1.jpg')
        ->and($rows[1][21])->toBe('https://img/2.jpg')
        ->and($rows[1][23])->toBe('2026-08-06 16:08')
        ->and($rows[1][25])->toBe("Line 1\nA & B")
        ->and(array_slice($attributes, 1))->toBe([['111', 'TX-A', 'เลื่อย', null, 'power', '150']]);
});

it('queues the Lazada product list export', function () {
    Queue::fake();
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'marketplace', 'action' => 'list_marketplace', 'granted' => true]);
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
    $shop = lzShop(withToken: true);

    $this->post('/catalog/marketplace/export/lazada/products', ['shop_id' => $shop->id, 'filter' => 'nope'])->assertSessionHasErrors('filter');
    $this->post('/catalog/marketplace/export/lazada/products', ['shop_id' => $shop->id, 'filter' => 'live', 'search' => '  saw '])
        ->assertSessionHasNoErrors()->assertRedirect();

    $tracker = JobTracker::where('config_code', 'lazada_product_export')->sole();
    Queue::assertPushed(ExportLazadaProductsJob::class, fn ($job) => $job->jobTrackerId === $tracker->id && $job->shopId === $shop->id
        && $job->filter === 'live' && $job->search === 'saw');
});
