<?php

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaAttributeOptionMapping;
use App\Models\LazadaCategory;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Marketplace\Listings\ListingPayloadPreview;
use Illuminate\Support\Facades\DB;

/**
 * "จัดการ" › แอตทริบิวต์ / Payload on ค้นหารายการสินค้ามาร์เกตเพลส: the attributes of the listing's
 * category on the platform with the PIM attributes mapped to them, the fixed payload fields, and
 * the values a push would send.
 */
beforeEach(function () {
    LazadaCategory::firstOrCreate(['id' => 100], ['name' => 'Tools', 'is_leaf' => false]);
    LazadaCategory::updateOrCreate(['id' => 12121], ['name' => 'Drills', 'parent_id' => 100, 'is_leaf' => true]);
    $this->shop = mlaShop();

    // category 12121 has a mandatory select "color_family" and an optional text "model"
    LazadaAttribute::updateOrCreate(['name' => 'color_family'], ['label' => 'Color Family', 'input_type' => 'singleSelect', 'attribute_type' => 'sku', 'options' => [['id' => 11, 'name' => 'Red'], ['id' => 12, 'name' => 'Blue']]]);
    LazadaAttribute::updateOrCreate(['name' => 'model'], ['label' => 'Model', 'input_type' => 'text', 'attribute_type' => 'normal', 'options' => null]);
    DB::table('lazada_category_attributes')->where('category_id', 12121)->delete();
    DB::table('lazada_category_attributes')->insert([
        ['category_id' => 12121, 'lazada_attribute_name' => 'color_family', 'mandatory' => true, 'created_at' => now(), 'updated_at' => now()],
        ['category_id' => 12121, 'lazada_attribute_name' => 'model', 'mandatory' => false, 'created_at' => now(), 'updated_at' => now()],
    ]);

    $this->color = Attribute::create(['code' => 'mla_color_'.uniqid(), 'name' => 'สี', 'type' => 'select']);
    $this->red = AttributeOption::create(['attribute_id' => $this->color->id, 'code' => 'red', 'admin_label' => 'แดง', 'sort_order' => 1]);
    $this->blue = AttributeOption::create(['attribute_id' => $this->color->id, 'code' => 'blue', 'admin_label' => 'น้ำเงิน', 'sort_order' => 2]);
    $this->colorMapping = LazadaAttributeMapping::create(['attribute_id' => $this->color->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => 'color_family', 'sort_order' => 0]);
    LazadaAttributeOptionMapping::create(['lazada_attribute_mapping_id' => $this->colorMapping->id, 'attribute_option_id' => $this->red->id, 'lazada_option_value' => '11', 'lazada_option_label' => 'Red']);

    $this->weight = Attribute::create(['code' => 'mla_weight_'.uniqid(), 'name' => 'น้ำหนัก', 'type' => 'number']);
    LazadaAttributeMapping::create(['attribute_id' => $this->weight->id, 'target_field' => 'weight', 'sort_order' => 0]);
});

function mlaUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'MLA '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function mlaShop(string $platformName = 'Lazada'): SalesPlatformShop
{
    $platform = SalesPlatform::firstOrCreate(['name' => $platformName], ['code' => strtolower($platformName).'_'.uniqid()]);

    return SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'MLA '.uniqid()]);
}

/** a listing whose detail (category 12121) is already fetched — no API call */
function mlaListing(SalesPlatformShop $shop, array $detail = []): MarketplaceListing
{
    $itemId = (string) random_int(1_000_000, 9_999_999);
    MarketplaceListingDetail::create(array_merge([
        'sales_platform_shop_id' => $shop->id,
        'platform' => strtolower((string) $shop->platform?->name),
        'item_id' => $itemId,
        'category_id' => '12121',
        'category_name' => 'Drills',
        'fetched_at' => now(),
    ], $detail));

    return MarketplaceListing::create([
        'sales_platform_shop_id' => $shop->id,
        'platform' => strtolower((string) $shop->platform?->name),
        'item_id' => $itemId,
        'variant_id' => '',
        'seller_sku' => 'MLA-'.uniqid(),
        'name' => 'Drill',
        'is_active' => true,
    ]);
}

function mlaViewer(bool $canEdit = false): void
{
    mlaUser(array_merge([['marketplace', 'list_marketplace']], $canEdit ? [['marketplace_lazada', 'edit_attribute_mapping_lazada']] : []));
}

test('lists the category attributes with the mapped PIM attribute, option mappings and PIM options', function () {
    mlaViewer(canEdit: true);
    $listing = mlaListing($this->shop);

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/attributes")->assertOk()->json();

    expect($json['supported'])->toBeTrue()
        ->and($json['can_edit'])->toBeTrue()
        ->and($json['category'])->toBe(['id' => '12121', 'name' => 'Drills'])
        // mandatory first
        ->and(array_column($json['attributes'], 'key'))->toBe(['color_family', 'model']);

    $color = $json['attributes'][0];
    expect($color)->toMatchArray([
        'label' => 'Color Family',
        'mandatory' => true,
        'select' => true,
        'multi' => false,
        'pim_types' => ['select'],
        'mapped' => ['id' => $this->color->id, 'name' => 'สี', 'type' => 'select'],
        'mapping_id' => $this->colorMapping->id,
        'option_mappings' => [['attribute_option_id' => $this->red->id, 'value' => '11']],
    ])->and($color['options'])->toBe([['value' => '11', 'label' => 'Red'], ['value' => '12', 'label' => 'Blue']])
        ->and($color['mappable'])->toBeTrue()
        ->and($json['attributes'][1])->toMatchArray(['select' => false, 'pim_types' => null, 'mapped' => null]);

    expect($json['pim_options'][$this->color->id])->toBe([['id' => $this->red->id, 'label' => 'แดง'], ['id' => $this->blue->id, 'label' => 'น้ำเงิน']])
        ->and($json['taken'][$this->color->id])->toBe('แอตทริบิวต์ Color Family')
        ->and($json['taken'][$this->weight->id])->toBe('Payload น้ำหนัก (กก.)');

    $weight = collect($json['payload_fields'])->firstWhere('field', 'weight');
    expect($weight['mapped'])->toBe([['id' => $this->weight->id, 'name' => 'น้ำหนัก', 'type' => 'number']])
        ->and(array_column($json['payload_fields'], 'field'))->toBe(['name', 'price', 'qty', 'weight', 'length', 'width', 'height', 'video'])
        // not linked to a PIM product: nothing to preview
        ->and($json['preview'])->toBeNull()
        ->and($json['preview_error'])->toContain('ยังไม่ได้ผูกกับสินค้าใน PIM');
});

test('puts the values a push would send next to each attribute and payload field', function () {
    mlaViewer();
    $product = Product::create(['sku' => 'MLA-P-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $listing = mlaListing($this->shop);
    $listing->update(['product_id' => $product->id]);

    $this->mock(ListingPayloadPreview::class, fn ($mock) => $mock->shouldReceive('preview')->once()->andReturn([
        'product' => ['id' => $product->id, 'sku' => $product->sku],
        'category_source' => 'listing',
        'problems' => ['Cannot push to Lazada — missing mandatory field(s): Price (price).'],
        'payload' => [
            'primary_category' => 12121,
            'attributes' => ['name' => 'สว่าน', 'model' => 'GSB 550'],
            'skus' => [['SellerSku' => 'X', 'quantity' => 5, 'package_weight' => '1.5', 'color_family' => '11']],
        ],
    ]));

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/attributes")->assertOk()->json();

    $values = collect($json['attributes'])->pluck('value', 'key');
    $fields = collect($json['payload_fields'])->pluck('value', 'field');
    expect($values->all())->toBe(['color_family' => 'Red', 'model' => 'GSB 550'])
        ->and($fields['name'])->toBe('สว่าน')
        ->and($fields['qty'])->toBe('5')
        ->and($fields['weight'])->toBe('1.5')
        ->and($fields['price'])->toBeNull()
        ->and($json['can_edit'])->toBeFalse()
        ->and($json['preview']['category_source'])->toBe('listing')
        ->and($json['preview']['problems'])->toHaveCount(1)
        ->and($json['preview_error'])->toBeNull();
});

test('a type the platform refuses is not mappable; a bundle has no single-product preview', function () {
    mlaViewer();
    LazadaAttribute::updateOrCreate(['name' => 'warranty_doc'], ['label' => 'Warranty Doc', 'input_type' => 'unknownType', 'attribute_type' => 'normal']);
    DB::table('lazada_category_attributes')->insert(['category_id' => 12121, 'lazada_attribute_name' => 'warranty_doc', 'mandatory' => false, 'created_at' => now(), 'updated_at' => now()]);
    $listing = mlaListing($this->shop);
    $a = Product::create(['sku' => 'MLA-A-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $b = Product::create(['sku' => 'MLA-B-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $listing->components()->create(['product_id' => $a->id, 'quantity' => 1]);
    $listing->components()->create(['product_id' => $b->id, 'quantity' => 2]);

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/attributes")->assertOk()->json();

    expect(collect($json['attributes'])->firstWhere('key', 'warranty_doc')['mappable'])->toBeFalse()
        ->and($json['preview'])->toBeNull()
        ->and($json['preview_error'])->toContain('ชุดรวม');
});

test('a category not in PIM\'s copy of the platform tree has no attributes; WooCommerce is not supported', function () {
    mlaViewer();
    $listing = mlaListing($this->shop, ['category_id' => '99999']);

    $json = $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/attributes")->assertOk()->json();
    expect($json['category'])->toBeNull()
        ->and($json['listing_category_id'])->toBe('99999')
        ->and($json['attributes'])->toBe([]);

    $woo = mlaListing(mlaShop('WooCommerce'));
    $this->getJson("/catalog/marketplace/listing-search/listings/{$woo->id}/attributes")->assertOk()->assertJson(['platform' => 'woocommerce', 'supported' => false]);
});

test('needs list_marketplace and access to the shop; the PIM attribute list is open to list_marketplace', function () {
    mlaUser([]);
    $listing = mlaListing($this->shop);
    $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/attributes")->assertForbidden();
    $this->getJson('/catalog/marketplace/listing-search/pim-attributes')->assertForbidden();

    mlaViewer();
    $this->getJson('/catalog/marketplace/listing-search/pim-attributes?type=select')->assertOk()
        ->assertJsonFragment(['id' => $this->color->id, 'name' => 'สี', 'type' => 'select']);

    // a role restricted to other shops
    $user = auth()->user();
    $other = mlaShop();
    DB::table('role_sales_platform_restrictions')->insert(['role_id' => $user->roles()->first()->id, 'sales_platform_id' => $this->shop->sales_platform_id, 'created_at' => now(), 'updated_at' => now()]);
    DB::table('role_sales_platform_shop')->insert(['role_id' => $user->roles()->first()->id, 'sales_platform_shop_id' => $other->id, 'created_at' => now(), 'updated_at' => now()]);
    $this->getJson("/catalog/marketplace/listing-search/listings/{$listing->id}/attributes")->assertForbidden();
});
