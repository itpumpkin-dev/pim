<?php

use App\Jobs\ExportTikTokProductsJob;
use App\Jobs\FillTikTokBulkEditJob;
use App\Models\JobTracker;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\TikTok\TikTokBulkEditFiller;
use App\Services\TikTok\TikTokClient;
use App\Services\TikTok\TikTokProductListExporter;
use App\Services\TikTok\TikTokProductSyncService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

/**
 * "Export สินค้า" for TikTok Shop: Seller Center's own batch-edit files, uploaded and filled with
 * PIM's data (TikTokBulkEditFiller), and the shop's products as a plain xlsx to look at
 * (TikTokProductListExporter).
 */
function ttShop(): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['code' => 'tiktok'], ['name' => 'TikTok']);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'Pumpkin TikTok', 'is_active' => true]);
}

/**
 * A Seller Center batch-edit file: "Template" (keys in row 1, version / type / unit in row 2, data
 * from row 6), HiddenStyle (Mandatory / Optional / Forbid per category and column) and Brand.
 *
 * @param  array<string, array<int, string>>  $styles  category => column index => style
 * @param  array<string, string>  $validations  column letter => "decimal:30:5000000" / "textLength:25:255"
 */
function ttFile(string $path, string $type, array $keys, array $rows, array $styles = [], array $brands = [], array $validations = []): void
{
    $book = new Spreadsheet;
    $template = $book->getActiveSheet()->setTitle('Template');
    $template->fromArray([$keys, ['V4', $type, 'metric'], $keys, [], []], null, 'A1', true);
    foreach ($rows as $i => $row) {
        foreach ($row as $c => $value) {
            $template->setCellValueExplicit([$c + 1, 6 + $i], $value, DataType::TYPE_STRING);
        }
    }
    foreach ($validations as $column => $rule) {
        [$kind, $min, $max] = explode(':', $rule);
        $validation = $template->getCell("{$column}6")->getDataValidation();
        $validation->setType($kind)->setOperator(DataValidation::OPERATOR_BETWEEN)->setFormula1($min)->setFormula2($max)
            ->setShowErrorMessage(true)->setError("{$column} must be {$min}–{$max}");
        $template->setDataValidation("{$column}6:{$column}100", $validation);
    }
    $style = new Worksheet($book, 'HiddenStyle');
    $book->addSheet($style);
    $r = 1;
    foreach ($styles as $category => $columns) {
        $style->setCellValue([1, $r], $category);
        foreach ($columns as $c => $value) {
            $style->setCellValue([$c + 1, $r], $value);
        }
        $r++;
    }
    $style->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    if ($brands !== []) {
        $brand = new Worksheet($book, 'Brand');
        $book->addSheet($brand);
        $brand->fromArray([[], ...$brands], null, 'A1', true);
        $brand->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    }
    $config = new Worksheet($book, 'TemplateConfig');
    $book->addSheet($config);
    $config->fromArray([$keys, ['V4', $type], [], [], [], ['', '{"main_locale":""}']]);
    $config->setSheetState(Worksheet::SHEETSTATE_HIDDEN);
    (new Xlsx($book))->save($path);
}

/** @return array<int, array<int, string|null>> the Template rows from row 6 */
function ttRead(string $path): array
{
    return array_slice(IOFactory::load($path)->getSheetByName('Template')->toArray(null, false, false, false), 5);
}

function ttValues(array $overrides = []): array
{
    return array_merge([
        'name' => null, 'description' => null, 'price' => null, 'qty' => null, 'weight' => null, 'length' => null, 'width' => null,
        'height' => null, 'images' => [], 'brand_id' => null, 'attributes' => [],
    ], $overrides);
}

/**
 * A filler whose PIM values come from $valuesBySku (keys: PIM SKUs; a 'parent:<sku>' key makes a
 * parent product and the listed SKUs its variants) and whose TikTok client knows $apiSkus.
 */
function ttFiller(SalesPlatformShop $shop, array $valuesBySku, array $apiSkus = [], ?Throwable $productError = null): TikTokBulkEditFiller
{
    $parents = [];
    foreach ($valuesBySku as $sku => $values) {
        if (str_starts_with($sku, 'parent:')) {
            $parent = Product::create(['sku' => substr($sku, 7), 'type' => 'configurable']);
            foreach ($values['variants'] as $variant) {
                $parents[$variant] = $parent->id;
            }
        }
    }
    foreach ($valuesBySku as $sku => $values) {
        if (! str_starts_with($sku, 'parent:')) {
            Product::create(['sku' => $sku, 'type' => 'simple', 'parent_id' => $parents[$sku] ?? null]);
        }
    }
    $sync = Mockery::mock(TikTokProductSyncService::class);
    $sync->shouldReceive('rememberLookups')->andReturnSelf();
    $sync->shouldReceive('bulkEditValues')->andReturnUsing(fn (Product $p) => ttValues($valuesBySku[$p->sku] ?? $valuesBySku['parent:'.$p->sku] ?? []));
    $client = Mockery::mock(TikTokClient::class);
    $client->shouldReceive('getProduct')->andReturnUsing(function (string $id) use ($apiSkus, $productError) {
        if ($productError) {
            throw $productError;
        }

        return ['data' => ['skus' => collect($apiSkus[$id] ?? [])->map(fn ($seller, $skuId) => ['id' => (string) $skuId, 'seller_sku' => $seller])->values()->all()]];
    });

    return new TikTokBulkEditFiller($client, $sync, $shop);
}

const TT_SALES_KEYS = ['product_id', 'category', 'product_name', 'sku_id', 'variation_value', 'price', 'quantity', 'seller_sku'];

it('fills price and stock where PIM differs, within the file\'s own rules, keeping the hidden sheets', function () {
    $path = tempnam(sys_get_temp_dir(), 'tt').'.xlsx';
    ttFile($path, 'Sales_Information', TT_SALES_KEYS, [
        ['111', 'คีม (883592)', 'Pliers', '9001', '6 นิ้ว', '1920', '0', 'P-1'],
        ['222', 'คีม (883592)', 'Hammer', '9002', '1 LB', '396', '100', 'P-2'],
        ['333', 'คีม (883592)', 'Saw', '9003', '', '500', '5', 'P-3'],
        ['444', 'คีม (883592)', 'Other', '9004', '', '50', '5', 'NOT-IN-PIM'],
    ], validations: ['F' => 'decimal:30:5000000']);

    $result = ttFiller(ttShop(), [
        'P-1' => ['price' => '2100.00', 'qty' => '33', 'name' => 'A brand new name for pliers'],
        'P-2' => ['price' => '396', 'qty' => '100'],     // the same
        'P-3' => ['price' => '10'],                      // below TikTok's 30
    ], ['111' => ['9001' => 'P-1']])->fill([$path => 'sales.xlsx'], ['price', 'stock', 'name']);

    $rows = ttRead($path);
    $book = IOFactory::load($path);
    unlink($path);

    expect($rows[0][5])->toBe('2100')
        ->and($rows[0][6])->toBe('33')
        ->and($rows[0][2])->toBe('Pliers')                 // names are read-only in a sales file
        ->and($rows[1][5])->toBe('396')
        ->and($rows[2][5])->toBe('500')                    // 10 is refused by the file's rule — kept
        ->and($rows[3][5])->toBe('50')
        ->and($book->getSheetByName('HiddenStyle')->getSheetState())->toBe(Worksheet::SHEETSTATE_HIDDEN)
        ->and($book->getSheetByName('TemplateConfig')->getCell('B6')->getValue())->toBe('{"main_locale":""}')
        ->and($result)->toMatchArray(['rows' => 4, 'changed_rows' => 1, 'changed_cells' => 2, 'unmatched_rows' => 1])
        ->and(implode("\n", $result['warnings']))->toContain('row 8 price', 'NOT-IN-PIM')
        ->and(implode("\n", $result['warnings']))->toContain('30–5000000');
});

it('fills product rows through the sales file\'s SKUs: one SKU, or the PIM parent of all of them', function () {
    $dir = sys_get_temp_dir().'/tt'.uniqid();
    mkdir($dir);
    ttFile("{$dir}/sales.xlsx", 'Sales_Information', TT_SALES_KEYS, [
        ['111', 'คีม (883592)', 'Pliers', '9001', '', '100', '1', 'P-1'],
        ['222', 'ค้อน (883336)', 'Hammer', '9002', 'S', '100', '1', 'H-S'],
        ['222', 'ค้อน (883336)', 'Hammer', '9003', 'L', '100', '1', 'H-L'],
        ['333', 'คีม (883592)', 'Mixed', '9004', 'A', '100', '1', 'X-A'],
        ['333', 'คีม (883592)', 'Mixed', '9005', 'B', '100', '1', 'X-B'],
    ]);
    ttFile("{$dir}/basic.xlsx", 'Basic_Information', ['product_id', 'category', 'brand', 'product_name', 'product_status', 'product_description'], [
        ['111', 'คีม (883592)', 'ไม่มีแบรนด์', 'Pliers', 'วางขายอยู่(1)', '<p>old</p>'],
        ['222', 'ค้อน (883336)', 'ไม่มีแบรนด์', 'Hammer', 'วางขายอยู่(1)', '<p>old</p>'],
        ['333', 'คีม (883592)', 'ไม่มีแบรนด์', 'Mixed', 'วางขายอยู่(1)', '<p>old</p>'],
    ], styles: ['ค้อน (883336)' => [2 => 'Forbid']], brands: [
        ['คีม (883592)', 'ไม่มีแบรนด์'], ['คีม (883592)', 'pumpkin (7032166665970288386)'], ['ค้อน (883336)', 'pumpkin (7032166665970288386)'],
    ], validations: ['D' => 'textLength:25:255']);

    $result = ttFiller(ttShop(), [
        'P-1' => ['name' => 'PUMPKIN cable cutting pliers VDE 1000V', 'brand_id' => '7032166665970288386', 'description' => '<p>new</p>'],
        'parent:HAMMER' => ['variants' => ['H-S', 'H-L'], 'name' => 'PUMPKIN urethane dead blow hammer', 'brand_id' => '7032166665970288386'],
        'H-S' => ['name' => 'not this one — a variant'],
        'H-L' => [],
        'X-A' => ['name' => 'variant without a common parent'],
        'X-B' => [],
    ], ['111' => ['9001' => 'P-1']])->fill([
        "{$dir}/sales.xlsx" => 'sales.xlsx',
        "{$dir}/basic.xlsx" => 'basic.xlsx',
    ], ['name', 'attributes']);

    $basic = ttRead("{$dir}/basic.xlsx");
    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);

    expect(array_slice($basic[0], 2, 4))->toBe(['pumpkin (7032166665970288386)', 'PUMPKIN cable cutting pliers VDE 1000V', 'วางขายอยู่(1)', '<p>old</p>'])
        ->and(array_slice($basic[1], 2, 2))->toBe(['ไม่มีแบรนด์', 'PUMPKIN urethane dead blow hammer']) // the parent's name; brand Forbid for ค้อน
        ->and($basic[2][3])->toBe('Mixed')
        ->and(implode("\n", $result['warnings']))->toContain('TikTok product 333 has 2 SKUs that are not variants of one PIM product');
});

it('converts PIM\'s kilograms to the grams of a metric shipping file, finding SKUs through TikTok', function () {
    $path = tempnam(sys_get_temp_dir(), 'tt').'.xlsx';
    ttFile($path, 'Shipping_Information', ['product_id', 'category', 'product_name', 'sku_id', 'variation_value', 'parcel_weight', 'parcel_length', 'parcel_width', 'parcel_height', 'cod'], [
        ['111', 'คีม (883592)', 'Pliers', '9001', '', '800', '32', '11', '4', 'Y'],
    ]);

    $result = ttFiller(ttShop(), ['P-1' => ['weight' => '1.25', 'length' => '32.00', 'width' => '12.5', 'height' => '4']], ['111' => ['9001' => 'P-1']])
        ->fill([$path => 'shipping.xlsx'], ['package']);
    $rows = ttRead($path);
    unlink($path);

    expect(array_slice($rows[0], 5, 4))->toBe(['1250', '32', '12.5', '4'])
        ->and($result['changed_cells'])->toBe(2);
});

it('refuses files of another TikTok shop', function () {
    $path = tempnam(sys_get_temp_dir(), 'tt').'.xlsx';
    ttFile($path, 'Sales_Information', TT_SALES_KEYS, [['111', 'คีม (883592)', 'Pliers', '9001', '', '100', '1', 'P-1']]);

    expect(fn () => ttFiller(ttShop(), [], productError: new RuntimeException('Permission Denied', 12052048))->fill([$path => 'sales.xlsx'], ['price']))
        ->toThrow(RuntimeException::class, 'these products belong to another TikTok shop');
    unlink($path);
});

it('leaves a file without product rows as it is', function () {
    $path = tempnam(sys_get_temp_dir(), 'tt').'.xlsx';
    ttFile($path, 'Sales_Information', TT_SALES_KEYS, []);

    $result = ttFiller(ttShop(), [])->fill([$path => 'sales.xlsx'], ['price']);
    unlink($path);

    expect($result['rows'])->toBe(0)->and($result['changed_cells'])->toBe(0);
});

it('refuses a workbook that is not a Seller Center batch edit file', function () {
    $path = tempnam(sys_get_temp_dir(), 'tt').'.xlsx';
    (new Xlsx(new Spreadsheet))->save($path);

    expect(fn () => ttFiller(ttShop(), [])->fill([$path => 'mine.xlsx'], ['price']))
        ->toThrow(RuntimeException::class, 'not a TikTok Shop Seller Center batch edit file');
    unlink($path);
});

it('exports the shop\'s products as they are on TikTok, one row per SKU, deleted ones left out', function () {
    Product::create(['sku' => 'P-1', 'type' => 'simple']);
    $client = Mockery::mock(TikTokClient::class);
    $client->shouldReceive('searchProducts')->with([], 100, null)->once()->andReturn(['data' => ['total_count' => 2, 'next_page_token' => '', 'products' => [
        ['id' => '111', 'status' => 'ACTIVATE', 'title' => 'Pliers', 'create_time' => 1762400556, 'update_time' => 1762400556, 'skus' => [
            ['id' => '9001', 'seller_sku' => 'P-1', 'price' => ['tax_exclusive_price' => '1920'], 'inventory' => [['quantity' => 3], ['quantity' => 4]], 'status_info' => ['status' => 'NORMAL']],
            ['id' => '9002', 'seller_sku' => 'P-2', 'price' => ['tax_exclusive_price' => '2720'], 'inventory' => [['quantity' => 0]]],
        ]],
        ['id' => '222', 'status' => 'DELETED', 'title' => 'Gone', 'skus' => [['id' => '9003', 'seller_sku' => 'P-3']]],
    ]]]);

    $path = tempnam(sys_get_temp_dir(), 'ttl').'.xlsx';
    $result = (new TikTokProductListExporter)->write($client, 'all', [], false, $path);
    $rows = IOFactory::load($path)->getSheet(0)->toArray(null, false, false, false);
    unlink($path);

    expect($result)->toBe(['items' => 1, 'skus' => 2])
        ->and(count($rows))->toBe(3)
        ->and(array_slice($rows[1], 0, 10))->toEqual(['111', 'ACTIVATE', 'Pliers', '9001', 'P-1', 'NORMAL', 1920, 7, __('Yes'), '2025-11-06 10:42'])
        ->and($rows[2][8])->toBe(__('No'));
});

it('queues the TikTok exports: the product list and the fill of uploaded files', function () {
    Storage::fake('local');
    Queue::fake();
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'marketplace', 'action' => 'list_marketplace', 'granted' => true]);
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    $this->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
    $shop = ttShop();

    // no token yet: refused before anything is queued
    $this->post('/catalog/marketplace/export/tiktok/products', ['shop_id' => $shop->id, 'filter' => 'all'])->assertSessionHas('error');
    Queue::assertNothingPushed();

    $token = MarketplaceToken::create([
        'marketplace_app_id' => MarketplaceApp::firstOrCreate(['platform' => 'tiktok', 'environment' => 'live'], ['partner_id' => 'tt-app', 'partner_key' => 'tt-secret'])->id,
        'platform' => 'tiktok', 'shop_id' => 'THLC123', 'shop_name' => 'Pumpkin', 'region' => 'TH', 'access_token' => 'tt-access', 'refresh_token' => 'tt-refresh',
        'access_token_expires_at' => now()->addDays(3), 'refresh_token_expires_at' => now()->addDays(25), 'status' => MarketplaceToken::STATUS_ACTIVE,
        'meta' => ['shops' => [['id' => 'THLC123', 'cipher' => 'cipher', 'region' => 'TH']]],
    ]);
    $shop->update(['marketplace_token_id' => $token->id]);
    expect($shop->fresh()->tiktokCredentials())->not->toBeNull();

    // TikTok's search takes at most 100 seller SKUs
    $this->post('/catalog/marketplace/export/tiktok/products', ['shop_id' => $shop->id, 'filter' => 'all', 'skus' => implode(',', array_map(fn ($i) => "S-{$i}", range(1, 101)))])
        ->assertSessionHasErrors('skus');
    expect(JobTracker::where('config_code', 'tiktok_product_export')->count())->toBe(0);

    $this->post('/catalog/marketplace/export/tiktok/products', ['shop_id' => $shop->id, 'filter' => 'ACTIVATE', 'skus' => ' P-1, P-2  P-1', 'details' => true])
        ->assertSessionHasNoErrors()->assertRedirect();
    $this->post('/catalog/marketplace/export/tiktok', [
        'shop_id' => $shop->id,
        'groups' => ['price'],
        'files' => [UploadedFile::fake()->createWithContent('Tiktoksellercenter_batchedit_sales_information_template.xlsx', 'x')],
    ])->assertSessionHasNoErrors()->assertRedirect();

    $list = JobTracker::where('config_code', 'tiktok_product_export')->sole();
    $fill = JobTracker::where('config_code', 'tiktok_bulk_edit_fill')->sole();
    Queue::assertPushed(ExportTikTokProductsJob::class, fn ($job) => $job->jobTrackerId === $list->id && $job->filter === 'ACTIVATE'
        && $job->sellerSkus === ['P-1', 'P-2'] && $job->details === true);
    Queue::assertPushed(FillTikTokBulkEditJob::class, fn ($job) => $job->jobTrackerId === $fill->id && $job->groups === ['price']);
    expect(Storage::disk('local')->files("exports/{$fill->id}/source"))->toHaveCount(1);
});
