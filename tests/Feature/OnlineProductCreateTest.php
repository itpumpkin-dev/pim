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
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * สร้างสินค้าใหม่บนหน้าร้าน (OnlineProductCreateController): from the E-Commerce work grid, a PIM
 * product + a PIM category / brand bound to the shop's platform → a draft, then its edit page with
 * the platform category's attributes and options. Nothing is sent to the platform.
 */
function newListingUser(array $grants = [['marketplace', 'list_marketplace'], ['marketplace_shopee', 'push_products_shopee']]): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'NEW '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

beforeEach(function () {
    Http::fake();
    $shopee = SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()]);
    $lazada = SalesPlatform::firstOrCreate(['name' => 'Lazada'], ['code' => 'lazada_'.uniqid()]);
    $this->shop = SalesPlatformShop::create(['sales_platform_id' => $shopee->id, 'code' => 'shop_'.uniqid(), 'name' => 'NEW Shopee '.uniqid(), 'is_active' => true]);
    $this->lazadaShop = SalesPlatformShop::create(['sales_platform_id' => $lazada->id, 'code' => 'shop_'.uniqid(), 'name' => 'NEW Lazada '.uniqid(), 'is_active' => true]);

    ShopeeCategory::create(['id' => 990001, 'parent_id' => null, 'name' => 'Power Tools', 'is_leaf' => true]);
    ShopeeBrand::create(['id' => 880001, 'name' => 'Pumpkin']);
    ShopeeAttribute::create(['id' => 70001, 'name' => 'Voltage', 'input_type' => 1, 'options' => json_encode([
        ['value_id' => 11, 'name' => '220V', 'multi_lang' => []], ['value_id' => 12, 'name' => '110V', 'multi_lang' => []],
    ])]);
    ShopeeAttribute::create(['id' => 70002, 'name' => 'Model', 'input_type' => 3]);
    ShopeeCategoryAttribute::create(['category_id' => 990001, 'shopee_attribute_id' => 70002, 'mandatory' => false]);
    ShopeeCategoryAttribute::create(['category_id' => 990001, 'shopee_attribute_id' => 70001, 'mandatory' => true]);

    $this->category = Category::create(['code' => 'cat_'.uniqid(), 'name' => 'สว่าน', 'shopee_category_id' => 990001]);
    $this->unbound = Category::create(['code' => 'cat_'.uniqid(), 'name' => 'ไม่ได้ผูก']);
    $this->brand = Brand::create(['code' => 'br_'.uniqid(), 'name' => 'PUMPKIN', 'shopee_brand_id' => 880001]);
    $this->product = Product::create(['sku' => 'NEW-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
});

test('the create dialog lists only the shops the user may push to', function () {
    newListingUser();

    $shops = collect($this->getJson('/catalog/online-products/new/options')->assertOk()->json('shops'));

    expect($shops->pluck('id'))->toContain($this->shop->id)->not->toContain($this->lazadaShop->id)
        ->and($shops->firstWhere('id', $this->shop->id)['platform'])->toBe('shopee');
});

test('the pickers list the PIM categories and brands bound to the shop platform, and say which products are already on the shop', function () {
    newListingUser();
    $listed = Product::create(['sku' => $this->product->sku.'-L', 'type' => 'simple', 'enabled' => true]);
    MarketplaceListing::create(['sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '5001', 'variant_id' => '', 'product_id' => $listed->id, 'is_active' => true]);
    $url = fn ($type, $q) => '/catalog/online-products/new/lookup?'.http_build_query(['type' => $type, 'shop_id' => $this->shop->id, 'q' => $q]);

    $categories = collect($this->getJson($url('category', ''))->assertOk()->json())->pluck('id');
    $brands = collect($this->getJson($url('brand', 'PUMP'))->assertOk()->json())->pluck('id');
    $products = collect($this->getJson($url('product', $this->product->sku))->assertOk()->json())->keyBy('id');

    expect($categories)->toContain($this->category->id)->not->toContain($this->unbound->id)
        ->and($brands->all())->toBe([$this->brand->id])
        ->and($products[$this->product->id]['listed'])->toBeFalse()
        ->and($products[$listed->id]['listed'])->toBeTrue();
    // a shop the user may not create on
    $this->getJson('/catalog/online-products/new/lookup?'.http_build_query(['type' => 'category', 'shop_id' => $this->lazadaShop->id]))->assertForbidden();
});

test('creating keeps a draft with the platform category and brand, then opens its edit page with every category attribute and its options', function () {
    $user = newListingUser();

    $response = $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => $this->category->id, 'brand_id' => $this->brand->id,
    ]);

    $draft = MarketplaceNewListingDraft::firstOrFail();
    $response->assertRedirect("/catalog/online-products/new/{$draft->id}/edit");
    expect($draft->platform)->toBe('shopee')
        ->and($draft->platform_category_id)->toBe('990001')
        ->and($draft->platform_brand_id)->toBe('880001')
        ->and($draft->created_by)->toBe($user->id)
        ->and($draft->values['condition'] ?? null)->toBe('NEW');

    $this->get("/catalog/online-products/new/{$draft->id}/edit")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('catalog/online-products/new-edit')
            ->where('draft.platform_category', 'Power Tools')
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
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => $this->category->id, 'brand_id' => $this->brand->id,
    ])->assertRedirect("/catalog/online-products/new/{$draft->id}/edit");
    expect(MarketplaceNewListingDraft::count())->toBe(1);
});

test('a product already on the shop, or a category not bound to its platform, is refused', function () {
    newListingUser();
    MarketplaceListing::create(['sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '5002', 'variant_id' => '', 'product_id' => $this->product->id, 'is_active' => true]);
    $other = Product::create(['sku' => 'NEW-O-'.uniqid(), 'type' => 'simple', 'enabled' => true]);

    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => $this->category->id, 'brand_id' => $this->brand->id,
    ])->assertSessionHasErrors('product_id');
    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $other->id, 'category_id' => $this->unbound->id, 'brand_id' => $this->brand->id,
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
        'shop_id' => $this->shop->id, 'product_id' => $this->product->id, 'category_id' => $this->category->id, 'brand_id' => $this->brand->id,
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

test('the info dialog lists every PIM category and brand bound to the shop platform, with the platform one beside it', function () {
    newListingUser();

    $bound = $this->getJson('/catalog/online-products/new/bound?shop_id='.$this->shop->id)->assertOk()->json();

    expect(collect($bound['categories'])->firstWhere('code', $this->category->code))->toBe(['code' => $this->category->code, 'name' => 'สว่าน', 'platform' => 'Power Tools'])
        ->and(collect($bound['categories'])->pluck('code'))->not->toContain($this->unbound->code)
        ->and(collect($bound['brands'])->firstWhere('code', $this->brand->code)['platform'])->toBe('Pumpkin');
    $this->getJson('/catalog/online-products/new/bound?shop_id='.$this->lazadaShop->id)->assertForbidden();
});

test('a product disabled in PIM is refused, and a category is found by its translated name', function () {
    newListingUser();
    $off = Product::create(['sku' => 'NEW-OFF-'.uniqid(), 'type' => 'simple', 'enabled' => false]);
    $localeId = DB::table('locales')->insertGetId(['code' => 'xx_'.substr(uniqid(), -5), 'display_name' => 'Test', 'enabled' => true, 'created_at' => now()]);
    DB::table('category_translations')->insert(['category_id' => $this->category->id, 'locale_id' => $localeId, 'label' => 'Cordless drill', 'created_at' => now(), 'updated_at' => now()]);

    $this->post('/catalog/online-products/new', [
        'shop_id' => $this->shop->id, 'product_id' => $off->id, 'category_id' => $this->category->id, 'brand_id' => $this->brand->id,
    ])->assertSessionHasErrors('product_id');
    $found = $this->getJson('/catalog/online-products/new/lookup?'.http_build_query(['type' => 'category', 'shop_id' => $this->shop->id, 'q' => 'cordless']))->json();

    expect(collect($found)->pluck('id')->all())->toBe([$this->category->id])
        ->and(MarketplaceNewListingDraft::count())->toBe(0);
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
