<?php

use App\Http\Controllers\Catalog\AttributeApiSourceController;
use App\Http\Controllers\Catalog\AttributeFamilyController;
use App\Http\Controllers\Catalog\AttributeGroupController;
use App\Http\Controllers\Catalog\BomController;
use App\Http\Controllers\Catalog\BrandController;
use App\Http\Controllers\Catalog\BusinessTypeController;
use App\Http\Controllers\Catalog\CategoryController;
use App\Http\Controllers\Catalog\CategoryFieldController;
use App\Http\Controllers\Catalog\ChannelController;
use App\Http\Controllers\Catalog\CommissionGroupController;
use App\Http\Controllers\Catalog\CurrencyController;
use App\Http\Controllers\Catalog\FamilyBindingController;
use App\Http\Controllers\Catalog\LazadaAttributeMappingController;
use App\Http\Controllers\Catalog\LazadaMasterProductsController;
use App\Http\Controllers\Catalog\MarketplaceListingSyncController;
use App\Http\Controllers\Catalog\MarketplaceProductMappingController;
use App\Http\Controllers\Catalog\MarketplacePushHistoryController;
use App\Http\Controllers\Catalog\ProductGradeController;
use App\Http\Controllers\Catalog\ProductGroupController;
use App\Http\Controllers\Catalog\ProductGroupFamilyController;
use App\Http\Controllers\Catalog\ProductMatchingController;
use App\Http\Controllers\Catalog\ProductTypeController;
use App\Http\Controllers\Catalog\RawMaterialController;
use App\Http\Controllers\Catalog\ShopeeAttributeMappingController;
use App\Http\Controllers\Catalog\SubcategoryController;
use App\Http\Controllers\Catalog\TikTokAttributeMappingController;
use App\Http\Controllers\Catalog\VendorController;
use App\Http\Controllers\Catalog\VendorPaymentTypeController;
use App\Http\Controllers\Catalog\WooCommerceAttributeMappingController;
use App\Http\Controllers\ImportExport\ExportConfigController;
use App\Http\Controllers\ImportExport\ImportConfigController;
use App\Http\Controllers\ImportExport\JobTrackerController;
use App\Http\Controllers\System\ActivityLogController;
use App\Http\Controllers\System\DepartmentController;
use App\Http\Controllers\System\JobPositionController;
use App\Http\Controllers\System\RoleController;
use App\Http\Controllers\System\TranslationProviderController;
use App\Http\Controllers\System\UserGroupController;
use App\Models\Attribute;
use App\Models\AttributeFamily;
use App\Models\BaseUnit;
use App\Models\Category;
use App\Models\JobTracker;
use App\Models\LazadaCategory;
use App\Models\Locale;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingSyncRun;
use App\Models\Point;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\Vendor;
use App\Services\GridManager;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Inertia\Response;

/**
 * The list pages' column header filters and sort (TableQuery: f[key]=value, sort, dir), over a
 * query and over rows built in PHP, and on the master pages that use it.
 */
function tqActAs(string $resource, string $action): void
{
    $user = User::factory()->create();
    $user->forceFill(['enabled' => true])->save();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);
}

/** the codes of the tq_* vendors the vendor list returns for $query, in order */
function tqVendorCodes(string $query): array
{
    $props = test()->get('/catalog/vendors?per_page=50&search=TQV-&'.$query)->assertOk()->viewData('page')['props'];

    return collect($props['vendors']['data'])->pluck('code')->all();
}

test('vendors: text, option, boolean and empty filters, and the sort', function () {
    tqActAs('vendors', 'list_vendors');
    Vendor::create(['code' => 'TQV-1', 'name' => 'Alpha Supply', 'vendor_group' => 'domestic', 'default_price_term' => 'EXW', 'is_active' => true]);
    Vendor::create(['code' => 'TQV-2', 'name' => 'Beta Trading', 'vendor_group' => 'foreign', 'default_price_term' => null, 'is_active' => false]);
    Vendor::create(['code' => 'TQV-3', 'name' => 'Gamma 100%', 'vendor_group' => 'foreign', 'default_price_term' => 'FOB', 'is_active' => true]);

    expect(tqVendorCodes('f[code]=v-2'))->toBe(['TQV-2'])
        ->and(tqVendorCodes('f[vendor_group]=foreign&sort=code&dir=desc'))->toBe(['TQV-3', 'TQV-2'])
        ->and(tqVendorCodes('f[is_active]=0'))->toBe(['TQV-2'])
        ->and(tqVendorCodes('f[default_price_term]=__empty__'))->toBe(['TQV-2'])
        ->and(tqVendorCodes('f[default_price_term]=__filled__&sort=code'))->toBe(['TQV-1', 'TQV-3'])
        // % is a literal, not a wildcard
        ->and(tqVendorCodes('f[name]=0%25'))->toBe(['TQV-3'])
        // the search and a filter both apply (the search's ORs are grouped)
        ->and(tqVendorCodes('f[vendor_group]=domestic'))->toBe(['TQV-1'])
        // a key the table doesn't have is ignored
        ->and(tqVendorCodes('f[tax_id]=x&sort=tax_id&dir=desc'))->toHaveCount(3);

    $props = test()->get('/catalog/vendors?f[code]=TQV&f[bogus]=1&sort=code&dir=desc')->viewData('page')['props'];
    expect($props['filters']['f'])->toBe(['code' => 'TQV'])
        ->and($props['filters']['sort'])->toBe('code')
        ->and($props['filters']['dir'])->toBe('desc');
});

test('points: a period filter keeps the periods overlapping the range', function () {
    tqActAs('points', 'list_points');
    Point::create(['point_type' => 'TQP-jan', 'point_ratio' => 1, 'start_date' => '2026-01-01', 'end_date' => '2026-01-31', 'is_active' => true]);
    Point::create(['point_type' => 'TQP-open', 'point_ratio' => 1, 'start_date' => '2026-03-01', 'end_date' => null, 'is_active' => true]);
    Point::create(['point_type' => 'TQP-none', 'point_ratio' => 1, 'start_date' => null, 'end_date' => null, 'is_active' => true]);

    $types = fn (string $q) => collect(test()->get('/catalog/points?per_page=50&search=TQP-&sort=point_type&'.$q)->assertOk()
        ->viewData('page')['props']['points']['data'])->pluck('point_type')->all();

    expect($types('f[period]=2026-01-15..2026-02-10'))->toBe(['TQP-jan', 'TQP-none'])
        ->and($types('f[period]=2026-02-01..'))->toBe(['TQP-none', 'TQP-open'])
        ->and($types('f[period]=..2026-01-01'))->toBe(['TQP-jan', 'TQP-none'])
        ->and($types('f[period]=nonsense'))->toHaveCount(3);
});

test('base units: rows built in PHP are filtered and sorted too', function () {
    tqActAs('base_units', 'list_base_units');
    Attribute::firstOrCreate(['code' => 'pbaseunit'], ['name' => 'Base unit', 'type' => 'select']);
    BaseUnit::create(['code' => 'tqb_box', 'name' => 'TQB Box', 'slug' => 'box', 'is_active' => true]);
    BaseUnit::create(['code' => 'tqb_can', 'name' => 'TQB Can', 'slug' => null, 'is_active' => false]);
    BaseUnit::create(['code' => 'tqb_bag', 'name' => 'TQB Bag', 'slug' => 'bag', 'is_active' => true]);

    $names = fn (string $q) => collect(test()->get('/catalog/base-units?per_page=50&search=TQB&'.$q)->assertOk()
        ->viewData('page')['props']['baseUnits']['data'])->pluck('admin_label')->all();

    expect($names('f[is_active]=1&sort=name&dir=desc'))->toBe(['TQB Box', 'TQB Bag'])
        ->and($names('f[slug]=__empty__'))->toBe(['TQB Can'])
        ->and($names('f[name]=b b'))->toBe(['TQB Bag', 'TQB Box'])
        // a count is sorted, never filtered
        ->and($names('f[products_count]=5'))->toHaveCount(3);
});

test('rows: empty values sort last either way, numbers as numbers', function () {
    $rows = collect([['n' => 10, 's' => 'b'], ['n' => null, 's' => null], ['n' => 9, 's' => 'A']]);
    $table = fn (string $sort, string $dir) => TableQuery::make(new Request(['sort' => $sort, 'dir' => $dir]), [
        'n' => TableColumn::text(),
        's' => TableColumn::text(),
    ]);

    expect($table('n', 'asc')->sortRows($rows)->pluck('n')->all())->toBe([9, 10, null])
        ->and($table('n', 'desc')->sortRows($rows)->pluck('n')->all())->toBe([10, 9, null])
        ->and($table('s', 'asc')->sortRows($rows)->pluck('s')->all())->toBe(['A', 'b', null])
        ->and($table('x', 'asc')->sortRows($rows))->toBeNull();
});

test('every master list takes each of its column filters and sorts', function (string $controller, array $keys) {
    Attribute::firstOrCreate(['code' => 'pbrand'], ['name' => 'Brand', 'type' => 'select']);
    $f = $keys;
    foreach (array_keys($keys) as $sort) {
        foreach (['f' => $f, 'f2' => array_map(fn () => TableColumn::FILLED, $f)] as $filters) {
            $request = Request::create('/x', 'GET', ['f' => $filters, 'sort' => $sort, 'dir' => 'desc', 'search' => 'x']);
            $response = app($controller)->index($request);
            expect($response)->toBeInstanceOf(Response::class);
        }
    }
})->with([
    'business types' => [BusinessTypeController::class, ['code' => 'a', 'name' => 'a', 'description' => 'a', 'is_active' => '1']],
    'commission groups' => [CommissionGroupController::class, ['code' => 'a', 'p_group_name' => 'a', 'divisor_start' => '1', 'divisor_secondary' => '1', 'period' => '2026-01-01..2026-02-01', 'is_active' => '0', 'remark' => 'a']],
    'currencies' => [CurrencyController::class, ['code' => 'a', 'name' => 'a', 'exchange_rate' => '1', 'channels_count' => '1', 'vendors_count' => '1']],
    'product grades' => [ProductGradeController::class, ['code' => 'a', 'name' => 'a', 'description' => 'a', 'period' => '..2026-02-01', 'is_active' => '1']],
    'product types' => [ProductTypeController::class, ['code' => 'a', 'name' => 'a', 'description' => 'a', 'is_active' => '1']],
    'vendor lookups' => [VendorPaymentTypeController::class, ['code' => 'a', 'name' => 'a', 'description' => 'a', 'vendors_count' => '1', 'sort_order' => '1', 'is_active' => '1']],
    'vendors' => [VendorController::class, ['code' => 'a', 'name' => 'a', 'vendor_group' => 'foreign', 'currency' => 'th', 'default_price_term' => 'a', 'is_active' => '1']],
    'brands' => [BrandController::class, ['code' => 'a', 'name' => 'a', 'description' => 'a', 'slug' => 'a', 'products_count' => '1']],
]);

test('the other master lists take their column filters and sorts', function (string $controller, array $keys) {
    Attribute::firstOrCreate(['code' => 'pname'], ['name' => 'Name', 'type' => 'text']);
    foreach (array_keys($keys) as $sort) {
        foreach ([$keys, array_map(fn () => TableColumn::EMPTY, $keys)] as $filters) {
            $request = Request::create('/x', 'GET', ['f' => $filters, 'sort' => $sort, 'dir' => 'asc', 'search' => 'x']);
            expect(app($controller)->index($request))->toBeInstanceOf(Response::class);
        }
    }
})->with([
    'bom' => [BomController::class, ['sku' => 'a', 'name' => 'a', 'components_count' => '1']],
    'raw materials' => [RawMaterialController::class, ['sku' => 'a', 'name' => 'a']],
    'channels' => [ChannelController::class, ['id' => '1', 'code' => 'a', 'name' => 'a', 'rootCategory' => 'a']],
    'product groups' => [ProductGroupController::class, ['code' => 'a', 'name' => 'a', 'category' => 'a', 'subcategory' => 'a', 'products_count' => '1', 'status' => '1']],
    'product group families' => [ProductGroupFamilyController::class, ['code' => 'a', 'name' => 'a', 'group' => 'a', 'bound' => '0', 'attributes_count' => '1']],
    'categories' => [CategoryController::class, ['name' => 'a', 'code' => 'a', 'parent' => 'a', 'subcategories' => '1', 'description' => 'a', 'slug' => 'a', 'products_count' => '1', 'status' => '1']],
    'subcategories' => [SubcategoryController::class, ['code' => 'a', 'name' => 'a', 'category' => 'a', 'groups_count' => '1', 'products_count' => '1', 'status' => '0']],
    'category fields' => [CategoryFieldController::class, ['id' => '1', 'code' => 'a', 'label' => 'a', 'type' => 'a', 'required' => '1', 'status' => '1', 'position' => '1']],
    'family bindings' => [FamilyBindingController::class, ['code' => 'a', 'group' => 'a', 'families' => 'a', 'family_codes' => 'a', 'products_count' => '1']],
]);

test('raw materials: filter and sort by the product name', function () {
    tqActAs('raw_materials', 'list_raw_materials');
    $name = Attribute::firstOrCreate(['code' => 'pname'], ['name' => 'Name', 'type' => 'text']);
    $th = Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true])->id;
    foreach (['TQR-1' => 'Zinc sheet', 'TQR-2' => 'Alum bar', 'TQR-3' => null] as $sku => $label) {
        $product = Product::create(['sku' => $sku, 'is_raw_material' => true]);
        if ($label) {
            DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $name->id, 'locale_id' => $th, 'value' => $label]);
        }
    }
    $skus = fn (string $q) => collect(test()->get('/catalog/raw-materials?per_page=50&f[sku]=TQR-&'.$q)->assertOk()
        ->viewData('page')['props']['products']['data'])->pluck('sku')->all();

    expect($skus('sort=name'))->toBe(['TQR-2', 'TQR-1', 'TQR-3'])
        ->and($skus('sort=name&dir=desc'))->toBe(['TQR-1', 'TQR-2', 'TQR-3'])
        ->and($skus('f[name]=sheet'))->toBe(['TQR-1'])
        ->and($skus('f[name]=__empty__'))->toBe(['TQR-3']);
});

test('grid lists (GridManager) take a header filter on every sortable YAML column', function (string $controller, string $grid) {
    $config = (new GridManager($grid))->getConfig()['columns'];
    $keys = collect($config)->filter(fn ($c) => $c['sortable'] ?? false)->keys();
    expect($keys)->not->toBeEmpty();
    foreach ([fn ($c) => ($c['type'] ?? '') === 'boolean' ? '1' : (in_array($c['type'] ?? '', ['date', 'datetime'], true) ? '2026-01-01..2026-12-31' : 'a'), fn () => TableColumn::FILLED] as $value) {
        $f = $keys->mapWithKeys(fn ($k) => [$k => $value($config[$k])])->all();
        $request = Request::create('/x', 'GET', ['f' => $f, 'search' => 'x']);
        app()->instance('request', $request);
        $response = app($controller)->index($request);
        expect($response)->toBeInstanceOf(Response::class);
    }
})->with([
    'roles' => [RoleController::class, 'role_grid'],
    'user groups' => [UserGroupController::class, 'user_group_grid'],
    'departments' => [DepartmentController::class, 'department_grid'],
    'job positions' => [JobPositionController::class, 'job_position_grid'],
    'translation providers' => [TranslationProviderController::class, 'translation_provider_grid'],
    'api sources' => [AttributeApiSourceController::class, 'attribute_api_source_grid'],
    'attribute groups' => [AttributeGroupController::class, 'attribute_group_grid'],
    'attribute families' => [AttributeFamilyController::class, 'attribute_family_grid'],
]);

test('attributes: header filters by translated name and has_master, and the props carry them', function () {
    tqActAs('attributes', 'list_attributes');
    $a = Attribute::create(['code' => 'tqa_color', 'name' => 'Colour', 'type' => 'select', 'master_source' => 'brands']);
    Attribute::create(['code' => 'tqa_size', 'name' => 'Size', 'type' => 'text', 'is_required' => true]);
    $th = Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true])->id;
    DB::table('attribute_translations')->insert(['attribute_id' => $a->id, 'locale_id' => $th, 'label' => 'สีสินค้า']);

    $codes = function (string $q) {
        $page = test()->get('/catalog/attributes?per_page=50&f[code]=tqa_&'.$q)->assertOk()->viewData('page');

        return collect($page['props']['gridData']['data'])->pluck('code')->sort()->values()->all();
    };

    expect($codes('f[name]=สีสิน'))->toBe(['tqa_color'])
        ->and($codes('f[has_master]=0'))->toBe(['tqa_size'])
        ->and($codes('f[is_required]=1'))->toBe(['tqa_size'])
        ->and($codes(''))->toBe(['tqa_color', 'tqa_size']);

    $props = test()->get('/catalog/attributes?f[code]=tqa_&f[nope]=1')->viewData('page')['props'];
    expect($props['filters']['f'])->toBe(['code' => 'tqa_']);
});

test('products: header filters on system columns, the name and attribute columns', function () {
    tqActAs('products', 'list_products');
    $th = Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true])->id;
    $name = Attribute::firstOrCreate(['code' => 'pname'], ['name' => 'Name', 'type' => 'text']);
    $color = Attribute::create(['code' => 'tqp_color', 'name' => 'Color', 'type' => 'select']);
    DB::table('attribute_options')->insert([
        ['attribute_id' => $color->id, 'code' => 'red', 'admin_label' => 'Red', 'sort_order' => 1],
        ['attribute_id' => $color->id, 'code' => 'blue', 'admin_label' => 'Blue', 'sort_order' => 2],
    ]);
    Cache::flush();
    $values = ['TQP-1' => ['Steel pan', 'red', true], 'TQP-2' => ['Wok', 'blue', false], 'TQP-3' => [null, null, true]];
    foreach ($values as $sku => [$label, $code, $enabled]) {
        $product = Product::create(['sku' => $sku, 'enabled' => $enabled]);
        if ($label) {
            DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $name->id, 'locale_id' => $th, 'value' => $label]);
        }
        if ($code) {
            DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $color->id, 'locale_id' => null, 'value' => $code]);
        }
    }

    $skus = fn (string $q) => collect(test()->get('/catalog/products?per_page=50&f[sku]=TQP-&'.$q)->assertOk()
        ->viewData('page')['props']['gridData']['data'])->pluck('sku')->sort()->values()->all();

    expect($skus(''))->toBe(['TQP-1', 'TQP-2', 'TQP-3'])
        ->and($skus('f[name]=pan'))->toBe(['TQP-1'])
        ->and($skus('f[name]=__empty__'))->toBe(['TQP-3'])
        ->and($skus('f[enabled]=0'))->toBe(['TQP-2'])
        ->and($skus("f[attr_{$color->id}]=blue"))->toBe(['TQP-2'])
        ->and($skus("f[attr_{$color->id}]=__empty__"))->toBe(['TQP-3']);

    $props = test()->get("/catalog/products?f[sku]=TQP-&f[attr_{$color->id}]=red&f[nope]=1")->viewData('page')['props'];
    expect($props['filters']['f'])->toBe(['sku' => 'TQP-', "attr_{$color->id}" => 'red']);

    test()->getJson("/catalog/products/filter-options/{$color->id}")->assertOk()
        ->assertJson([['value' => 'red', 'label' => 'Red'], ['value' => 'blue', 'label' => 'Blue']]);
    test()->getJson("/catalog/products/filter-options/{$name->id}")->assertNotFound();
});

test('activity log, import / export configs and the job tracker take their column filters and sorts', function (string $controller, array $keys) {
    foreach (array_keys($keys) as $sort) {
        foreach ([$keys, array_map(fn () => TableColumn::EMPTY, $keys), array_map(fn () => TableColumn::FILLED, $keys)] as $filters) {
            $request = Request::create('/x', 'GET', ['f' => $filters, 'sort' => $sort, 'dir' => 'desc', 'search' => 'x']);
            expect(app($controller)->index($request))->toBeInstanceOf(Response::class);
        }
    }
})->with([
    'activity log' => [ActivityLogController::class, ['id' => '1', 'user' => 'a', 'event' => 'created', 'auditable_type' => 'a', 'auditable_id' => '1', 'created_at' => '2026-01-01..2026-02-01']],
    'exports' => [ExportConfigController::class, ['id' => '1', 'code' => 'a', 'type' => 'products']],
    'imports' => [ImportConfigController::class, ['id' => '1', 'code' => 'a', 'type' => 'products', 'action' => 'delete', 'uploadedFile' => 'a']],
    'jobs' => [JobTrackerController::class, ['id' => '1', 'job' => 'a', 'entityType' => 'products', 'jobType' => 'import', 'status' => 'failed', 'user' => 'a', 'startedAt' => '2026-01-01..', 'completedAt' => '..2026-02-01']],
]);

test('job tracker: filter by status and the user name, sort by the job code', function () {
    tqActAs('job_trackers', 'list_job_trackers');
    $me = auth()->user();
    $me->forceFill(['first_name' => 'Tqjob', 'last_name' => 'Runner'])->save();
    foreach ([['TQJ-B', 'failed', $me->id], ['TQJ-A', 'failed', $me->id], ['TQJ-C', 'completed', $me->id], ['TQJ-D', 'failed', null]] as [$code, $status, $user]) {
        JobTracker::create(['job_type' => 'import', 'entity_type' => 'products', 'config_code' => $code, 'status' => $status, 'user_id' => $user]);
    }

    $props = test()->get('/import-export/jobs?f[status]=failed&f[user]=tqjob%20run&f[job]=TQJ-&sort=job&dir=asc')->assertOk()->viewData('page')['props'];

    expect(collect($props['jobs']['data'])->pluck('config_code')->all())->toBe(['TQJ-A', 'TQJ-B'])
        ->and($props['filters']['f'])->toEqual(['status' => 'failed', 'user' => 'tqjob run', 'job' => 'TQJ-'])
        ->and($props['filters']['sort'])->toBe('job');
});

/** a shop of $platformName (Lazada / Shopee…), for the marketplace lists */
function tqShop(string $platformName): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'TQS '.uniqid()]);
}

/** the props of a marketplace list, its controller called as $user */
function tqMarketProps(User $user, string $controller, string $method, array $query): array
{
    $request = Request::create('/x', 'GET', $query);
    $request->setUserResolver(fn () => $user);
    $response = app($controller)->{$method}($request);

    return (fn () => $this->props)->call($response);
}

test('the marketplace lists take each of their column filters and sorts', function (string $controller, string $method, array $keys, array $extra) {
    Attribute::firstOrCreate(['code' => 'pname'], ['name' => 'Name', 'type' => 'text']);
    $user = User::factory()->create();
    $shop = tqShop('Shopee');
    $keys = array_map(fn ($v) => $v === '{shop}' ? (string) $shop->id : $v, $keys);
    MarketplaceListing::create(['sales_platform_shop_id' => $shop->id, 'platform' => 'shopee', 'item_id' => '1', 'variant_id' => '', 'seller_sku' => 'TQ-1', 'is_active' => true]);
    foreach (array_keys($keys) as $sort) {
        foreach ([$keys, array_map(fn () => TableColumn::EMPTY, $keys), array_map(fn () => TableColumn::FILLED, $keys)] as $filters) {
            $props = tqMarketProps($user, $controller, $method, $extra + ['f' => $filters, 'sort' => $sort, 'dir' => 'desc']);
            expect($props['filters'])->toHaveKey('f');
        }
    }
})->with([
    'lazada master products' => [LazadaMasterProductsController::class, 'index', ['product' => 'a', 'shop' => '{shop}', 'status' => 'a', 'quantity' => '1', 'price' => '1', 'item_id' => '1'], []],
    'listing sync history' => [MarketplaceListingSyncController::class, 'history', ['started' => '2026-01-01..', 'platform' => 'shopee', 'shop' => '{shop}', 'trigger' => 'manual', 'status' => 'failed', 'duration' => '1'], []],
    'push history' => [MarketplacePushHistoryController::class, 'index', ['time' => '..2026-02-01', 'product' => 'a', 'platform' => 'shopee', 'shop' => '{shop}', 'action' => 'push', 'status' => 'failed', 'user' => 'a', 'message' => 'a'], []],
    'product mapping' => [MarketplaceProductMappingController::class, 'index', ['product' => 'a', 'platform' => 'shopee', 'shop' => '{shop}', 'matching' => 'matched', 'platform_category' => TableColumn::FILLED], []],
    'product matching: matched' => [ProductMatchingController::class, 'index', ['platform' => 'shopee', 'shop' => '{shop}', 'listing' => 'a', 'product' => 'a', 'match' => 'manual', 'status' => 'a', 'price' => '1', 'quantity' => '1'], ['tab' => 'matched']],
    'product matching: ignored' => [ProductMatchingController::class, 'index', ['listing' => 'a', 'reason' => 'a'], ['tab' => 'ignored']],
    'product matching: not listed' => [ProductMatchingController::class, 'index', ['sku' => 'a', 'name' => 'a'], ['tab' => 'not_listed']],
]);

test('product matching: a header filter narrows the tab rows, not the tab counts; the sort orders them', function () {
    $user = User::factory()->create();
    $shopee = tqShop('Shopee');
    $lazada = tqShop('Lazada');
    foreach ([[$shopee, 'TQM-B'], [$shopee, 'TQM-A'], [$lazada, 'TQM-C'], [$shopee, 'OTHER']] as $i => [$shop, $sku]) {
        MarketplaceListing::create(['sales_platform_shop_id' => $shop->id, 'platform' => strtolower($shop->salesPlatform?->name ?? 'shopee'), 'item_id' => (string) ($i + 1), 'variant_id' => '', 'seller_sku' => $sku, 'is_active' => true]);
    }

    $props = tqMarketProps($user, ProductMatchingController::class, 'index', ['tab' => 'unmatched', 'f' => ['listing' => 'tqm-', 'platform' => 'shopee'], 'sort' => 'listing', 'dir' => 'desc']);

    expect(collect($props['rows']->items())->pluck('seller_sku')->all())->toBe(['TQM-B', 'TQM-A'])
        ->and($props['summary']['unmatched'])->toBe(4)
        ->and($props['filters']['f'])->toEqual(['listing' => 'tqm-', 'platform' => 'shopee']);
});

test('listing sync history: the platform header filter keeps the runs of that platform\'s shops', function () {
    $user = User::factory()->create();
    $shopee = tqShop('Shopee');
    $lazada = tqShop('Lazada');
    $run = fn (SalesPlatformShop $shop) => MarketplaceListingSyncRun::create(['sales_platform_shop_id' => $shop->id, 'trigger' => 'manual', 'status' => 'success', 'started_at' => now(), 'duration_ms' => 1000]);
    $mine = $run($lazada);
    $run($shopee);

    $props = tqMarketProps($user, MarketplaceListingSyncController::class, 'history', ['f' => ['platform' => 'lazada']]);

    expect(collect($props['runs']->items())->pluck('id')->all())->toBe([$mine->id]);
});

test('the platform product lists (Product Mapping) take their column filters and sorts', function (string $controller, string $method, string $platform) {
    Attribute::firstOrCreate(['code' => 'pname'], ['name' => 'Name', 'type' => 'text']);
    $user = User::factory()->create();
    foreach ([['product' => 'a', 'matching' => 'matched', "{$platform}_category" => TableColumn::FILLED], ['matching' => 'unmatched', "{$platform}_category" => TableColumn::EMPTY]] as $filters) {
        foreach (['product', null] as $sort) {
            $props = tqMarketProps($user, $controller, $method, ['f' => $filters, 'sort' => $sort, 'dir' => 'desc']);
            expect($props['filters']['f'])->toEqual($filters);
        }
    }
})->with([
    'lazada' => [LazadaAttributeMappingController::class, 'lazadaProducts', 'lazada'],
    'shopee' => [ShopeeAttributeMappingController::class, 'shopeeProducts', 'shopee'],
    'tiktok' => [TikTokAttributeMappingController::class, 'tiktokProducts', 'tiktok'],
    'woocommerce' => [WooCommerceAttributeMappingController::class, 'woocommerceProducts', 'woocommerce'],
]);

test('platform products: the header filters keep the mapped products whose SKU or name matches, sorted by SKU', function () {
    $user = User::factory()->create();
    $category = LazadaCategory::create(['id' => 990000001, 'name' => 'TQ Lazada', 'is_leaf' => true]);
    foreach (['TQP-B' => $category->id, 'TQP-A' => $category->id, 'TQP-C' => null] as $sku => $lazadaCategory) {
        Product::create(['sku' => $sku])->forceFill(['lazada_category_id' => $lazadaCategory])->save();
    }

    $props = tqMarketProps($user, LazadaAttributeMappingController::class, 'lazadaProducts', ['f' => ['product' => 'tqp-', 'lazada_category' => TableColumn::FILLED], 'sort' => 'product']);

    expect(collect($props['products']->items())->pluck('sku')->all())->toBe(['TQP-A', 'TQP-B']);
});

test('missing translations: the report rows take column header filters and a sort', function () {
    tqActAs('product_translations', 'list_product_translations');
    Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true]);
    $en = Locale::firstOrCreate(['code' => 'en'], ['display_name' => 'EN', 'enabled' => true]);
    Attribute::firstOrCreate(['code' => 'pname'], ['name' => 'Name', 'type' => 'text'])->forceFill(['is_locale_based' => true])->save();
    Cache::flush();
    foreach (['TQT-A' => true, 'TQT-B' => false, 'TQT-C' => true] as $sku => $enabled) {
        Product::create(['sku' => $sku, 'enabled' => $enabled]);
    }

    $props = test()->get('/catalog/product-translations?search=TQT-&f[status]=1&f[missing_locales]='.$en->id.'&sort=sku&dir=desc')
        ->assertOk()->viewData('page')['props'];

    expect(collect($props['rows'])->pluck('sku')->all())->toBe(['TQT-C', 'TQT-A'])
        ->and($props['filteredCount'])->toBe(2)
        ->and($props['filters']['sort'])->toBe('sku');
});

test('the marketplace category mapping lists take their column filters and sorts', function (string $method) {
    $user = User::factory()->create();
    foreach ([['id' => '1', 'name' => 'a', 'status' => '1', 'mapping' => 'a'], ['mapping' => TableColumn::EMPTY], ['mapping' => TableColumn::FILLED]] as $filters) {
        foreach (['id', 'name', 'status'] as $sort) {
            $props = tqMarketProps($user, CategoryController::class, $method, ['f' => $filters, 'sort' => $sort, 'dir' => 'desc', 'filter' => 'all']);
            expect($props['filters']['f'])->toEqual($filters);
        }
    }
})->with(['lazadaMapping', 'shopeeMapping', 'tiktokMapping', 'woocommerceMapping']);

test('lazada category mapping: filter by the mapped PIM category and by leaf', function () {
    $user = User::factory()->create();
    $leaf = LazadaCategory::create(['id' => 990000011, 'name' => 'TQ Leaf', 'is_leaf' => true]);
    LazadaCategory::create(['id' => 990000012, 'name' => 'TQ Other leaf', 'is_leaf' => true]);
    LazadaCategory::create(['id' => 990000013, 'name' => 'TQ Parent', 'is_leaf' => false]);
    $category = Category::create(['code' => 'TQCAT'.uniqid(), 'name' => 'TQ Mapped cat']);
    $category->forceFill(['lazada_category_id' => $leaf->id])->save();

    $ids = fn (array $f) => collect(tqMarketProps($user, CategoryController::class, 'lazadaMapping', ['filter' => 'all', 'search' => 'TQ', 'f' => $f])['categories']->items())->pluck('id')->all();

    expect($ids(['mapping' => 'mapped cat']))->toBe([$leaf->id])
        ->and($ids(['mapping' => TableColumn::EMPTY, 'status' => '1']))->toBe([990000012])
        ->and($ids(['status' => '0']))->toBe([990000013]);
});

test('attribute families, manage defaults: the column header filters and sort of the JSON list', function () {
    tqActAs('attribute_families', 'list_attribute_families');
    $root = Category::create(['code' => 'tqmd_root', 'name' => 'TQMD Root']);
    $sub = Category::create(['code' => 'tqmd_sub', 'name' => 'TQMD Sub', 'parent_id' => $root->id]);
    $alpha = AttributeFamily::create(['code' => 'tqmd_alpha', 'name' => 'TQMD Alpha']);
    $beta = AttributeFamily::create(['code' => 'tqmd_beta', 'name' => 'TQMD Beta']);
    foreach (['tqmd_g1' => $alpha, 'tqmd_g2' => $beta, 'tqmd_g3' => $alpha] as $code => $family) {
        $group = Category::create(['code' => $code, 'name' => strtoupper($code), 'parent_id' => $sub->id]);
        $group->attributeFamilies()->attach($family->id, ['sort_order' => 0]);
    }

    $rows = fn (array $query) => collect(test()->getJson('/catalog/attributeFamilies/default-assignments?'.http_build_query(['search' => 'tqmd', 'per_page' => 50] + $query))
        ->assertOk()->json('data'))->map(fn ($row) => $row['family_code'].'/'.$row['group_name'])->all();

    expect($rows(['f' => ['code' => 'beta']]))->toBe(['tqmd_beta/TQMD_G2'])
        ->and($rows(['f' => ['name' => 'alpha'], 'sort' => 'group', 'dir' => 'desc']))->toBe(['tqmd_alpha/TQMD_G3', 'tqmd_alpha/TQMD_G1'])
        ->and($rows(['f' => ['group' => 'g3']]))->toBe(['tqmd_alpha/TQMD_G3'])
        ->and(count($rows(['f' => ['group' => 'tqmd sub']])))->toBe(3);
});

test('product mapping: the product header filter takes (empty) / (not empty), every product having a SKU', function () {
    $user = User::factory()->create();
    Product::create(['sku' => 'TQPM-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $total = fn (string $value) => tqMarketProps($user, MarketplaceProductMappingController::class, 'index', ['f' => ['product' => $value]])['rows']->total();

    expect($total(TableColumn::EMPTY))->toBe(0)
        ->and($total(TableColumn::FILLED))->toBeGreaterThan(0);
});
