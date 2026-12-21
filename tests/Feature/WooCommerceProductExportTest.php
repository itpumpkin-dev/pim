<?php

use App\Jobs\ExportWooCommerceProductsJob;
use App\Models\JobTracker;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WooCommerceSite;
use App\Services\WooCommerce\WooCommerceClient;
use App\Services\WooCommerce\WooCommerceProductCsvExporter;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;

/**
 * "Export สินค้า" for WooCommerce: the live products of a shop's site, written as the CSV of
 * WooCommerce's own Products → Export (WooCommerceProductCsvExporter), in a background job.
 */
function wxUser(): User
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

/** @return array{0: list<string>, 1: list<array<string, string>>} header, rows keyed by header */
function wxReadCsv(string $path): array
{
    $content = file_get_contents($path);
    expect(substr($content, 0, 3))->toBe("\xEF\xBB\xBF");
    $handle = fopen('php://memory', 'r+');
    fwrite($handle, substr($content, 3));
    rewind($handle);
    $header = fgetcsv($handle);
    $rows = [];
    while (($line = fgetcsv($handle)) !== false) {
        $rows[] = array_combine($header, $line);
    }

    return [$header, $rows];
}

beforeEach(function () {
    WooCommerceSite::query()->delete();
    $this->site = WooCommerceSite::create(['name' => 'shop.example', 'url' => 'https://shop.example', 'consumer_key' => 'ck_'.uniqid(), 'consumer_secret' => 'cs_'.uniqid(), 'is_primary' => true]);
    $woo = SalesPlatform::firstOrCreate(['code' => 'woocommerce'], ['name' => 'WooCommerce']);
    $this->shop = SalesPlatformShop::create(['sales_platform_id' => $woo->id, 'code' => 'woo_'.uniqid(), 'name' => 'Shop Example', 'is_active' => true, 'woocommerce_site_id' => $this->site->id]);
});

function wxFakeStore(): void
{
    $variable = [
        'id' => 10, 'name' => 'Brake Pad', 'type' => 'variable', 'status' => 'publish', 'sku' => 'BP-1', 'featured' => false,
        'catalog_visibility' => 'visible', 'short_description' => "<p>Short</p>\n<p>two</p>", 'description' => 'Line 1'."\n".'Line 2',
        'tax_status' => 'taxable', 'tax_class' => '', 'manage_stock' => false, 'stock_quantity' => null, 'stock_status' => 'instock',
        'backorders' => 'no', 'sold_individually' => false, 'weight' => '1.5', 'dimensions' => ['length' => '10', 'width' => '5', 'height' => '2'],
        'reviews_allowed' => true, 'purchase_note' => '', 'regular_price' => '', 'sale_price' => '',
        'categories' => [['id' => 2, 'name' => 'Pads']], 'tags' => [['id' => 5, 'name' => 'Front, Rear']],
        'shipping_class' => 'heavy', 'images' => [['src' => 'https://shop.example/a.jpg'], ['src' => 'https://shop.example/b.jpg']],
        'parent_id' => 0, 'grouped_products' => [], 'upsell_ids' => [99], 'cross_sell_ids' => [], 'menu_order' => 3,
        'brands' => [['id' => 7, 'name' => 'Ridex', 'slug' => 'ridex']],
        'attributes' => [['id' => 1, 'name' => 'Side', 'options' => ['Front', 'Rear'], 'visible' => true, 'variation' => true]],
        'default_attributes' => [['id' => 1, 'name' => 'Side', 'option' => 'Front']],
        'variations' => [11],
        'meta_data' => [['id' => 1, 'key' => '_note', 'value' => 'hello'], ['id' => 2, 'key' => '_blob', 'value' => ['a' => 1]]],
    ];
    $draft = [
        'id' => 20, 'name' => 'Oil &amp; Filter', 'type' => 'simple', 'status' => 'draft', 'sku' => 'OF-1', 'virtual' => true,
        'manage_stock' => true, 'stock_quantity' => 4, 'stock_status' => 'onbackorder', 'backorders' => 'notify',
        'regular_price' => '100', 'sale_price' => '90', 'categories' => [['id' => 3, 'name' => 'Oil']], 'images' => [],
        'attributes' => [], 'meta_data' => [],
    ];

    Http::fake([
        'shop.example/wp-json/wc/v3/products/categories*' => Http::response([
            ['id' => 1, 'name' => 'Brakes', 'parent' => 0], ['id' => 2, 'name' => 'Pads', 'parent' => 1], ['id' => 3, 'name' => 'Oil', 'parent' => 0],
        ]),
        'shop.example/wp-json/wc/v3/products/shipping_classes*' => Http::response([['id' => 1, 'slug' => 'heavy', 'name' => 'Heavy items']]),
        'shop.example/wp-json/wc/v3/products/10/variations*' => Http::response([[
            'id' => 11, 'sku' => 'BP-1-F', 'status' => 'publish', 'regular_price' => '250', 'sale_price' => '', 'stock_status' => 'outofstock',
            'manage_stock' => false, 'image' => ['src' => 'https://shop.example/f.jpg'], 'attributes' => [['id' => 1, 'name' => 'Side', 'option' => 'Front']],
            'meta_data' => [],
        ]]),
        'shop.example/wp-json/wc/v3/products*' => function (HttpRequest $request) use ($variable, $draft) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            if (isset($query['include'])) {
                return Http::response([['id' => 99, 'sku' => 'UP-99']]);
            }
            $page = (int) ($query['page'] ?? 1);

            return Http::response($page === 1 ? [$variable] : [$draft], 200, ['X-WP-Total' => '2', 'X-WP-TotalPages' => '2']);
        },
    ]);
}

it('writes the live products as a WooCommerce export CSV, variations after their parent', function () {
    wxFakeStore();
    $path = tempnam(sys_get_temp_dir(), 'wxtest');

    $progress = [];
    $rows = app(WooCommerceProductCsvExporter::class)->write(
        WooCommerceClient::forSite($this->site), [], ['language' => 'th', 'include_meta' => true], $path,
        function (int $done, int $total) use (&$progress) {
            $progress[] = [$done, $total];
        },
    );

    expect($rows)->toBe(3);
    [$header, $csv] = wxReadCsv($path);
    @unlink($path);

    expect(array_slice($header, 0, 5))->toBe(['ID', 'ชนิด', 'รหัสสินค้า', 'GTIN, UPC, EAN, or ISBN', 'ชื่อ'])
        ->and($header)->toContain('Brands', 'ชื่อคุณสมบัติ 1', 'ค่าคุณสมบัติ 1', 'Attribute 1 default', 'Meta : _note')
        ->and($header)->not->toContain('Meta : _blob')
        ->and(array_column($csv, 'ID'))->toBe(['10', '11', '20']);

    [$parent, $variation, $draft] = $csv;
    expect($parent['ชนิด'])->toBe('variable')
        ->and($parent['เผยแพร่แล้ว'])->toBe('1')
        ->and($parent['คำอธิบาย'])->toBe('Line 1\nLine 2')
        ->and($parent['หมวดหมู่'])->toBe('Brakes > Pads')
        ->and($parent['ป้ายกำกับ'])->toBe('Front\, Rear')
        ->and($parent['ประเภทการจัดส่ง'])->toBe('Heavy items')
        ->and($parent['ไฟล์รูปภาพ'])->toBe('https://shop.example/a.jpg, https://shop.example/b.jpg')
        ->and($parent['Up-sells'])->toBe('UP-99')
        ->and($parent['Brands'])->toBe('Ridex')
        ->and($parent['ค่าคุณสมบัติ 1'])->toBe('Front, Rear')
        ->and($parent['คุณสมบัติทั่วไป 1'])->toBe('1')
        ->and($parent['Attribute 1 default'])->toBe('Front')
        ->and($parent['Meta : _note'])->toBe('hello')
        ->and($parent['มีสินค้าในคลังสินค้า?'])->toBe('1');

    expect($variation['ชนิด'])->toBe('variation')
        ->and($variation['หลัก'])->toBe('BP-1')
        ->and($variation['ราคาปกติ'])->toBe('250')
        ->and($variation['มีสินค้าในคลังสินค้า?'])->toBe('0')
        ->and($variation['ค่าคุณสมบัติ 1'])->toBe('Front');

    expect($draft['ชนิด'])->toBe('simple, virtual')
        ->and($draft['ชื่อ'])->toBe('Oil & Filter')
        ->and($draft['เผยแพร่แล้ว'])->toBe('-1')
        ->and($draft['คลังสินค้า'])->toBe('4')
        ->and($draft['มีสินค้าในคลังสินค้า?'])->toBe('backorder')
        ->and($draft['อนุญาตให้จองสินค้าหรือไม่'])->toBe('notify');

    expect($progress)->toBe([[2, 2], [2, 2]]);
});

it('writes English headers and leaves out meta when asked', function () {
    wxFakeStore();
    $path = tempnam(sys_get_temp_dir(), 'wxtest');

    app(WooCommerceProductCsvExporter::class)->write(WooCommerceClient::forSite($this->site), ['status' => 'publish', 'search' => 'pad'], ['language' => 'en', 'include_meta' => false], $path);
    [$header] = wxReadCsv($path);
    @unlink($path);

    expect(array_slice($header, 0, 6))->toBe(['ID', 'Type', 'SKU', 'GTIN, UPC, EAN, or ISBN', 'Name', 'Published'])
        ->and($header)->toContain('Attribute 1 name', 'Attribute 1 value(s)')
        ->and(collect($header)->filter(fn ($h) => str_starts_with($h, 'Meta'))->all())->toBe([]);

    Http::assertSent(fn (HttpRequest $request) => str_contains($request->url(), '/products?') && str_contains($request->url(), 'status=publish') && str_contains($request->url(), 'search=pad'));
});

it('shows the export page with the WooCommerce shops and queues an export', function () {
    Queue::fake();
    $user = wxUser();

    $this->get('/catalog/marketplace/export')->assertOk()->assertInertia(fn (AssertableInertia $page) => $page
        ->component('catalog/marketplace/export')
        ->where('shops.0.id', $this->shop->id)
        ->where('shops.0.site', 'https://shop.example'));

    $this->post('/catalog/marketplace/export/woocommerce', ['shop_id' => $this->shop->id, 'status' => 'draft', 'category' => 5, 'language' => 'en', 'include_meta' => false])
        ->assertRedirect()->assertSessionHas('success');

    $tracker = JobTracker::where('config_code', 'woocommerce_product_export')->where('user_id', $user->id)->sole();
    Queue::assertPushed(ExportWooCommerceProductsJob::class, fn ($job) => $job->jobTrackerId === $tracker->id
        && $job->shopId === $this->shop->id
        && $job->filters === ['status' => 'draft', 'category' => 5]
        && $job->options === ['language' => 'en', 'include_meta' => false]);
});

it('builds the file in the job and lets only its owner download it', function () {
    Storage::fake('local');
    wxFakeStore();
    $user = wxUser();
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'woocommerce_product_export', 'status' => 'pending', 'user_id' => $user->id]);

    (new ExportWooCommerceProductsJob($tracker->id, $this->shop->id, [], ['language' => 'th', 'include_meta' => true]))->handle(app(WooCommerceProductCsvExporter::class));

    $tracker->refresh();
    expect($tracker->status)->toBe('completed')
        ->and($tracker->total_rows_processed)->toBe(3)
        ->and($tracker->result_file_path)->toStartWith("exports/{$tracker->id}/woocommerce_");
    Storage::disk('local')->assertExists($tracker->result_file_path);

    $this->get("/catalog/marketplace/export/{$tracker->id}/download")->assertOk()->assertDownload();

    wxUser(); // someone else
    $this->get("/catalog/marketplace/export/{$tracker->id}/download")->assertNotFound();
});

it('stops when the export is cancelled', function () {
    Storage::fake('local');
    wxFakeStore();
    $user = wxUser();
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'woocommerce_product_export', 'status' => 'pending', 'user_id' => $user->id, 'cancel_requested_at' => now()]);

    (new ExportWooCommerceProductsJob($tracker->id, $this->shop->id, [], ['language' => 'th']))->handle(app(WooCommerceProductCsvExporter::class));

    expect($tracker->fresh()->status)->toBe('cancelled')
        ->and($tracker->fresh()->result_file_path)->toBeNull();
});
