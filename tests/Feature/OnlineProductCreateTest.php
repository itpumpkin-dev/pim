<?php

use App\Models\Brand;
use App\Models\Category;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceNewListingDraft;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeAttribute;
use App\Models\ShopeeBrand;
use App\Models\ShopeeCategory;
use App\Models\ShopeeCategoryAttribute;
use App\Models\User;
use App\Models\WorkGridView;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * สร้างสินค้าใหม่บนหน้าร้าน (OnlineProductCreateController): from the E-Commerce work grid, a PIM
 * product + the platform's own category and brand → a draft, then its edit page with
 * the platform category's attributes and options. Nothing is sent to the platform.
 */
/** with an E-Commerce grid of their own (Manage) unless $grid is false: creating needs one at Edit or up */
function newListingUser(array $grants = [['marketplace', 'list_marketplace'], ['marketplace_shopee', 'push_products_shopee']], bool $grid = true): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'NEW '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    if ($grid) {
        WorkGridView::create(['name' => 'Online '.uniqid(), 'is_ecommerce' => true, 'created_by' => $user->id]);
    }
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

beforeEach(function () {
    Http::fake();
    $shopee = SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()]);
    $lazada = SalesPlatform::firstOrCreate(['name' => 'Lazada'], ['code' => 'lazada_'.uniqid()]);
    $this->shop = SalesPlatformShop::create(['sales_platform_id' => $shopee->id, 'code' => 'shop_'.uniqid(), 'name' => 'NEW Shopee '.uniqid(), 'is_active' => true]);
    $this->lazadaShop = SalesPlatformShop::create(['sales_platform_id' => $lazada->id, 'code' => 'shop_'.uniqid(), 'name' => 'NEW Lazada '.uniqid(), 'is_active' => true]);

    ShopeeCategory::create(['id' => 990000, 'parent_id' => null, 'name' => 'Tools', 'is_leaf' => false]);
    ShopeeCategory::create(['id' => 990001, 'parent_id' => 990000, 'name' => 'Power Tools', 'is_leaf' => true]);
    ShopeeCategory::create(['id' => 990002, 'parent_id' => 990000, 'name' => 'Hand Tools', 'is_leaf' => true]);
    ShopeeBrand::create(['id' => 880001, 'name' => 'Pumpkin']);
    ShopeeAttribute::create(['id' => 70001, 'name' => 'Voltage', 'input_type' => 1, 'options' => json_encode([
        ['value_id' => 11, 'name' => '220V', 'multi_lang' => []], ['value_id' => 12, 'name' => '110V', 'multi_lang' => []],
    ])]);
    ShopeeAttribute::create(['id' => 70002, 'name' => 'Model', 'input_type' => 3]);
    ShopeeCategoryAttribute::create(['category_id' => 990001, 'shopee_attribute_id' => 70002, 'mandatory' => false]);
    ShopeeCategoryAttribute::create(['category_id' => 990001, 'shopee_attribute_id' => 70001, 'mandatory' => true]);

    $this->category = Category::create(['code' => 'cat_'.uniqid(), 'name' => 'สว่าน', 'shopee_category_id' => 990001]);
    $this->brand = Brand::create(['code' => 'br_'.uniqid(), 'name' => 'PUMPKIN', 'shopee_brand_id' => 880001]);
    $this->product = Product::create(['sku' => 'NEW-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
});

test('the create dialog lists only the shops the user may push to', function () {
    newListingUser();

    $shops = collect($this->getJson('/catalog/online-products/new/options')->assertOk()->json('shops'));

    expect($shops->pluck('id'))->toContain($this->shop->id)->not->toContain($this->lazadaShop->id)
        ->and($shops->firstWhere('id', $this->shop->id)['platform'])->toBe('shopee');
});

test('the pickers list the platform leaf categories with their path and its brands, and say which products are already on the shop', function () {
    newListingUser();
    $listed = Product::create(['sku' => $this->product->sku.'-L', 'type' => 'simple', 'enabled' => true]);
    MarketplaceListing::create(['sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '5001', 'variant_id' => '', 'product_id' => $listed->id, 'is_active' => true]);
    $url = fn ($type, $q) => '/catalog/online-products/new/lookup?'.http_build_query(['type' => $type, 'shop_id' => $this->shop->id, 'q' => $q]);

    $categories = collect($this->getJson($url('category', 'tools'))->assertOk()->json());
    $brands = collect($this->getJson($url('brand', 'PUMP'))->assertOk()->json())->pluck('id');
    $products = collect($this->getJson($url('product', $this->product->sku))->assertOk()->json())->keyBy('id');

    // ids as text
    expect($categories->pluck('id')->all())->toBe(['990002', '990001'])
        ->and($categories->firstWhere('id', '990001')['name'])->toBe('Tools > Power Tools')
        ->and($brands->all())->toBe(['880001'])
        // Shopee takes a product without a brand
        ->and(collect($this->getJson($url('brand', ''))->json())->pluck('id')->first())->toBe('0')
        ->and($products[$this->product->id]['listed'])->toBeFalse()
        ->and($products[$listed->id]['listed'])->toBeTrue();
    // a shop the user may not create on
    $this->getJson('/catalog/online-products/new/lookup?'.http_build_query(['type' => 'category', 'shop_id' => $this->lazadaShop->id]))->assertForbidden();
});

test('creating keeps a draft with the platform category and brand, then opens its edit page with every category attribute and its options', function () {
    $user = newListingUser();

    $response = $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => '990001', 'brand_id' => '880001',
    ]);

    $draft = MarketplaceNewListingDraft::firstOrFail();
    $response->assertRedirect("/catalog/online-products/new/{$draft->id}/edit");
    expect($draft->platform)->toBe('shopee')
        ->and($draft->platform_category_id)->toBe('990001')
        ->and($draft->platform_brand_id)->toBe('880001')
        // the PIM ones bound to them, kept beside them
        ->and($draft->category_id)->toBe($this->category->id)
        ->and($draft->brand_id)->toBe($this->brand->id)
        ->and($draft->created_by)->toBe($user->id)
        ->and($draft->values['condition'] ?? null)->toBe('NEW');

    $this->get("/catalog/online-products/new/{$draft->id}/edit")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('catalog/online-products/new-edit')
            ->where('draft.platform_category', 'Tools > Power Tools')
            ->where('draft.platform_brand', 'Pumpkin')
            ->where('attributesSynced', true)
            ->has('attributes', 2)
            // the mandatory one first
            ->where('attributes.0.key', 'attr:70001')
            ->where('attributes.0.mandatory', true)
            ->where('attributes.0.type', 'select')
            ->where('attributes.0.options', [['value' => '11', 'label' => '220V'], ['value' => '12', 'label' => '110V']])
            ->where('attributes.1.type', 'text'));

    // picking the same product + shop again opens that draft
    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => '990001', 'brand_id' => '880001',
    ])->assertRedirect("/catalog/online-products/new/{$draft->id}/edit");
    expect(MarketplaceNewListingDraft::count())->toBe(1);
});

test('a product already on the shop, or a category that is not a leaf, is refused', function () {
    newListingUser();
    MarketplaceListing::create(['sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '5002', 'variant_id' => '', 'product_id' => $this->product->id, 'is_active' => true]);
    $other = Product::create(['sku' => 'NEW-O-'.uniqid(), 'type' => 'simple', 'enabled' => true]);

    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => '990001', 'brand_id' => '880001',
    ])->assertSessionHasErrors('product_id');
    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $other->id, 'category_id' => '990000', 'brand_id' => '880001',
    ])->assertSessionHasErrors('category_id');
    // an id past the bigint key is just not found, not a failing query
    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $other->id, 'category_id' => '99999999999999999999', 'brand_id' => '99999999999999999999',
    ])->assertSessionHasErrors('category_id');

    expect(MarketplaceNewListingDraft::count())->toBe(0);
});

test('saving the draft keeps the page fields and the category attributes only, and checks the images', function () {
    newListingUser();
    ShopeeAttribute::create(['id' => 70003, 'name' => 'Size', 'input_type' => 5]);
    ShopeeCategoryAttribute::create(['category_id' => 990001, 'shopee_attribute_id' => 70003, 'mandatory' => false]);
    $draft = MarketplaceNewListingDraft::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'product_id' => $this->product->id,
        'category_id' => $this->category->id, 'brand_id' => $this->brand->id, 'platform_category_id' => '990001', 'platform_brand_id' => '880001',
        'values' => ['name' => 'Old'],
    ]);
    $url = "/catalog/online-products/new/{$draft->id}";

    $this->put($url, ['values' => [
        'name' => 'สว่านไร้สาย', 'price' => '150000', 'attr:70001' => '11', 'attr:70003' => '["S","XL"]', 'attr:99999' => 'x', 'stock' => '9',
        'images' => '["https:\/\/img.test\/1.jpg"]',
    ]])->assertSessionHasNoErrors();

    expect($draft->fresh()->values)->toBe([
        'name' => 'สว่านไร้สาย', 'price' => '150000', 'attr:70001' => '11', 'attr:70003' => '["S","XL"]', 'images' => '["https://img.test/1.jpg"]',
    ]);

    $this->put($url, ['values' => ['images' => '["ftp://x/1.jpg"]']])->assertSessionHasErrors('values.images');
    $this->put($url, ['values' => ['images' => json_encode(array_fill(0, 10, 'https://img.test/a.jpg'))]])->assertSessionHasErrors('values.images');
});

test('without the platform push permission there is no creating, opening or discarding a draft', function () {
    newListingUser([['marketplace', 'list_marketplace']]);
    $draft = MarketplaceNewListingDraft::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'product_id' => $this->product->id,
        'platform_category_id' => '990001', 'values' => [],
    ]);

    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => '990001', 'brand_id' => '880001',
    ])->assertForbidden();
    $this->get("/catalog/online-products/new/{$draft->id}/edit")->assertForbidden();
    $this->delete("/catalog/online-products/new/{$draft->id}")->assertForbidden();
    expect($this->getJson('/catalog/online-products/new/options')->json('shops'))->toBe([]);
});

test('a draft can be discarded', function () {
    newListingUser();
    $draft = MarketplaceNewListingDraft::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'product_id' => $this->product->id,
        'platform_category_id' => '990001', 'values' => [],
    ]);

    $this->delete("/catalog/online-products/new/{$draft->id}")->assertRedirect('/catalog/work-grids');

    expect(MarketplaceNewListingDraft::count())->toBe(0);
});

test('a product disabled in PIM is refused; a platform category no PIM one is bound to is fine', function () {
    newListingUser();
    $off = Product::create(['sku' => 'NEW-OFF-'.uniqid(), 'type' => 'simple', 'enabled' => false]);

    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $off->id, 'category_id' => '990001', 'brand_id' => '880001',
    ])->assertSessionHasErrors('product_id');
    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => '990002', 'brand_id' => '0',
    ])->assertSessionHasNoErrors();

    $draft = MarketplaceNewListingDraft::sole();
    expect([$draft->platform_category_id, $draft->category_id, $draft->platform_brand_id, $draft->brand_id])->toBe(['990002', null, '0', null]);
    $this->get("/catalog/online-products/new/{$draft->id}/edit")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('draft.platform_brand', 'No brand (ไม่มีแบรนด์)')->where('draft.category', null));
});

test('a select attribute takes only its options, and an attribute the category no longer has is dropped on saving', function () {
    newListingUser();
    $draft = MarketplaceNewListingDraft::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'product_id' => $this->product->id,
        'platform_category_id' => '990001', 'values' => ['name' => 'X', 'attr:55555' => 'gone'],
    ]);
    $url = "/catalog/online-products/new/{$draft->id}";

    $this->put($url, ['values' => ['attr:70001' => '999']])->assertSessionHasErrors('values.attr:70001');
    $this->put($url, ['values' => ['attr:70001' => '12']])->assertSessionHasNoErrors();

    expect($draft->fresh()->values)->toBe(['name' => 'X', 'attr:70001' => '12']);
});

test('creating needs an E-Commerce grid at Edit or up: a View-only one is not enough', function () {
    $owner = User::factory()->create();
    WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $owner->id]);
    $base = [['marketplace', 'list_marketplace'], ['marketplace_shopee', 'push_products_shopee'], ['work_grids', 'list_work_grids']];
    // list_work_grids on every grid
    $everyGrid = fn (User $u) => DB::table('work_grid_system_role_settings')->insert(['role_id' => $u->roles()->first()->id, 'view_mode' => 'all', 'created_at' => now(), 'updated_at' => now()]);

    // nothing to edit with: View
    $everyGrid(newListingUser($base, grid: false));
    expect($this->getJson('/catalog/online-products/new/options')->json('shops'))->toBe([]);
    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => '990001', 'brand_id' => '880001',
    ])->assertForbidden();

    // Edit Work Status: Edit
    $everyGrid(newListingUser([...$base, ['work_grids', 'edit_work_status']], grid: false));
    expect($this->getJson('/catalog/online-products/new/options')->json('shops.*.id'))->toBe([$this->shop->id]);
});

test('ฉบับร่างสินค้า: the listing search page lists the drafts the user may open, with the platform category / brand', function () {
    $user = newListingUser();
    $draft = MarketplaceNewListingDraft::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'product_id' => $this->product->id,
        'category_id' => $this->category->id, 'brand_id' => $this->brand->id, 'platform_category_id' => '990001', 'platform_brand_id' => '880001',
        'values' => ['name' => 'สว่านไร้สาย'], 'created_by' => $user->id, 'updated_by' => $user->id,
    ]);
    // on a shop the user may not push to: not listed
    MarketplaceNewListingDraft::create([
        'sales_platform_shop_id' => $this->lazadaShop->id, 'platform' => 'lazada', 'product_id' => $this->product->id, 'platform_category_id' => '1', 'values' => [],
    ]);

    $props = fn (array $query) => inertiaPropsWithDeferred($this->get('/catalog/marketplace/listing-search?'.http_build_query($query)));
    $drafts = $props(['view' => 'drafts']);

    expect($drafts['list'])->toBeNull()
        ->and($drafts['drafts'])->toHaveCount(1)
        ->and($drafts['drafts'][0])->toMatchArray([
            'id' => $draft->id, 'sku' => $this->product->sku, 'name' => 'สว่านไร้สาย', 'shop' => $this->shop->name,
            'platform_brand' => 'Pumpkin', 'category' => 'สว่าน', 'brand' => 'PUMPKIN',
        ])
        ->and($drafts['drafts'][0]['platform_category'])->toContain('Power Tools')
        ->and($props([])['drafts'])->toBeNull();
});
