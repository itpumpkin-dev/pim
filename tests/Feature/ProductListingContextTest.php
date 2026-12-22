<?php

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The product page / edit page opened from the E-Commerce work grid (?listing=): the listing's
 * values next to the PIM fields its push reads (ListingFieldComparison).
 */
function plcUser(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'PLC '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach (['list_products', 'edit_products'] as $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'products', 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function plcValue(Product $product, Attribute $attribute, string $value): void
{
    DB::table('product_values')->insert(['product_id' => $product->id, 'attribute_id' => $attribute->id, 'value' => $value]);
}

beforeEach(function () {
    plcUser();
    $platform = SalesPlatform::firstOrCreate(['name' => 'Lazada'], ['code' => 'lazada_'.uniqid()]);
    $this->shop = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'PLC Shop']);
    $this->product = Product::create(['sku' => 'PLC-'.uniqid(), 'type' => 'simple', 'enabled' => true]);

    $this->name = Attribute::create(['code' => 'plc_name_'.uniqid(), 'type' => 'text']);
    $this->price = Attribute::create(['code' => 'plc_price_'.uniqid(), 'type' => 'text']);
    $this->color = Attribute::create(['code' => 'plc_color_'.uniqid(), 'type' => 'select']);
    AttributeOption::create(['attribute_id' => $this->color->id, 'code' => 'red', 'admin_label' => 'Red']);
    $lazColor = LazadaAttribute::create(['name' => 'plc_color_'.uniqid(), 'label' => 'Color family', 'input_type' => 'singleSelect']);
    LazadaAttributeMapping::create(['attribute_id' => $this->name->id, 'target_field' => 'name', 'sort_order' => 0]);
    LazadaAttributeMapping::create(['attribute_id' => $this->price->id, 'target_field' => 'price', 'sort_order' => 0]);
    LazadaAttributeMapping::create(['attribute_id' => $this->color->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => $lazColor->name, 'sort_order' => 0]);

    plcValue($this->product, $this->name, 'Kettle 2L');
    plcValue($this->product, $this->price, '199');
    plcValue($this->product, $this->color, 'red');

    $this->listing = MarketplaceListing::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'lazada', 'item_id' => '9001', 'variant_id' => '1',
        'seller_sku' => 'S-1', 'name' => 'kettle 2l', 'status' => 'active', 'is_active' => true, 'price' => 249, 'product_id' => $this->product->id,
    ]);
    MarketplaceListingDetail::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'lazada', 'item_id' => '9001', 'name' => 'Kettle 2L',
        'attributes' => [['id' => $lazColor->name, 'name' => $lazColor->name, 'values' => ['Red']]],
    ]);
});

test('the product page opened with ?listing= shows the listing\'s value next to each mapped field', function () {
    $context = $this->get("/catalog/products/{$this->product->id}?listing={$this->listing->id}")->assertOk()
        ->viewData('page')['props']['listingContext'];

    expect($context['listing'])->toMatchArray(['id' => $this->listing->id, 'platform' => 'lazada', 'shop' => 'PLC Shop', 'item_id' => '9001'])
        ->and($context['fields'][$this->name->id][0])->toBe(['target' => 'name', 'label' => 'ชื่อสินค้า', 'platform' => ['text' => 'Kettle 2L'], 'state' => 'same'])
        ->and($context['fields'][$this->price->id][0])->toMatchArray(['state' => 'different', 'platform' => ['text' => '249.00']])
        // a select compares by its option's label
        ->and($context['fields'][$this->color->id][0])->toBe(['target' => 'attribute', 'label' => 'Color family', 'platform' => ['text' => 'Red'], 'state' => 'same'])
        ->and($context['summary'])->toBe(['same' => 2, 'different' => 1]);

    // the edit page too, with the platform's chips on
    $page = $this->get("/catalog/products/{$this->product->id}/edit?listing={$this->listing->id}")->assertOk()->viewData('page')['props'];
    expect($page['listingContext']['listing']['id'])->toBe($this->listing->id)->and($page['platformContext'])->toBe('lazada');
});

test('no comparison for a listing of another product', function () {
    $other = Product::create(['sku' => 'PLC-O-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    expect($this->get("/catalog/products/{$other->id}?listing={$this->listing->id}")->assertOk()->viewData('page')['props']['listingContext'])->toBeNull()
        ->and($this->get("/catalog/products/{$this->product->id}")->viewData('page')['props']['listingContext'])->toBeNull();
});

test('no comparison on a shop the user cannot access', function () {
    $user = auth()->user();
    $role = $user->roles()->first();
    $elsewhere = SalesPlatformShop::create(['sales_platform_id' => $this->shop->sales_platform_id, 'code' => 'shop_'.uniqid(), 'name' => 'Other']);
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $role->id, 'sales_platform_id' => $this->shop->sales_platform_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $role->id, 'sales_platform_shop_id' => $elsewhere->id, 'created_at' => now(), 'updated_at' => now()]);

    expect($this->get("/catalog/products/{$this->product->id}?listing={$this->listing->id}")->viewData('page')['props']['listingContext'])->toBeNull();
});
