<?php

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WorkGridView;
use App\Services\Catalog\WorkGridColumnQuery;
use Illuminate\Support\Facades\DB;

/**
 * ตารางงานแผนก › the column header filters (f[key]=value) and sorting (sort=key&dir=asc|desc),
 * done on the server over every row (WorkGridColumnQuery).
 */
function wgfUser(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'WGF '.uniqid()]);
    $user->roles()->attach($role->id);
    DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'work_grids', 'action' => 'list_work_grids', 'granted' => true]);
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function wgfValue(Product $product, Attribute $attribute, string $value): void
{
    DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $attribute->id, 'value' => $value]);
}

beforeEach(function () {
    $this->user = wgfUser();
    $this->name = Attribute::where('code', 'pname')->first() ?? Attribute::create(['code' => 'pname', 'type' => 'text']);
    $this->text = Attribute::create(['code' => 'wgf_text_'.uniqid(), 'type' => 'text']);
    $this->number = Attribute::create(['code' => 'wgf_num_'.uniqid(), 'type' => 'number']);
    $this->select = Attribute::create(['code' => 'wgf_sel_'.uniqid(), 'type' => 'select']);
    $this->multi = Attribute::create(['code' => 'wgf_multi_'.uniqid(), 'type' => 'multiselect']);
    $this->flag = Attribute::create(['code' => 'wgf_bool_'.uniqid(), 'type' => 'boolean']);
    $this->image = Attribute::create(['code' => 'wgf_img_'.uniqid(), 'type' => 'image']);
    // option labels sort the other way round from their codes
    AttributeOption::create(['attribute_id' => $this->select->id, 'code' => 'a', 'admin_label' => 'Zebra', 'sort_order' => 1]);
    AttributeOption::create(['attribute_id' => $this->select->id, 'code' => 'b', 'admin_label' => 'Apple', 'sort_order' => 2]);

    $this->p1 = Product::create(['sku' => 'WGF-1', 'type' => 'simple', 'enabled' => true]);
    $this->p2 = Product::create(['sku' => 'WGF-2', 'type' => 'simple', 'enabled' => true]);
    $this->p3 = Product::create(['sku' => 'WGF-3', 'type' => 'simple', 'enabled' => true]);
    wgfValue($this->p1, $this->name, 'สว่านไฟฟ้า');
    wgfValue($this->p2, $this->name, 'Hammer');
    wgfValue($this->p1, $this->text, 'red 100% cotton');
    wgfValue($this->p2, $this->text, 'blue');
    wgfValue($this->p3, $this->text, '  ');
    wgfValue($this->p1, $this->number, '10');
    wgfValue($this->p2, $this->number, '9');
    wgfValue($this->p1, $this->select, 'a');
    wgfValue($this->p2, $this->select, 'b');
    wgfValue($this->p1, $this->multi, '["x","y"]');
    wgfValue($this->p2, $this->multi, '["xy"]');
    wgfValue($this->p1, $this->flag, '1');
    wgfValue($this->p2, $this->flag, '0');
    wgfValue($this->p3, $this->image, 'products/a.jpg');

    $this->grid = WorkGridView::create(['name' => 'WGF', 'created_by' => $this->user->id, 'columns' => [
        $this->text->id, $this->number->id, $this->select->id, $this->multi->id, $this->flag->id, $this->image->id,
    ]]);
    $this->props = fn (string $query = '') => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$this->grid->id}&search=WGF-&{$query}"));
    $this->skus = fn (string $query = '') => collect(($this->props)($query)['rows']['data'])->pluck('sku')->all();
});

test('each filter type narrows the rows, over every page', function () {
    $empty = WorkGridColumnQuery::EMPTY;
    $filled = WorkGridColumnQuery::FILLED;

    expect(($this->skus)('f[sku]=gf-2'))->toBe(['WGF-2'])
        ->and(($this->skus)('f[name]='.urlencode('สว่าน')))->toBe(['WGF-1'])
        // contains, % taken as itself
        ->and(($this->skus)("f[attr_{$this->text->id}]=".urlencode('100%')))->toBe(['WGF-1'])
        ->and(($this->skus)("f[attr_{$this->text->id}]={$empty}"))->toBe(['WGF-3'])
        ->and(($this->skus)("f[attr_{$this->text->id}]={$filled}"))->toBe(['WGF-1', 'WGF-2'])
        ->and(($this->skus)("f[attr_{$this->select->id}]=b"))->toBe(['WGF-2'])
        // one code of the list, not a part of another code
        ->and(($this->skus)("f[attr_{$this->multi->id}]=x"))->toBe(['WGF-1'])
        ->and(($this->skus)("f[attr_{$this->flag->id}]=0"))->toBe(['WGF-2'])
        ->and(($this->skus)("f[attr_{$this->image->id}]={$filled}"))->toBe(['WGF-3'])
        // filters add up
        ->and(($this->skus)("f[attr_{$this->text->id}]={$filled}&f[attr_{$this->select->id}]=a"))->toBe(['WGF-1']);
});

test('the counts follow the filters, and the page says which apply', function () {
    $props = ($this->props)("f[attr_{$this->select->id}]=a&f[nope]=1&f[sku]=");

    expect($props['counts']['all'])->toBe(1)
        ->and($props['rows']['total'])->toBe(1)
        // an unknown key and an empty value are left out
        ->and((array) $props['filters']['columns'])->toBe(["attr_{$this->select->id}" => 'a']);
});

test('a column the user does not show, or may not see, is not filtered or sorted by', function () {
    // only the text column shown
    DB::table('work_grid_user_columns')->insert(['user_id' => $this->user->id, 'work_grid_view_id' => $this->grid->id, 'attribute_ids' => json_encode([$this->text->id])]);

    $props = ($this->props)("f[attr_{$this->select->id}]=a&sort=attr_{$this->number->id}");
    expect($props['rows']['total'])->toBe(3)
        ->and((array) $props['filters']['columns'])->toBe([])
        ->and($props['filters']['sort'])->toBeNull();
});

test('sorting: text, numbers as numbers, options by their name, empty last both ways; the grid order after', function () {
    expect(($this->skus)("sort=attr_{$this->text->id}"))->toBe(['WGF-2', 'WGF-1', 'WGF-3'])
        ->and(($this->skus)("sort=attr_{$this->text->id}&dir=desc"))->toBe(['WGF-1', 'WGF-2', 'WGF-3'])
        ->and(($this->skus)("sort=attr_{$this->number->id}"))->toBe(['WGF-2', 'WGF-1', 'WGF-3'])
        // Apple (b) before Zebra (a)
        ->and(($this->skus)("sort=attr_{$this->select->id}"))->toBe(['WGF-2', 'WGF-1', 'WGF-3'])
        ->and(($this->skus)('sort=sku&dir=desc'))->toBe(['WGF-3', 'WGF-2', 'WGF-1'])
        ->and(($this->skus)('sort=name'))->toBe(['WGF-2', 'WGF-1', 'WGF-3'])
        ->and(($this->skus)('sort=progress&dir=desc')[2])->toBe('WGF-3');

    $props = ($this->props)('sort=sku&dir=desc');
    expect($props['filters']['sort'])->toBe('sku')->and($props['filters']['dir'])->toBe('desc')
        // an unknown or media column isn't a sort
        ->and(($this->props)("sort=attr_{$this->image->id}")['filters']['sort'])->toBeNull()
        ->and(($this->props)('sort=nope')['filters']['sort'])->toBeNull();
});

test('created on: a date range, either end open; a bad date is no filter', function () {
    $this->p1->forceFill(['created_at' => '2026-01-05 10:00:00'])->save();
    $this->p2->forceFill(['created_at' => '2026-02-10 23:59:00'])->save();
    $this->p3->forceFill(['created_at' => '2026-03-01 00:00:00'])->save();

    expect(($this->skus)('f[created_at]=2026-02-01..2026-02-10'))->toBe(['WGF-2'])
        ->and(($this->skus)('f[created_at]=2026-02-11..'))->toBe(['WGF-3'])
        ->and(($this->skus)('f[created_at]=..2026-01-31'))->toBe(['WGF-1'])
        ->and(($this->skus)('f[created_at]=2026-13-01..'))->toHaveCount(3);
});

test('the columns carry their filter type, and the select columns their options', function () {
    $props = ($this->props)();
    $columns = collect($props['current']['columns'])->keyBy('id');

    expect($columns[$this->text->id]['filter'])->toBe('text')
        ->and($columns[$this->select->id]['filter'])->toBe('option')
        ->and($columns[$this->flag->id]['filter'])->toBe('boolean')
        ->and($columns[$this->image->id]['filter'])->toBe('presence')
        ->and($columns[$this->image->id]['sortable'])->toBeFalse()
        // the options come as the filter opens
        ->and($props)->not->toHaveKey('filterOptions');
    $this->getJson("/catalog/work-grids/{$this->grid->id}/filter-options/{$this->select->id}")->assertOk()
        ->assertExactJson(['options' => [['value' => 'a', 'label' => 'Zebra'], ['value' => 'b', 'label' => 'Apple']]]);
    // not a column of the grid; a grid the user can't open
    $this->getJson("/catalog/work-grids/{$this->grid->id}/filter-options/{$this->name->id}")->assertNotFound();
    // made by someone else, not ticked for the user's role
    $hidden = WorkGridView::create(['name' => 'Hidden', 'created_by' => User::factory()->create()->id, 'columns' => [$this->select->id]]);
    $this->getJson("/catalog/work-grids/{$hidden->id}/filter-options/{$this->select->id}")->assertForbidden();
});

test('E-Commerce grid: its own columns filter and sort, and the platform / shop counts follow', function () {
    $platform = SalesPlatform::firstOrCreate(['name' => 'WooCommerce'], ['code' => 'woocommerce_'.uniqid()]);
    $shopB = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'wgf_'.uniqid(), 'name' => 'B shop']);
    $shopA = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'wgf_'.uniqid(), 'name' => 'A shop']);
    $listing = fn (SalesPlatformShop $shop, Product $product, string $item, bool $active) => MarketplaceListing::create([
        'sales_platform_shop_id' => $shop->id, 'platform' => 'woocommerce', 'item_id' => $item, 'variant_id' => '',
        'seller_sku' => $product->sku, 'name' => 'Listing '.$item, 'status' => $active ? 'publish' : 'draft', 'is_active' => $active, 'product_id' => $product->id,
    ]);
    $l1 = $listing($shopB, $this->p1, '7001', true);
    $l2 = $listing($shopA, $this->p2, '7002', false);
    $grid = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $this->user->id, 'columns' => [$this->select->id]]);
    $props = fn (string $query) => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$grid->id}&{$query}"));
    $ids = fn (string $query) => collect($props($query)['rows']['data'])->pluck('id')->all();

    expect($ids('f[item_id]=7002'))->toBe([$l2->id])
        ->and($ids('f[listing_status]=inactive'))->toBe([$l2->id])
        ->and($ids('f[name]='.urlencode('สว่าน')))->toBe([$l1->id])
        ->and($ids("f[attr_{$this->select->id}]=a"))->toBe([$l1->id])
        // by shop name: A shop first
        ->and($ids('sort=shop'))->toBe([$l2->id, $l1->id])
        ->and($ids('sort=item_id&dir=desc'))->toBe([$l2->id, $l1->id]);

    $narrowed = $props('f[item_id]=7001');
    expect($narrowed['platformCounts']['woocommerce'])->toBe(1)
        ->and(collect($narrowed['shopOptions'])->pluck('id')->all())->toBe([$shopB->id])
        ->and($narrowed['counts']['all'])->toBe(1);
});

test('E-Commerce grid: the item\'s category and brand on the platform show, filter and sort', function () {
    $platform = SalesPlatform::firstOrCreate(['name' => 'WooCommerce'], ['code' => 'woocommerce_'.uniqid()]);
    $shop = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'wgf_'.uniqid(), 'name' => 'Cat shop']);
    $listing = fn (Product $product, string $item) => MarketplaceListing::create([
        'sales_platform_shop_id' => $shop->id, 'platform' => 'woocommerce', 'item_id' => $item, 'variant_id' => '',
        'seller_sku' => $product->sku, 'name' => 'Listing '.$item, 'status' => 'publish', 'is_active' => true, 'product_id' => $product->id,
    ]);
    $drill = $listing($this->p1, '7101');
    $hammer = $listing($this->p2, '7102');
    $none = $listing($this->p3, '7103');
    foreach ([['7101', 'Power Drills', 'PUMPKIN'], ['7102', 'Hammers', 'Arca']] as [$item, $category, $brand]) {
        DB::table('marketplace_listing_details')->insert([
            'sales_platform_shop_id' => $shop->id, 'platform' => 'woocommerce', 'item_id' => $item,
            'category_name' => $category, 'brand_name' => $brand, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $grid = WorkGridView::create(['name' => 'Online cat', 'is_ecommerce' => true, 'created_by' => $this->user->id, 'columns' => []]);
    $rows = fn (string $query = '') => collect(inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$grid->id}&shop={$shop->id}&{$query}"))['rows']['data']);
    $ids = fn (string $query) => $rows($query)->pluck('id')->all();

    expect($rows()->firstWhere('id', $drill->id))->toMatchArray(['category' => 'Power Drills', 'brand' => 'PUMPKIN'])
        ->and($rows()->firstWhere('id', $none->id))->toMatchArray(['category' => null, 'brand' => null])
        ->and($ids('f[category]=drill'))->toBe([$drill->id])
        ->and($ids('f[brand]=arca'))->toBe([$hammer->id])
        ->and($ids('f[brand]=__empty__'))->toBe([$none->id])
        // empty last
        ->and($ids('sort=category'))->toBe([$hammer->id, $drill->id, $none->id])
        ->and($ids('sort=brand&dir=desc'))->toBe([$drill->id, $hammer->id, $none->id]);
});

test('the ALL grid shows, filters and sorts by each other grid\'s status', function () {
    $all = WorkGridView::create(['name' => WorkGridView::ALL_NAME, 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    // done when its one column is filled; WGF-2 set by hand
    $sourcing = WorkGridView::create(['name' => 'Sourcing', 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    DB::table('work_grid_statuses')->insert(['work_grid_view_id' => $sourcing->id, 'product_id' => $this->p2->id, 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);
    $online = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $this->user->id]);
    $props = fn (string $query = '') => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$all->id}&search=WGF-&{$query}"));
    $skus = fn (string $query) => collect($props($query)['rows']['data'])->pluck('sku')->all();
    $key = "grid_{$sourcing->id}";

    $page = $props();
    $shown = collect($page['current']['status_grids'])->pluck('id');
    $rows = collect($page['rows']['data'])->keyBy('sku');
    $status = fn (string $sku) => ((array) $rows[$sku]['grid_statuses'])[$sourcing->id];
    // the other grids, E-Commerce ones too: not ALL itself
    expect($shown)->toContain($sourcing->id, $this->grid->id, $online->id)->not->toContain($all->id)
        ->and($status('WGF-1'))->toBe(['status' => 'done', 'manual' => false])
        ->and($status('WGF-2'))->toBe(['status' => 'in_progress', 'manual' => true])
        ->and($status('WGF-3'))->toBe(['status' => 'not_started', 'manual' => false]);

    expect($skus("f[{$key}]=done"))->toBe(['WGF-1'])
        ->and($skus("f[{$key}]=in_progress"))->toBe(['WGF-2'])
        ->and($skus("f[{$key}]=nope"))->toBe(['WGF-1', 'WGF-2', 'WGF-3'])
        ->and($props("f[{$key}]=not_started")['counts']['all'])->toBe(1)
        ->and($skus("sort={$key}"))->toBe(['WGF-3', 'WGF-2', 'WGF-1'])
        ->and($skus("sort={$key}&dir=desc"))->toBe(['WGF-1', 'WGF-2', 'WGF-3']);

    // another grid has no such columns: the key does nothing there
    $other = inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$this->grid->id}&search=WGF-&f[{$key}]=done&sort={$key}"));
    expect($other['current']['status_grids'])->toBe([])
        ->and($other['rows']['total'])->toBe(3)
        ->and($other['filters']['sort'])->toBeNull();
});

test('the ALL grid: an E-Commerce grid\'s status sums up the product\'s listings, and the overall status sums up the grids', function () {
    $this->grid->delete();
    $all = WorkGridView::create(['name' => WorkGridView::ALL_NAME, 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    // Sourcing: WGF-1 done (filled), WGF-2 done by hand, WGF-3 not started (blank)
    $sourcing = WorkGridView::create(['name' => 'Sourcing', 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    DB::table('work_grid_statuses')->insert(['work_grid_view_id' => $sourcing->id, 'product_id' => $this->p2->id, 'status' => 'done', 'created_at' => now(), 'updated_at' => now()]);
    $online = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $this->user->id]);
    $platform = SalesPlatform::firstOrCreate(['name' => 'WooCommerce'], ['code' => 'woocommerce_'.uniqid()]);
    $shop = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'wgf_'.uniqid(), 'name' => 'Shop']);
    $listing = fn (Product $product, string $item) => MarketplaceListing::create([
        'sales_platform_shop_id' => $shop->id, 'platform' => 'woocommerce', 'item_id' => $item, 'variant_id' => '',
        'seller_sku' => $product->sku, 'name' => 'Listing '.$item, 'status' => 'publish', 'is_active' => true, 'product_id' => $product->id,
    ]);
    // WGF-1: one listing done, one set back to not started — in progress; WGF-2: done; WGF-3: none — not started
    $listing($this->p1, '8001');
    $back = $listing($this->p1, '8002');
    $listing($this->p2, '8003');
    DB::table('work_grid_listing_statuses')->insert(['work_grid_view_id' => $online->id, 'marketplace_listing_id' => $back->id, 'status' => 'not_started', 'created_at' => now(), 'updated_at' => now()]);

    $props = fn (string $query = '') => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$all->id}&search=WGF-&{$query}"));
    $skus = fn (string $query) => collect($props($query)['rows']['data'])->pluck('sku')->all();
    $page = $props();
    $rows = collect($page['rows']['data'])->keyBy('sku');
    $onlineOf = fn (string $sku) => ((array) $rows[$sku]['grid_statuses'])[$online->id];

    expect(collect($page['current']['status_grids'])->firstWhere('id', $online->id)['is_ecommerce'])->toBeTrue()
        ->and($onlineOf('WGF-1'))->toBe(['status' => 'in_progress', 'manual' => false])
        ->and($onlineOf('WGF-2'))->toBe(['status' => 'done', 'manual' => false])
        ->and($onlineOf('WGF-3'))->toBe(['status' => 'not_started', 'manual' => false])
        // overall: done + in progress; done + done; not started + not started
        ->and($rows->map(fn ($r) => $r['all_status'])->all())->toBe(['WGF-1' => 'in_progress', 'WGF-2' => 'done', 'WGF-3' => 'not_started']);

    $key = "grid_{$online->id}";
    expect($skus("f[{$key}]=done"))->toBe(['WGF-2'])
        ->and($skus("f[{$key}]=not_started"))->toBe(['WGF-3'])
        ->and($skus("sort={$key}&dir=desc"))->toBe(['WGF-2', 'WGF-1', 'WGF-3'])
        ->and($skus('f[all_status]=in_progress'))->toBe(['WGF-1'])
        ->and($props('f[all_status]=done')['counts']['all'])->toBe(1)
        ->and($skus('sort=all_status'))->toBe(['WGF-3', 'WGF-1', 'WGF-2'])
        ->and($props('sort=all_status')['filters']['sort'])->toBe('all_status');
});
