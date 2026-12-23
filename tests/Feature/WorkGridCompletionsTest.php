<?php

use App\Models\Attribute;
use App\Models\MarketplaceListing;
use App\Models\Product;
use App\Models\Role;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\User;
use App\Models\WorkGridView;
use App\Services\Catalog\WorkGridCompletions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * ตารางงานแผนก › "CompleteOn": when each product's status in a grid became done
 * (work_grid_completions, WorkGridCompletions), and the "ALL" grid's columns of them.
 */
function wgcUser(): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'WGC '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach (['list_work_grids', 'edit_work_status'] as $action) {
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => 'work_grids', 'action' => $action, 'granted' => true]);
    }
    $user->forceFill(['enabled' => true])->save();
    $user = $user->fresh();
    test()->actingAs($user)->withSession(['permissions_version' => $user->permissions_version]);

    return $user;
}

function wgcDate(WorkGridView $view, Product $product): ?string
{
    $at = DB::table('work_grid_completions')->where('work_grid_view_id', $view->id)->where('product_id', $product->id)->value('completed_at');

    return $at === null ? null : Carbon::parse($at)->toDateTimeString();
}

beforeEach(function () {
    $this->user = wgcUser();
    $this->text = Attribute::create(['code' => 'wgc_text_'.uniqid(), 'type' => 'text']);
    $this->p1 = Product::create(['sku' => 'WGC-1', 'type' => 'simple', 'enabled' => true]);
    $this->p2 = Product::create(['sku' => 'WGC-2', 'type' => 'simple', 'enabled' => true]);
    $this->p3 = Product::create(['sku' => 'WGC-3', 'type' => 'simple', 'enabled' => true]);
    $this->sourcing = WorkGridView::create(['name' => 'Sourcing', 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    $this->fill = fn (Product $p) => DB::table('product_values')->insert(['product_id' => $p->id, 'attribute_id' => $this->text->id, 'value' => 'x']);
    $this->completions = app(WorkGridCompletions::class);
});

afterEach(fn () => Carbon::setTestNow());

test('the first record dates what is done already by its last edit; later ones by when they are seen done', function () {
    ($this->fill)($this->p1);
    DB::table('products')->where('id', $this->p1->id)->update(['updated_at' => '2026-03-01 09:00:00']);
    DB::table('audit_logs')->where('auditable_type', Product::class)->where('auditable_id', $this->p1->id)->update(['created_at' => '2026-02-01 09:00:00']);
    // a change logged after the row's own timestamp is the newer
    DB::table('audit_logs')->insert(['event' => 'updated', 'auditable_type' => Product::class, 'auditable_id' => $this->p1->id, 'created_at' => '2026-04-02 10:00:00']);

    Carbon::setTestNow('2026-12-24 08:00:00');
    expect($this->completions->record($this->sourcing))->toBe(1)
        ->and(wgcDate($this->sourcing, $this->p1))->toBe('2026-04-02 10:00:00')
        ->and($this->sourcing->fresh()->completions_synced_at)->not->toBeNull();

    // done since: now
    ($this->fill)($this->p2);
    Carbon::setTestNow('2026-12-24 08:10:00');
    expect($this->completions->record($this->sourcing->fresh()))->toBe(1)
        ->and(wgcDate($this->sourcing, $this->p2))->toBe('2026-12-24 08:10:00')
        // nothing changed: nothing to do
        ->and($this->completions->record($this->sourcing->fresh()))->toBe(0);

    // no longer done: its date goes; done again: a new one
    DB::table('product_values')->where('product_id', $this->p1->id)->delete();
    $this->completions->record($this->sourcing->fresh());
    expect(wgcDate($this->sourcing, $this->p1))->toBeNull();
});

test('a status set by hand dates it at once: done when it was set, and not done takes the date away', function () {
    $this->completions->record($this->sourcing);
    Carbon::setTestNow('2026-12-24 09:30:00');

    $this->put("/catalog/work-grids/{$this->sourcing->id}/status", ['product_id' => $this->p3->id, 'status' => 'done'])->assertRedirect();
    expect(wgcDate($this->sourcing, $this->p3))->toBe('2026-12-24 09:30:00');

    $this->put("/catalog/work-grids/{$this->sourcing->id}/status", ['product_id' => $this->p3->id, 'status' => 'in_progress'])->assertRedirect();
    expect(wgcDate($this->sourcing, $this->p3))->toBeNull();
});

test('an E-Commerce grid dates a product once all its listings are done, on any shop', function () {
    $online = WorkGridView::create(['name' => 'Online', 'is_ecommerce' => true, 'created_by' => $this->user->id]);
    $platform = SalesPlatform::firstOrCreate(['name' => 'WooCommerce'], ['code' => 'woocommerce_'.uniqid()]);
    $shop = SalesPlatformShop::create(['sales_platform_id' => $platform->id, 'code' => 'wgc_'.uniqid(), 'name' => 'Shop']);
    $listing = fn (Product $p, string $item) => MarketplaceListing::create([
        'sales_platform_shop_id' => $shop->id, 'platform' => 'woocommerce', 'item_id' => $item, 'variant_id' => '',
        'seller_sku' => $p->sku, 'name' => 'L '.$item, 'status' => 'publish', 'is_active' => true, 'product_id' => $p->id,
    ]);
    $listing($this->p1, '9001');
    $back = $listing($this->p2, '9002');
    DB::table('work_grid_listing_statuses')->insert(['work_grid_view_id' => $online->id, 'marketplace_listing_id' => $back->id, 'status' => 'in_progress', 'created_at' => now(), 'updated_at' => now()]);

    $this->completions->record($online);
    expect(wgcDate($online, $this->p1))->not->toBeNull()
        ->and(wgcDate($online, $this->p2))->toBeNull()
        ->and(wgcDate($online, $this->p3))->toBeNull();

    // set done by hand in the grid: dated at once
    Carbon::setTestNow('2026-12-24 11:00:00');
    $this->put("/catalog/work-grids/{$online->id}/status", ['listing_id' => $back->id, 'status' => 'done'])->assertRedirect();
    expect(wgcDate($online, $this->p2))->toBe('2026-12-24 11:00:00');
});

test('the ALL grid shows, filters and sorts by each grid\'s CompleteOn and when all were', function () {
    $all = WorkGridView::create(['name' => WorkGridView::ALL_NAME, 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    $rnd = WorkGridView::create(['name' => 'R&D', 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    // WGC-1: done in both (Sourcing on 1 Dec, R&D on 5 Dec); WGC-2: done in Sourcing only (3 Dec)
    ($this->fill)($this->p1);
    DB::table('work_grid_statuses')->insert(['work_grid_view_id' => $this->sourcing->id, 'product_id' => $this->p2->id, 'status' => 'done', 'created_at' => now(), 'updated_at' => now()]);
    $date = fn (WorkGridView $v, Product $p, string $at) => DB::table('work_grid_completions')->insert(['work_grid_view_id' => $v->id, 'product_id' => $p->id, 'completed_at' => $at]);
    $date($this->sourcing, $this->p1, '2026-12-01 10:00:00');
    $date($rnd, $this->p1, '2026-12-05 10:00:00');
    $date($this->sourcing, $this->p2, '2026-12-03 10:00:00');

    $props = fn (string $query = '') => inertiaPropsWithDeferred($this->get("/catalog/work-grids?view={$all->id}&search=WGC-&{$query}"));
    $skus = fn (string $query) => collect($props($query)['rows']['data'])->pluck('sku')->all();
    $rows = collect($props()['rows']['data'])->keyBy('sku');
    $on = fn (string $sku, WorkGridView $v) => ((array) $rows[$sku]['grid_completed'])[$v->id];

    expect(Carbon::parse($on('WGC-1', $this->sourcing))->toDateString())->toBe('2026-12-01')
        ->and(Carbon::parse($on('WGC-2', $this->sourcing))->toDateString())->toBe('2026-12-03')
        ->and($on('WGC-2', $rnd))->toBeNull()
        // all done: the latest of theirs; not all done: none
        ->and(Carbon::parse($rows['WGC-1']['all_completed_at'])->toDateString())->toBe('2026-12-05')
        ->and($rows['WGC-2']['all_completed_at'])->toBeNull()
        ->and($rows['WGC-3']['all_completed_at'])->toBeNull();

    $key = "done_{$this->sourcing->id}";
    expect($skus("f[{$key}]=2026-12-02.."))->toBe(['WGC-2'])
        ->and($skus("f[{$key}]=..2026-12-01"))->toBe(['WGC-1'])
        ->and($skus('f[all_done]=2026-12-05..2026-12-05'))->toBe(['WGC-1'])
        // newest first, not done last
        ->and($skus("sort={$key}&dir=desc"))->toBe(['WGC-2', 'WGC-1', 'WGC-3'])
        ->and($skus('sort=all_done'))->toBe(['WGC-1', 'WGC-2', 'WGC-3'])
        ->and($props('sort=all_done')['filters']['sort'])->toBe('all_done');
});

test('work-grids:record-completions records every grid but ALL', function () {
    WorkGridView::create(['name' => WorkGridView::ALL_NAME, 'created_by' => $this->user->id, 'columns' => [$this->text->id]]);
    ($this->fill)($this->p1);

    $this->artisan('work-grids:record-completions')->assertSuccessful();

    expect(wgcDate($this->sourcing, $this->p1))->not->toBeNull()
        ->and(DB::table('work_grid_completions')->whereIn('work_grid_view_id', WorkGridView::where('name', WorkGridView::ALL_NAME)->pluck('id'))->count())->toBe(0);
});
