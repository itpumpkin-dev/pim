<?php

use App\Jobs\ExportShopeeProductsJob;
use App\Models\JobTracker;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeCategory;
use App\Models\User;
use App\Services\Shopee\ShopeeClient;
use App\Services\Shopee\ShopeeCredentials;
use App\Services\Shopee\ShopeeMassUpdateExporter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/**
 * "Export สินค้า" for Shopee: a shop's live products as Seller Center's Mass Update xlsx files
 * (ShopeeMassUpdateExporter) — the same keys, header rows and row-2 hash as Shopee's own download.
 */
function sxUser(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'marketplace', 'action' => 'list_marketplace', 'granted' => true]);
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function sxShop(bool $withToken = true): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['code' => 'shopee'], ['name' => 'Shopee']);
    $tokenId = null;
    if ($withToken) {
        $app = MarketplaceApp::firstOrCreate(['platform' => 'shopee', 'environment' => 'live'], ['partner_id' => '2001', 'partner_key' => 'sp-key-live']);
        $tokenId = MarketplaceToken::create([
            'marketplace_app_id' => $app->id, 'platform' => 'shopee', 'shop_id' => '1867232502', 'shop_name' => 'Pump', 'region' => 'TH',
            'access_token' => 'sp-access', 'refresh_token' => 'sp-refresh', 'access_token_expires_at' => now()->addHours(3),
            'refresh_token_expires_at' => now()->addDays(25), 'status' => MarketplaceToken::STATUS_ACTIVE,
        ])->id;
    }

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'Pump Shop', 'is_active' => true, 'marketplace_token_id' => $tokenId]);
}

/** Two items: one with a model (variation) and an image per option, one without models. */
function sxFakeShopee(): void
{
    $item = fn (int $id, string $name, bool $hasModel, array $extra = []) => array_merge([
        'item_id' => $id, 'category_id' => 101192, 'item_name' => $name, 'description' => "Line 1\nLine 2", 'item_sku' => $hasModel ? '' : 'P-'.$id,
        'image' => ['image_url_list' => ['https://cf.shopee.co.th/file/cover', 'https://cf.shopee.co.th/file/img1']],
        'weight' => '6.2', 'dimension' => ['package_length' => 19, 'package_width' => 30, 'package_height' => 27],
        'logistic_info' => [
            ['logistic_id' => 7000, 'enabled' => true, 'is_free' => false, 'estimated_shipping_fee' => 75],
            ['logistic_id' => 7001, 'enabled' => false, 'is_free' => false, 'estimated_shipping_fee' => 130],
        ],
        'pre_order' => ['is_pre_order' => false, 'days_to_ship' => 2], 'has_model' => $hasModel, 'size_chart' => '', 'size_chart_id' => 0,
        'purchase_limit_info' => ['min_purchase_limit' => 1],
    ], $extra);

    Http::fake([
        '*/api/v2/product/get_item_list*' => Http::response(['error' => '', 'response' => ['item' => [['item_id' => 11], ['item_id' => 22]], 'has_next_page' => false, 'next_offset' => 0]]),
        '*/api/v2/product/get_item_base_info*' => function (HttpRequest $request) use ($item) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $all = [
                11 => $item(11, 'Pump 750W', true),
                22 => $item(22, 'Pump Small', false, ['price_info' => [['original_price' => 2550, 'current_price' => 2000]], 'stock_info_v2' => ['seller_stock' => [['stock' => 4]]]]),
            ];

            return Http::response(['error' => '', 'response' => ['item_list' => array_values(array_intersect_key($all, array_flip(explode(',', $query['item_id_list']))))]]);
        },
        '*/api/v2/product/get_model_list*' => Http::response(['error' => '', 'response' => [
            'tier_variation' => [['name' => 'ตัวเลือกสินค้า', 'option_list' => [['option' => '750W', 'image' => ['image_url' => 'https://cf.shopee.co.th/file/opt']]]]],
            'model' => [[
                'model_id' => 386595339371, 'model_name' => '750W', 'model_sku' => '50812', 'price_info' => [['original_price' => 14500, 'current_price' => 14500]],
                'stock_info_v2' => ['seller_stock' => [['stock' => 0]]], 'weight' => '8', 'dimension' => ['package_length' => 25, 'package_width' => 38, 'package_height' => 33],
            ]],
        ]]),
        '*/api/v2/logistics/get_channel_list*' => Http::response(['error' => '', 'response' => ['logistics_channel_list' => [
            ['logistics_channel_id' => 7001, 'logistics_channel_name' => 'Standard Delivery Bulky - ส่งสินค้าขนาดใหญ่', 'enabled' => true, 'mask_channel_id' => 0,
                'weight_limit' => ['item_min_weight' => 0.001, 'item_max_weight' => 100], 'item_max_dimension' => ['width' => 200, 'length' => 200, 'height' => 200, 'dimension_sum' => 600]],
            ['logistics_channel_id' => 7000, 'logistics_channel_name' => 'Standard Delivery - ส่งธรรมดาในประเทศ', 'enabled' => true, 'mask_channel_id' => 0],
            ['logistics_channel_id' => 70066, 'logistics_channel_name' => 'SPX Express', 'enabled' => true, 'mask_channel_id' => 7000],
        ]]]),
        '*/api/v2/product/get_item_limit*' => Http::response(['error' => '', 'response' => ['dts_limit' => ['days_to_ship_limit' => ['min_limit' => 7, 'max_limit' => 30], 'non_pre_order_days_to_ship' => 2]]]),
    ]);
}

/** @return array{0: array<int, array<string, string>>, 1: Worksheet} rows (1-based) keyed by column letter */
function sxRead(string $path): array
{
    $sheet = IOFactory::load($path)->getActiveSheet();
    $rows = [];
    foreach ($sheet->toArray(null, false, false, true) as $r => $row) {
        $rows[$r] = array_map(fn ($v) => (string) $v, array_filter($row, fn ($v) => $v !== null && $v !== ''));
    }

    return [$rows, $sheet];
}

beforeEach(function () {
    ShopeeCategory::query()->whereIn('id', [100636, 101176, 101192])->delete();
    ShopeeCategory::create(['id' => 100636, 'parent_id' => null, 'name' => 'Home & Living', 'is_leaf' => false]);
    ShopeeCategory::create(['id' => 101176, 'parent_id' => 100636, 'name' => 'Tools & Home Improvement', 'is_leaf' => false]);
    ShopeeCategory::create(['id' => 101192, 'parent_id' => 101176, 'name' => 'Water Pumps, Parts & Accessories', 'is_leaf' => true]);
});

it('writes the five Mass Update files with Shopee\'s keys, row-2 hash and values', function () {
    sxFakeShopee();
    $dir = sys_get_temp_dir().'/sxtest_'.uniqid();
    mkdir($dir);
    $client = new ShopeeClient(new ShopeeCredentials('2001', 'key', 'token', '1867232502', 'https://shopee.test', 'pim'));

    $result = app(ShopeeMassUpdateExporter::class)->write($client, '1867232502', [], ShopeeMassUpdateExporter::FORMS, $dir);

    expect($result['items'])->toBe(2)->and(array_keys($result['files']))->toBe(ShopeeMassUpdateExporter::FORMS);

    [$basic, $sheet] = sxRead($result['files']['basic_info']);
    expect($basic[1])->toBe(['A' => 'et_title_product_id', 'B' => 'et_title_parent_sku', 'C' => 'et_title_product_name', 'D' => 'et_title_product_description', 'E' => 'et_title_reason'])
        ->and(array_slice($basic[2], 0, 4))->toBe(['A' => 'basic_info', 'B' => '31088f6adee4ec7cf043840b511a8b1d', 'C' => '0', 'D' => '1867232502'])
        ->and($basic[3]['A'])->toBe('รหัสสินค้า')
        ->and($basic[7])->toBe(['A' => '11', 'C' => 'Pump 750W', 'D' => "Line 1\nLine 2"])
        ->and($basic[8]['B'])->toBe('P-22')
        ->and($sheet->getRowDimension(1)->getVisible())->toBeFalse()
        ->and($sheet->getRowDimension(3)->getVisible())->toBeTrue()
        ->and($sheet->getColumnDimension('E')->getVisible())->toBeFalse();

    [$sales] = sxRead($result['files']['sales_info']);
    expect($sales[2]['B'])->toBe('29e03ee714c7f8b24a6cf459f148b44e')
        ->and($sales[7])->toMatchArray(['A' => '11', 'C' => '386595339371', 'D' => '750W', 'F' => '50812', 'G' => '14500', 'I' => '0', 'K' => '1'])
        ->and($sales[8])->toMatchArray(['A' => '22', 'E' => 'P-22', 'F' => 'P-22', 'G' => '2550', 'I' => '4'])
        ->and($sales[8])->not->toHaveKey('C');

    [$shipping] = sxRead($result['files']['shipping_info']);
    // own channels only (not the masked SPX Express), in id order
    expect($shipping[1])->toMatchArray(['J' => 'et_title_product_channel_toggle.7000', 'M' => 'et_title_product_channel_toggle.7001', 'P' => 'et_title_reason'])
        ->and($shipping[3])->toBe(['J' => 'Standard Delivery - ส่งธรรมดาในประเทศ', 'M' => 'Standard Delivery Bulky - ส่งสินค้าขนาดใหญ่'])
        ->and($shipping[4]['F'])->toBe('น้ำหนัก')
        ->and($shipping[6]['M'])->toStartWith('ข้อจำกัดน้ำหนัก : ขั้นต่ำ0.001kg-สูงสุด100.000kg')
        ->and($shipping[7])->toMatchArray(['D' => '386595339371', 'F' => '8.00', 'G' => '25', 'J' => 'เปิด', 'K' => 'ปิด', 'L' => '75.00', 'M' => 'ปิด', 'O' => 'ระบบคำนวณค่าจัดส่งโดยอัตโนมัติ'])
        ->and($shipping[8])->toMatchArray(['F' => '6.20', 'G' => '19']);

    [$dts] = sxRead($result['files']['dts_info']);
    expect($dts[2]['B'])->toBe('dd5dfebad4b074876d8563bf91728102')
        ->and($dts[7])->toMatchArray(['D' => '101192 - Home & Living/Tools & Home Improvement/Water Pumps, Parts & Accessories', 'E' => '2', 'F' => '7 - 30', 'G' => '2']);

    [$media] = sxRead($result['files']['media_info']);
    expect($media[2]['B'])->toBe('cfddb314ca042a3d7436035a13c2e124')
        ->and($media[7])->toMatchArray(['E' => 'https://cf.shopee.co.th/file/cover', 'F' => 'https://cf.shopee.co.th/file/img1', 'P' => 'ตัวเลือกสินค้า', 'Q' => '750W', 'R' => 'https://cf.shopee.co.th/file/opt']);

    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});

it('searches by name and parent SKU and keeps only the picked category', function () {
    sxFakeShopee();
    Http::fake([
        '*/api/v2/product/search_item*' => function (HttpRequest $request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

            return Http::response(['error' => '', 'response' => ['item_id_list' => isset($query['item_name']) ? [11] : [22], 'next_offset' => '']]);
        },
    ]);
    $dir = sys_get_temp_dir().'/sxtest_'.uniqid();
    mkdir($dir);
    $client = new ShopeeClient(new ShopeeCredentials('2001', 'key', 'token', '1867232502', 'https://shopee.test', 'pim'));

    $result = app(ShopeeMassUpdateExporter::class)->write($client, '1867232502', ['status' => ['NORMAL'], 'search' => 'pump', 'category' => 101176], ['basic_info'], $dir);

    expect($result['items'])->toBe(2)->and(array_keys($result['files']))->toBe(['basic_info']);
    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), 'search_item') && str_contains($request->url(), 'item_status=NORMAL'));
    Http::assertNotSent(fn (HttpRequest $request) => str_contains($request->url(), 'get_item_list'));

    $none = app(ShopeeMassUpdateExporter::class)->write($client, '1867232502', ['search' => 'pump', 'category' => 999], ['basic_info'], $dir);
    expect($none['items'])->toBe(0);

    array_map('unlink', glob("{$dir}/*"));
    rmdir($dir);
});

it('lists the Shopee shops and queues an export only for a shop with a token', function () {
    Queue::fake();
    $user = sxUser();
    $ready = sxShop();
    $noToken = sxShop(false);

    $this->get('/catalog/marketplace/export')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('catalog/marketplace/export')
        ->where('shopeeShops', fn ($shops) => collect($shops)->firstWhere('id', $ready->id)['ready'] === true
            && collect($shops)->firstWhere('id', $noToken->id)['ready'] === false)
        ->has('shopeeCategories'));

    $this->post('/catalog/marketplace/export/shopee', ['shop_id' => $noToken->id, 'forms' => ['basic_info']])->assertRedirect()->assertSessionHas('error');
    Queue::assertNothingPushed();

    $this->post('/catalog/marketplace/export/shopee', ['shop_id' => $ready->id, 'forms' => ['basic_info', 'sales_info'], 'status' => ['NORMAL'], 'search' => 'pump'])
        ->assertRedirect()->assertSessionHas('success');
    $tracker = JobTracker::where('config_code', 'shopee_product_export')->where('user_id', $user->id)->sole();
    Queue::assertPushed(ExportShopeeProductsJob::class, fn ($job) => $job->jobTrackerId === $tracker->id
        && $job->filters == ['status' => ['NORMAL'], 'search' => 'pump']
        && $job->forms === ['basic_info', 'sales_info']);

    $this->post('/catalog/marketplace/export/shopee', ['shop_id' => $ready->id, 'forms' => ['nope']])->assertSessionHasErrors('forms.0');
});

it('zips several forms in the job and lets only its owner download the file', function () {
    Storage::fake('local');
    sxFakeShopee();
    $user = sxUser();
    $shop = sxShop();
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'shopee_product_export', 'status' => 'pending', 'user_id' => $user->id]);

    (new ExportShopeeProductsJob($tracker->id, $shop->id, [], ['basic_info', 'media_info']))->handle(app(ShopeeMassUpdateExporter::class));

    $tracker->refresh();
    expect($tracker->status)->toBe('completed')
        ->and($tracker->total_rows_processed)->toBe(2)
        ->and($tracker->result_file_path)->toEndWith('.zip');
    $zip = new ZipArchive;
    $zip->open(Storage::disk('local')->path($tracker->result_file_path));
    $names = collect(range(0, $zip->numFiles - 1))->map(fn ($i) => $zip->getNameIndex($i))->sort()->values()->all();
    $zip->close();
    expect($names)->toHaveCount(2)
        ->and($names[0])->toStartWith('mass_update_basic_info_1867232502_')
        ->and($names[1])->toStartWith('mass_update_media_info_1867232502_');

    $this->get("/catalog/marketplace/export/{$tracker->id}/download")->assertOk()->assertDownload();
    sxUser();
    $this->get("/catalog/marketplace/export/{$tracker->id}/download")->assertNotFound();
});

it('keeps one form as a plain xlsx', function () {
    Storage::fake('local');
    sxFakeShopee();
    $user = sxUser();
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'shopee_product_export', 'status' => 'pending', 'user_id' => $user->id]);

    (new ExportShopeeProductsJob($tracker->id, sxShop()->id, [], ['sales_info']))->handle(app(ShopeeMassUpdateExporter::class));

    expect($tracker->fresh()->result_file_path)->toMatch('#^exports/\d+/mass_update_sales_info_1867232502_\d{14}\.xlsx$#');
});
