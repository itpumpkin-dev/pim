<?php

use App\Http\Controllers\Catalog\LazadaAttributeMappingController;
use App\Models\Attribute;
use App\Models\Category;
use App\Models\LazadaAttribute;
use App\Models\LazadaCategory;
use App\Models\Product;
use App\Models\ProductValue;
use App\Models\Role;
use App\Models\ShopeeCategory;
use App\Models\User;
use App\Models\WooCommerceCategory;
use App\Models\WooCommerceSite;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * ผูกหมวดหมู่สินค้า: every PIM product group with its category on Lazada / Shopee / TikTok
 * (categories.{platform}_category_id), and the dialog that binds one group to one platform's leaf.
 */
function mcbUser(array $grants): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'MCB '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($grants as [$resource, $action]) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();

    return $user->fresh();
}

/** a root → a subcategory → the product group (only the group is a row of the page) */
function mcbGroup(string $name, array $attrs = []): Category
{
    $root = Category::create(['code' => 'mcbr'.uniqid(), 'name' => 'MCB Root']);
    $sub = Category::create(['code' => 'mcbs'.uniqid(), 'name' => 'MCB Sub', 'parent_id' => $root->id]);

    return Category::create(array_merge(['code' => 'mcbg'.uniqid(), 'name' => $name, 'parent_id' => $sub->id], $attrs));
}

beforeEach(function () {
    $this->leaf = LazadaCategory::updateOrCreate(['id' => 990001], ['name' => 'MCB Drills', 'is_leaf' => true]);
    $this->branch = LazadaCategory::updateOrCreate(['id' => 990002], ['name' => 'MCB Tools', 'is_leaf' => false]);
    $this->viewer = mcbUser([['marketplace', 'list_marketplace']]);
    $this->editor = mcbUser([['marketplace', 'list_marketplace'], ['marketplace_lazada', 'edit_category_mapping_lazada']]);
});

test('lists the product groups only, with each platform mapped or not and the platforms the user may edit', function () {
    $mapped = mcbGroup('MCB Mapped', ['lazada_category_id' => $this->leaf->id]);
    $open = mcbGroup('MCB Open');

    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/category-binding?search=MCB')
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('catalog/marketplace/category-binding')
            ->where('groups.total', 2)
            ->where('platforms', fn ($platforms) => collect($platforms)->pluck('can_edit', 'value')->all() === ['lazada' => true, 'shopee' => false, 'tiktok' => false, 'woocommerce' => false])
            ->where('groups.data', function ($rows) use ($mapped, $open) {
                $byId = collect($rows)->keyBy('id');

                return $byId[$mapped->id]['bindings']['lazada'] === ['id' => 990001, 'name' => 'MCB Drills']
                    && $byId[$mapped->id]['category'] === 'MCB Root'
                    && $byId[$mapped->id]['subcategory'] === 'MCB Sub'
                    && $byId[$open->id]['bindings'] === ['lazada' => null, 'shopee' => null, 'tiktok' => null, 'woocommerce' => null];
            }));

    // the header filter แมพแล้ว / ยังไม่แมพ of one platform
    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/category-binding?search=MCB&f[lazada]=unmapped')
        ->assertInertia(fn (Assert $page) => $page->where('groups.total', 1)->where('groups.data.0.id', $open->id));
    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/category-binding?search=MCB&f[lazada]=mapped')
        ->assertInertia(fn (Assert $page) => $page->where('groups.total', 1)->where('groups.data.0.id', $mapped->id));
});

test('saving binds the group to a leaf of the platform, and แก้ไขล่าสุด shows who and when', function () {
    $group = mcbGroup('MCB Save');

    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'lazada', 'platform_category_id' => $this->leaf->id])
        ->assertOk()
        ->assertJsonPath('group.bindings.lazada.id', $this->leaf->id)
        ->assertJsonPath('group.updated_by', trim("{$this->editor->first_name} {$this->editor->last_name}") ?: $this->editor->username);

    expect($group->fresh()->lazada_category_id)->toBe($this->leaf->id);

    $this->actingAs($this->editor)
        ->get('/catalog/marketplace/category-binding?search=MCB Save')
        ->assertInertia(fn (Assert $page) => $page->where('groups.data.0.updated_at', fn ($at) => $at !== null));
});

test('a category that is not a leaf, a platform the user may not edit, and a row that is not a product group are refused', function () {
    $group = mcbGroup('MCB Refused');
    ShopeeCategory::updateOrCreate(['id' => 990003], ['name' => 'MCB Shopee Leaf', 'is_leaf' => true]);

    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'lazada', 'platform_category_id' => $this->branch->id])
        ->assertStatus(422);
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'shopee', 'platform_category_id' => 990003])
        ->assertForbidden();
    $this->actingAs($this->viewer)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'lazada', 'platform_category_id' => $this->leaf->id])
        ->assertForbidden();
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/category-binding/{$group->parent_id}", ['platform' => 'lazada', 'platform_category_id' => $this->leaf->id])
        ->assertNotFound();

    expect($group->fresh()->lazada_category_id)->toBeNull()
        ->and($group->fresh()->shopee_category_id)->toBeNull();
});

test('the routes need the marketplace list permission', function () {
    foreach (['catalog.marketplace.categoryBinding', 'catalog.marketplace.categoryBinding.update', 'catalog.marketplace.categoryBinding.children', 'catalog.marketplace.categoryBinding.search', 'catalog.marketplace.categoryBinding.path', 'catalog.marketplace.categoryBinding.syncAttributes', 'catalog.marketplace.categoryBinding.suggestions'] as $name) {
        expect(Route::getRoutes()->getByName($name)->gatherMiddleware())->toContain('permission:marketplace,list_marketplace');
    }
});

test('ยกเลิกการแมพ clears the platform category; WooCommerce binds the primary site\'s column', function () {
    $group = mcbGroup('MCB Unbind', ['lazada_category_id' => $this->leaf->id]);

    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'lazada', 'platform_category_id' => null])
        ->assertOk()
        ->assertJsonPath('group.bindings.lazada', null);
    expect($group->fresh()->lazada_category_id)->toBeNull();

    // the primary site (the one the page maps), made when there is none yet
    $site = WooCommerceSite::primary() ?? WooCommerceSite::create(['name' => 'mcb.test', 'url' => 'https://mcb.test', 'consumer_key' => 'ck_x', 'consumer_secret' => 'cs_x', 'is_primary' => true]);
    app(WooCommerceSiteContext::class)->set(null);
    $wooLeaf = WooCommerceCategory::create(['id' => 990301, 'woocommerce_site_id' => $site->id, 'name' => 'MCB Woo Leaf', 'is_leaf' => true]);
    $woo = mcbUser([['marketplace', 'list_marketplace'], ['marketplace_woocommerce', 'edit_category_mapping_woocommerce']]);

    $this->actingAs($woo)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'woocommerce', 'platform_category_id' => $wooLeaf->id])
        ->assertOk()
        ->assertJsonPath('group.bindings.woocommerce', ['id' => $wooLeaf->id, 'name' => 'MCB Woo Leaf']);
    expect($group->fresh()->woocommerce_category_id)->toBe($wooLeaf->id);
});

test('saving a Lazada category fetches its attributes; a failed fetch leaves the binding saved', function () {
    $group = mcbGroup('MCB Fetch');
    LazadaAttribute::updateOrCreate(['name' => 'mcb_power'], ['label' => 'Power', 'input_type' => 'text', 'attribute_type' => 'normal']);
    // the platform's sync (a read from Lazada) stands in: it records the category's attributes
    app()->instance(LazadaAttributeMappingController::class, new class extends LazadaAttributeMappingController
    {
        public function __construct() {}

        public function syncLazadaAttributesForCategory(Request $request): JsonResponse
        {
            DB::table('lazada_category_attributes')->insertOrIgnore(['category_id' => $request->input('lazada_category_id'), 'lazada_attribute_name' => 'mcb_power', 'mandatory' => true, 'created_at' => now(), 'updated_at' => now()]);

            return response()->json(['count' => 1]);
        }
    });
    $both = mcbUser([['marketplace', 'list_marketplace'], ['marketplace_lazada', 'edit_category_mapping_lazada'], ['marketplace_lazada', 'edit_attribute_mapping_lazada']]);

    $this->actingAs($both)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'lazada', 'platform_category_id' => $this->leaf->id])
        ->assertOk()
        ->assertJsonPath('attributes_sync', ['ok' => true, 'count' => 1, 'mandatory' => 1, 'message' => null]);

    // no attribute mapping permission: the category is saved, the fetch is skipped and says why
    $other = mcbGroup('MCB Fetch 2');
    $this->actingAs($this->editor)
        ->putJson("/catalog/marketplace/category-binding/{$other->id}", ['platform' => 'lazada', 'platform_category_id' => $this->leaf->id])
        ->assertOk()
        ->assertJsonPath('attributes_sync.ok', false)
        ->assertJsonPath('group.bindings.lazada.id', $this->leaf->id);

    // ดึงอีกครั้ง; WooCommerce has no per-category attributes
    $this->actingAs($both)
        ->postJson('/catalog/marketplace/category-binding/platform-categories/lazada/sync-attributes', ['platform_category_id' => $this->leaf->id])
        ->assertOk()
        ->assertJsonPath('ok', true);
    $this->actingAs($both)
        ->postJson('/catalog/marketplace/category-binding/platform-categories/woocommerce/sync-attributes', ['platform_category_id' => 1])
        ->assertNotFound();
});

test('a failing platform fetch comes back as a message, not an error', function () {
    $group = mcbGroup('MCB Fail');
    app()->instance(LazadaAttributeMappingController::class, new class extends LazadaAttributeMappingController
    {
        public function __construct() {}

        public function syncLazadaAttributesForCategory(Request $request): JsonResponse
        {
            throw new RuntimeException('Lazada is down');
        }
    });
    $both = mcbUser([['marketplace', 'list_marketplace'], ['marketplace_lazada', 'edit_category_mapping_lazada'], ['marketplace_lazada', 'edit_attribute_mapping_lazada']]);

    $this->actingAs($both)
        ->putJson("/catalog/marketplace/category-binding/{$group->id}", ['platform' => 'lazada', 'platform_category_id' => $this->leaf->id])
        ->assertOk()
        ->assertJsonPath('attributes_sync.ok', false)
        ->assertJsonPath('attributes_sync.message', 'ดึงแอตทริบิวต์ไม่สำเร็จ: Lazada is down');
    expect($group->fresh()->lazada_category_id)->toBe($this->leaf->id);
});

test('แนะนำหมวดหมู่: asks the platform about a few of the group\'s products and puts the most agreed first', function () {
    $group = mcbGroup('MCB Suggest', ['thumbnail' => 'category-thumbnails/mcb.jpg']);
    $other = LazadaCategory::updateOrCreate(['id' => 990003], ['name' => 'MCB Saws', 'is_leaf' => true]);
    $products = [];
    foreach (['A', 'B', 'C', 'D'] as $sku) {
        $products[$sku] = Product::create(['sku' => 'MCB-SUG-'.$sku.uniqid(), 'type' => 'simple']);
        $group->products()->attach($products[$sku]->id);
    }
    // the oldest has a picture: it goes first
    $image = Attribute::firstOrCreate(['code' => 'pimage'], ['name' => 'Image', 'type' => 'image']);
    ProductValue::create(['product_id' => $products['A']->id, 'attribute_id' => $image->id, 'value' => 'products/mcb-a.jpg']);
    // the platform's per-product suggestion (a read from Lazada) stands in: the newest product's is Saws, the rest Drills
    app()->instance(LazadaAttributeMappingController::class, new class($other->id) extends LazadaAttributeMappingController
    {
        public array $asked = [];

        public array $fallbacks = [];

        public function __construct(private int $saws) {}

        public function categorySuggestions(Product $product, ?string $fallbackImageUrl = null): JsonResponse
        {
            $this->asked[] = $product->id;
            $this->fallbacks[] = $fallbackImageUrl;
            $first = count($this->asked) === 1;

            return response()->json(['data' => [
                ['category_id' => $first ? $this->saws : 990001, 'name' => $first ? 'MCB Saws' : 'MCB Drills', 'path' => 'MCB Tools > '.($first ? 'MCB Saws' : 'MCB Drills')],
            ]]);
        }
    });

    $this->actingAs($this->editor)
        ->getJson("/catalog/marketplace/category-binding/{$group->id}/suggestions/lazada")
        ->assertOk()
        ->assertJsonPath('answered', 3)
        ->assertJsonPath('data.0.category_id', 990001)
        ->assertJsonPath('data.0.hits', 2)
        ->assertJsonPath('data.1.category_id', $other->id);
    $fake = app(LazadaAttributeMappingController::class);
    expect($fake->asked)->toHaveCount(3)
        ->and($fake->asked[0])->toBe($products['A']->id)
        // a product with no picture goes up with the group's
        ->and($fake->fallbacks[0])->toEndWith('/category-thumbnails/mcb.jpg');

    // view-only users, WooCommerce and a group with no products
    $this->actingAs($this->viewer)->getJson("/catalog/marketplace/category-binding/{$group->id}/suggestions/lazada")->assertForbidden();
    $this->actingAs($this->editor)->getJson("/catalog/marketplace/category-binding/{$group->id}/suggestions/woocommerce")->assertNotFound();
    $this->actingAs($this->editor)
        ->getJson('/catalog/marketplace/category-binding/'.mcbGroup('MCB Empty')->id.'/suggestions/lazada')
        ->assertStatus(422)
        ->assertJsonPath('message', 'กลุ่มสินค้านี้ยังไม่มีสินค้า — ต้องมีสินค้าอย่างน้อย 1 ตัวถึงจะแนะนำหมวดหมู่ได้');
});
