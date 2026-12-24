<?php

use App\Models\Attribute;
use App\Models\AttributeOption;
use App\Models\Category;
use App\Models\LazadaAttribute;
use App\Models\LazadaAttributeMapping;
use App\Models\LazadaAttributeOptionMapping;
use App\Models\LazadaCategory;
use App\Models\Role;
use App\Models\ShopeeAttribute;
use App\Models\User;
use App\Models\WooCommerceAttribute;
use App\Models\WooCommerceSite;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * ผูกแอตทริบิวต์สินค้า: every PIM attribute with what it feeds on Lazada / Shopee / TikTok
 * ({platform}_attribute_mappings), saved through the platform's own mapping controller.
 */
function mabUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'MAB '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();

    return $user->fresh();
}

function mabAttribute(string $code, string $type = 'text'): Attribute
{
    return Attribute::create(['code' => $code, 'name' => strtoupper($code), 'type' => $type]);
}

beforeEach(function () {
    LazadaAttribute::updateOrCreate(['name' => 'mab_material'], ['label' => 'Material', 'input_type' => 'text', 'attribute_type' => 'normal']);
    $this->viewer = mabUser([['marketplace', 'list_marketplace']]);
    $this->editor = mabUser([['marketplace', 'list_marketplace'], ['marketplace_lazada', 'edit_attribute_mapping_lazada']]);
});

test('saving binds the attribute to a platform field or attribute, keeping its order among a field\'s sources', function () {
    $attribute = mabAttribute('mab_save');

    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$attribute->id}", ['platform' => 'lazada', 'target_field' => 'lazada_attribute', 'platform_attribute' => 'mab_material'])
        ->assertOk()
        ->assertJsonPath('attribute.bindings.lazada.platform_attribute', 'mab_material')
        ->assertJsonPath('attribute.updated_by', trim("{$this->editor->first_name} {$this->editor->last_name}") ?: $this->editor->username);

    LazadaAttributeMapping::where('attribute_id', $attribute->id)->update(['sort_order' => 3]);

    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$attribute->id}", ['platform' => 'lazada', 'target_field' => 'name'])
        ->assertOk()
        ->assertJsonPath('attribute.bindings.lazada', ['target_field' => 'name', 'platform_attribute' => null, 'label' => 'ฟิลด์: ชื่อสินค้า']);

    $mapping = LazadaAttributeMapping::where('attribute_id', $attribute->id)->sole();
    expect($mapping->target_field)->toBe('name')
        ->and($mapping->lazada_attribute_name)->toBeNull()
        ->and($mapping->sort_order)->toBe(3);
});

test('the platform\'s own rules, a platform the user may not edit, and a missing attribute are refused', function () {
    $text = mabAttribute('mab_text');
    ShopeeAttribute::updateOrCreate(['id' => 990101], ['name' => 'MAB Shopee', 'input_type' => 3]);

    // Lazada takes a video-type attribute only for its video field
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$text->id}", ['platform' => 'lazada', 'target_field' => 'video'])
        ->assertStatus(422);
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$text->id}", ['platform' => 'lazada', 'target_field' => 'lazada_attribute'])
        ->assertStatus(422);
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$text->id}", ['platform' => 'shopee', 'target_field' => 'shopee_attribute', 'platform_attribute' => '990101'])
        ->assertForbidden();
    $this->actingAs($this->viewer)
        ->putJson("/catalog/marketplace/attribute-binding/{$text->id}", ['platform' => 'lazada', 'target_field' => 'name'])
        ->assertForbidden();

    expect(LazadaAttributeMapping::where('attribute_id', $text->id)->exists())->toBeFalse()
        ->and(DB::table('shopee_attribute_mappings')->where('attribute_id', $text->id)->exists())->toBeFalse();
});

test('the routes need the marketplace list permission', function () {
    foreach (['catalog.marketplace.attributeBinding', 'catalog.marketplace.attributeBinding.update', 'catalog.marketplace.attributeBinding.pimAttributes', 'catalog.marketplace.attributeBinding.options', 'catalog.marketplace.attributeBinding.updateOptions'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('permission:marketplace,list_marketplace');
    }
});

test('ยกเลิกการแมพ removes the mapping row and its option pairs', function () {
    $attribute = mabAttribute('mab_unbind', 'select');
    $option = AttributeOption::create(['attribute_id' => $attribute->id, 'code' => 'mab_red', 'admin_label' => 'Red']);
    LazadaAttribute::updateOrCreate(['name' => 'mab_colour'], ['label' => 'Colour', 'input_type' => 'singleSelect', 'attribute_type' => 'normal', 'options' => [['id' => 11, 'name' => 'Red']]]);
    $mapping = LazadaAttributeMapping::create(['attribute_id' => $attribute->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => 'mab_colour']);
    LazadaAttributeOptionMapping::create(['lazada_attribute_mapping_id' => $mapping->id, 'attribute_option_id' => $option->id, 'lazada_option_value' => '11']);

    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$attribute->id}", ['platform' => 'lazada', 'target_field' => null])
        ->assertOk()
        ->assertJsonPath('attribute.bindings.lazada', null);

    expect(LazadaAttributeMapping::where('attribute_id', $attribute->id)->exists())->toBeFalse()
        ->and(LazadaAttributeOptionMapping::where('attribute_option_id', $option->id)->exists())->toBeFalse();
});

test('จับคู่ตัวเลือก: lists the options of both sides and saves the pairs through the platform', function () {
    $attribute = mabAttribute('mab_pairs', 'select');
    $red = AttributeOption::create(['attribute_id' => $attribute->id, 'code' => 'mab_red', 'admin_label' => 'Red', 'sort_order' => 1]);
    $blue = AttributeOption::create(['attribute_id' => $attribute->id, 'code' => 'mab_blue', 'admin_label' => 'Blue', 'sort_order' => 2]);
    LazadaAttribute::updateOrCreate(['name' => 'mab_colour'], ['label' => 'Colour', 'input_type' => 'singleSelect', 'attribute_type' => 'normal', 'options' => [['id' => 11, 'name' => 'Red'], ['id' => 12, 'name' => 'Blue']]]);
    $mapping = LazadaAttributeMapping::create(['attribute_id' => $attribute->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => 'mab_colour']);
    $url = "/catalog/marketplace/attribute-binding/{$attribute->id}/options/lazada";

    $this->actingAs($this->viewer)->getJson($url)
        ->assertOk()
        ->assertJsonPath('needed', true)
        ->assertJsonPath('platform_options', [['value' => '11', 'label' => 'Red'], ['value' => '12', 'label' => 'Blue']])
        ->assertJsonPath('pim_options.0.id', $red->id);

    $this->actingAs($this->editor)
        ->putJson($url, ['mappings' => [['attribute_option_id' => $red->id, 'value' => '11'], ['attribute_option_id' => $blue->id, 'value' => null]]])
        ->assertOk()
        ->assertJsonPath("pairs.{$red->id}", '11');

    $pair = LazadaAttributeOptionMapping::where('lazada_attribute_mapping_id', $mapping->id)->sole();
    expect($pair->attribute_option_id)->toBe($red->id)
        ->and($pair->lazada_option_label)->toBe('Red');

    // a choice the platform attribute doesn't have, and a user who may not edit
    $this->actingAs($this->editor)->putJson($url, ['mappings' => [['attribute_option_id' => $blue->id, 'value' => '99']]])->assertStatus(422);
    $this->actingAs($this->viewer)->putJson($url, ['mappings' => [['attribute_option_id' => $blue->id, 'value' => '12']]])->assertForbidden();

    // a free-value target has nothing to pair
    $this->actingAs($this->viewer)->getJson("/catalog/marketplace/attribute-binding/{$attribute->id}/options/woocommerce")->assertJsonPath('needed', false);
});

test('WooCommerce: the primary site\'s mapping, bound to a field or a WooCommerce attribute', function () {
    // the primary site (the one the page maps), made when there is none yet
    $site = WooCommerceSite::primary() ?? WooCommerceSite::create(['name' => 'mab.test', 'url' => 'https://mab.test', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x', 'is_primary' => true]);
    app(WooCommerceSiteContext::class)->set(null);
    $wooAttribute = WooCommerceAttribute::create(['id' => 990201, 'woocommerce_site_id' => $site->id, 'name' => 'Material', 'slug' => 'pa_material', 'type' => 'select']);
    $attribute = mabAttribute('mab_woo');
    $woo = mabUser([['marketplace', 'list_marketplace'], ['marketplace_woocommerce', 'edit_attribute_mapping_woocommerce']]);

    $this->actingAs($woo)
        ->putJson("/catalog/marketplace/attribute-binding/{$attribute->id}", ['platform' => 'woocommerce', 'target_field' => 'wc_attribute', 'platform_attribute' => (string) $wooAttribute->id])
        ->assertOk()
        ->assertJsonPath('attribute.bindings.woocommerce', ['target_field' => 'wc_attribute', 'platform_attribute' => (string) $wooAttribute->id, 'label' => 'Material']);

    expect(DB::table('woocommerce_attribute_mappings')->where('attribute_id', $attribute->id)->value('woocommerce_site_id'))->toBe($site->id);

    // WooCommerce's attributes are every category's: one row each, category null
    $this->actingAs($woo)
        ->get('/catalog/marketplace/attribute-binding?search=MAB_WOO&f[platform]=woocommerce&f[pim]=mapped')
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)
            ->where('rows.data.0.key', "woocommerce:*:{$wooAttribute->id}")
            ->where('rows.data.0.category', null)
            ->where('rows.data.0.pim.0.id', $attribute->id));
});

test('lists the platform attributes of the categories bound to a product group, with the PIM attributes bound to each', function () {
    $category = LazadaCategory::updateOrCreate(['id' => 990401], ['name' => 'MAB Drills', 'is_leaf' => true]);
    $unbound = LazadaCategory::updateOrCreate(['id' => 990402], ['name' => 'MAB Unbound', 'is_leaf' => true]);
    LazadaAttribute::updateOrCreate(['name' => 'mab_power'], ['label' => 'Power', 'input_type' => 'singleSelect', 'attribute_type' => 'normal']);
    DB::table('lazada_category_attributes')->insert([
        ['category_id' => $category->id, 'lazada_attribute_name' => 'mab_material', 'mandatory' => false, 'created_at' => now(), 'updated_at' => now()],
        ['category_id' => $category->id, 'lazada_attribute_name' => 'mab_power', 'mandatory' => true, 'created_at' => now(), 'updated_at' => now()],
        // fetched, but no product group goes up in that category
        ['category_id' => $unbound->id, 'lazada_attribute_name' => 'mab_power', 'mandatory' => true, 'created_at' => now(), 'updated_at' => now()],
    ]);
    $root = Category::create(['code' => 'mabr'.uniqid(), 'name' => 'Root']);
    $sub = Category::create(['code' => 'mabs'.uniqid(), 'name' => 'Sub', 'parent_id' => $root->id]);
    Category::create(['code' => 'mabg'.uniqid(), 'name' => 'Group', 'parent_id' => $sub->id, 'lazada_category_id' => $category->id]);
    $pim = mabAttribute('mab_listed', 'select');
    LazadaAttributeMapping::create(['attribute_id' => $pim->id, 'target_field' => 'lazada_attribute', 'lazada_attribute_name' => 'mab_material']);

    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/attribute-binding?search=MAB Drills')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('catalog/marketplace/attribute-binding')
            ->where('rows.total', 2)
            ->where('platforms', fn ($platforms) => collect($platforms)->pluck('can_edit', 'value')->all() === ['lazada' => true, 'shopee' => false, 'tiktok' => false, 'woocommerce' => false])
            // the mandatory one first
            ->where('rows.data.0', [
                'key' => "lazada:{$category->id}:mab_power",
                'platform' => 'lazada',
                'attribute_key' => 'mab_power',
                'attribute_name' => 'Power',
                'type' => 'ตัวเลือกเดียว',
                'mandatory' => true,
                'category' => ['id' => $category->id, 'name' => 'MAB Drills', 'parent' => null],
                'pim' => [],
            ])
            ->where('rows.data.1.pim', [['id' => $pim->id, 'code' => 'mab_listed', 'name' => 'MAB_LISTED']]));

    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/attribute-binding?search=MAB Drills&f[pim]=unmapped')
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 1)->where('rows.data.0.attribute_key', 'mab_power'));
    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/attribute-binding?search=MAB Unbound')
        ->assertInertia(fn (Assert $page) => $page->where('rows.total', 0));

    // the dialog: PIM attributes with what they feed on the platform, and saving answers the row fresh
    $this->actingAs($this->viewer)
        ->getJson('/catalog/marketplace/attribute-binding/pim-attributes?platform=lazada&q=mab_listed')
        ->assertOk()
        ->assertJsonPath('0.binding', ['target_field' => 'lazada_attribute', 'platform_attribute' => 'mab_material', 'label' => 'Material']);
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/attribute-binding/{$pim->id}", ['platform' => 'lazada', 'target_field' => 'lazada_attribute', 'platform_attribute' => 'mab_power', 'row_attribute' => 'mab_power', 'row_category_id' => $category->id])
        ->assertOk()
        ->assertJsonPath('row.pim.0.id', $pim->id);
    // it moved: one PIM attribute feeds one thing per platform
    expect(LazadaAttributeMapping::where('attribute_id', $pim->id)->sole()->lazada_attribute_name)->toBe('mab_power');
});
