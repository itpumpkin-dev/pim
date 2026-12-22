<?php

use App\Jobs\SyncProductToMarketplaceJob;
use App\Models\MarketplaceListing;
use App\Models\MarketplaceListingDetail;
use App\Models\MarketplaceListingDraft;
use App\Models\Product;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Services\Catalog\EcommercePush;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;

/**
 * มาสเตอร์สินค้าออนไลน์ (OnlineProductController): a listing's own view / edit pages — what the
 * store has, with a draft over it; saving a draft locks the listing against pushes from PIM.
 */
function opmUser(array $grants = [['marketplace', 'list_marketplace'], ['marketplace_shopee', 'push_products_shopee']]): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'OPM '.uniqid()]);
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
    $platform = SalesPlatform::firstOrCreate(['name' => 'Shopee'], ['code' => 'shopee_'.uniqid()]);
    $this->shop = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'shop_'.uniqid(), 'name' => 'OPM '.uniqid()]);
    $this->listing = MarketplaceListing::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '777001', 'variant_id' => '',
        'seller_sku' => 'OPM-'.uniqid(), 'name' => 'Store name', 'status' => 'NORMAL', 'is_active' => true, 'price' => 199, 'quantity' => 5,
    ]);
    MarketplaceListingDetail::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '777001', 'name' => 'Store name', 'description' => '<p>Store text</p>',
        'images' => ['https://img.test/a.jpg'], 'package' => ['weight_kg' => 1.5, 'length_cm' => 10, 'width_cm' => 20, 'height_cm' => 30],
        'attributes' => [['id' => 100, 'name' => 'Material', 'values' => ['Steel']]], 'variants' => [], 'fetched_at' => now(),
    ]);
});

test('the view page shows the listing as its store has it', function () {
    opmUser();

    $this->get("/catalog/online-products/{$this->listing->id}")
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('catalog/online-products/show')
            ->where('store.name', 'Store name')
            ->where('store.description', '<p>Store text</p>')
            ->where('store.weight', '1.5')
            ->where('store.attr:100', 'Steel')
            ->where('attributes.0.key', 'attr:100')
            ->where('draft', null)
            ->where('can.edit', true)
            ->where('listing.managed_on_store', false));
});

test('saving keeps only the fields that differ from the store, as a draft, and locks the listing', function () {
    $user = opmUser();

    $this->put("/catalog/online-products/{$this->listing->id}", ['values' => [
        'name' => 'New name', 'description' => '<p>Store text</p>', 'weight' => '1.50', 'attr:100' => 'Steel, Wood', 'attr:999' => 'x',
    ]])->assertRedirect("/catalog/online-products/{$this->listing->id}");

    $draft = MarketplaceListingDraft::firstWhere('marketplace_listing_id', $this->listing->id);
    expect($draft->values)->toBe(['name' => 'New name', 'attr:100' => 'Steel, Wood'])
        ->and($draft->base)->toBe(['name' => 'Store name', 'attr:100' => 'Steel'])
        ->and($draft->updated_by)->toBe($user->id);
    $listing = $this->listing->fresh();
    expect($listing->managed_on_store)->toBeTrue()->and($listing->managed_on_store_by)->toBe($user->id);

    // a later save of other fields keeps the draft's; one set back to the store's drops out
    $this->put("/catalog/online-products/{$this->listing->id}", ['values' => ['price' => '149', 'attr:100' => 'Steel']]);
    expect($draft->fresh()->values)->toBe(['name' => 'New name', 'price' => '149']);
});

test('a draft field the store has changed since is a conflict', function () {
    opmUser();
    MarketplaceListingDraft::create(['marketplace_listing_id' => $this->listing->id, 'values' => ['name' => 'Mine'], 'base' => ['name' => 'Older name']]);

    $this->get("/catalog/online-products/{$this->listing->id}")
        ->assertInertia(fn (Assert $page) => $page->where('draft.values.name', 'Mine')->where('draft.conflicts', ['name']));
});

test('handing back to PIM drops the draft and the lock; discarding drops only the draft', function () {
    opmUser();
    $this->listing->forceFill(['managed_on_store' => true, 'managed_on_store_at' => now()])->save();
    MarketplaceListingDraft::create(['marketplace_listing_id' => $this->listing->id, 'values' => ['name' => 'x'], 'base' => ['name' => 'Store name']]);

    $this->delete("/catalog/online-products/{$this->listing->id}/draft")->assertRedirect();
    expect(MarketplaceListingDraft::count())->toBe(0)->and($this->listing->fresh()->managed_on_store)->toBeTrue();

    MarketplaceListingDraft::create(['marketplace_listing_id' => $this->listing->id, 'values' => ['name' => 'x'], 'base' => ['name' => 'Store name']]);
    $this->put("/catalog/online-products/{$this->listing->id}/manage", ['managed' => false])->assertRedirect();
    expect(MarketplaceListingDraft::count())->toBe(0)->and($this->listing->fresh()->managed_on_store)->toBeFalse();
});

test('editing needs the platform push permission; viewing does not', function () {
    opmUser([['marketplace', 'list_marketplace']]);

    $this->get("/catalog/online-products/{$this->listing->id}")->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('can.edit', false));
    $this->get("/catalog/online-products/{$this->listing->id}/edit")->assertForbidden();
    $this->put("/catalog/online-products/{$this->listing->id}", ['values' => ['name' => 'x']])->assertForbidden();
    $this->put("/catalog/online-products/{$this->listing->id}/manage", ['managed' => false])->assertForbidden();
    expect(MarketplaceListingDraft::count())->toBe(0);
});

test('the pages need a grid or marketplace permission', function () {
    opmUser([['marketplace_shopee', 'push_products_shopee']]);

    $this->get("/catalog/online-products/{$this->listing->id}")->assertForbidden();
});

test('a listing managed on the store is not pushed from PIM', function () {
    $user = opmUser();
    $product = Product::create(['sku' => 'OPM-P-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $this->listing->forceFill(['product_id' => $product->id, 'managed_on_store' => true])->save();

    $reasons = app(EcommercePush::class)->reasons($user, collect([$this->listing->fresh()]), []);

    expect(implode(' ', $reasons[$this->listing->id]))->toContain('จัดการบนหน้าร้าน');
});

test('the images are a draft field: an ordered list of links, within the platform limit', function () {
    opmUser();
    $url = "/catalog/online-products/{$this->listing->id}";

    $this->get($url)->assertInertia(fn (Assert $page) => $page->where('store.images', '["https://img.test/a.jpg"]')->where('maxImages', 9));

    // the same list (another spelling of the JSON) is no change
    $this->put($url, ['values' => ['images' => json_encode(['https://img.test/a.jpg'])]]);
    expect(MarketplaceListingDraft::count())->toBe(0);

    $this->put($url, ['values' => ['images' => json_encode(['https://img.test/b.jpg', 'https://img.test/a.jpg'])]])->assertSessionHasNoErrors();
    expect(MarketplaceListingDraft::first()->values)->toBe(['images' => '["https://img.test/b.jpg","https://img.test/a.jpg"]']);

    $this->put($url, ['values' => ['images' => json_encode(array_map(fn ($i) => "https://img.test/{$i}.jpg", range(1, 10)))]])
        ->assertSessionHasErrors('values.images');
    $this->put($url, ['values' => ['images' => json_encode(['ftp://img.test/a.jpg'])]])->assertSessionHasErrors('values.images');
    $this->put($url, ['values' => ['images' => null]])->assertSessionHasErrors('values.images');
});

test('an uploaded image is stored and its link returned', function () {
    Storage::fake('public');
    opmUser();

    $res = $this->postJson("/catalog/online-products/{$this->listing->id}/images", ['image' => UploadedFile::fake()->image('a.jpg', 50, 50)])
        ->assertOk();

    expect($res->json('url'))->toContain("/storage/online-products/{$this->listing->id}/")
        ->and(Storage::disk('public')->files("online-products/{$this->listing->id}"))->toHaveCount(1);

    opmUser([['marketplace', 'list_marketplace']]);
    $this->postJson("/catalog/online-products/{$this->listing->id}/images", ['image' => UploadedFile::fake()->image('b.jpg')])->assertForbidden();
});

test('the platform extra fields are editable in the draft; the rest of the API response is shown', function () {
    opmUser();
    MarketplaceListingDetail::where('item_id', '777001')->update(['raw' => json_encode([
        'get_item_base_info' => ['response' => ['item_list' => [[
            'item_status' => 'NORMAL', 'condition' => 'NEW', 'pre_order' => ['is_pre_order' => false, 'days_to_ship' => 2],
            'logistic_info' => [['logistic_name' => 'Express', 'enabled' => true, 'is_free' => true]], 'create_time' => 1521006003,
        ]]]],
    ])]);
    $url = "/catalog/online-products/{$this->listing->id}";

    $this->get($url)->assertInertia(fn (Assert $page) => $page
        ->where('store.condition', 'NEW')->where('store.pre_order', '0')->where('store.days_to_ship', '2')
        ->where('extraFields.1', ['key' => 'pre_order', 'label' => 'สินค้าพรีออเดอร์', 'type' => 'boolean', 'options' => null])
        ->where('extraSections.0.rows', fn ($rows) => collect($rows)->contains(['label' => 'ขนส่ง', 'value' => 'Express · ส่งฟรี']))
        ->has('raw.get_item_base_info'));

    $this->put($url, ['values' => ['pre_order' => '1', 'days_to_ship' => '10', 'condition' => 'NEW']])->assertSessionHasNoErrors();
    expect(MarketplaceListingDraft::first()->values)->toBe(['pre_order' => '1', 'days_to_ship' => '10']);

    $this->put($url, ['values' => ['condition' => 'BROKEN']])->assertSessionHasErrors('values.condition');
    // another platform's field is not this listing's
    $this->put($url, ['values' => ['is_cod_allowed' => '1']]);
    expect(MarketplaceListingDraft::first()->values)->not->toHaveKey('is_cod_allowed');
});

test('a push queued from PIM fails when it runs if a listing of the product on the shop is managed on its store page', function () {
    Http::fake();
    $product = Product::create(['sku' => 'OPM-J-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    // no seller SKU: still locked
    $this->listing->forceFill(['product_id' => $product->id, 'managed_on_store' => true, 'seller_sku' => null])->save();
    $record = ProductMarketplaceSyncJob::create([
        'product_id' => $product->id, 'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'action' => 'push', 'status' => 'queued',
    ]);

    (new SyncProductToMarketplaceJob($record->id, null))->handle();

    expect($record->fresh()->status)->toBe('failed')
        ->and($record->fresh()->message)->toContain('มาสเตอร์สินค้าออนไลน์')
        ->and(MarketplaceListing::managedLabel($product->id, $this->shop->id))->toBe('777001');
    Http::assertNothingSent();
});

test('another listing of the product on the shop managed on its store page holds the grid push back', function () {
    $user = opmUser();
    $product = Product::create(['sku' => 'OPM-S-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $this->listing->forceFill(['product_id' => $product->id, 'managed_on_store' => true])->save();
    $sibling = MarketplaceListing::create([
        'sales_platform_shop_id' => $this->shop->id, 'platform' => 'shopee', 'item_id' => '777002', 'variant_id' => '',
        'seller_sku' => 'OPM-SIB', 'name' => 'Sibling', 'is_active' => true, 'product_id' => $product->id,
    ]);

    $reasons = app(EcommercePush::class)->reasons($user, collect([$sibling]), []);

    expect(implode(' ', $reasons[$sibling->id]))->toContain('อีกรายการของสินค้านี้ในร้านนี้');
});

test('a draft field edited again is based on the store as it is now; big prices and attribute ids with a dot are kept', function () {
    $user = opmUser();
    MarketplaceListingDetail::where('item_id', '777001')->update(['attributes' => json_encode([['id' => 'size.cm', 'name' => 'Size', 'values' => ['10']]])]);
    MarketplaceListingDraft::create(['marketplace_listing_id' => $this->listing->id, 'values' => ['name' => 'Mine'], 'base' => ['name' => 'Older name']]);
    $url = "/catalog/online-products/{$this->listing->id}";

    $this->put($url, ['values' => ['name' => 'Mine again', 'price' => '150000', 'attr:size.cm' => '12']])->assertSessionHasNoErrors();

    $draft = MarketplaceListingDraft::first();
    expect($draft->values)->toBe(['name' => 'Mine again', 'price' => '150000', 'attr:size.cm' => '12'])
        ->and($draft->base['name'])->toBe('Store name');
    // the page names who saved it
    $this->get($url)->assertOk()->assertInertia(fn (Assert $page) => $page->where('draft.conflicts', [])->where('draft.updated_by', $user->name));
});
