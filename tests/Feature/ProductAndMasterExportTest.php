<?php

use App\Http\Controllers\Catalog\MasterExportController;
use App\Http\Controllers\Catalog\ProductController;
use App\Http\Controllers\ImportExport\JobTrackerController;
use App\Jobs\BuildImportSampleDataJob;
use App\Models\Category;
use App\Models\JobTracker;
use App\Models\Locale;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Products list export = the import page's "sample with data" file, scoped
 * by Product Group only; master pages' download = that master's own
 * "sample with existing data" (CSV / XLSX), per-level for the category tree.
 */
function exportUser(array $perms): User
{
    $user = User::factory()->create();
    $role = Role::create(['label' => 'Role '.uniqid()]);
    $user->roles()->attach($role->id);
    foreach ($perms as $p) {
        [$resource, $action] = explode('.', $p);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'resource' => $resource, 'action' => $action, 'granted' => true]);
    }

    return $user->fresh();
}

beforeEach(function () {
    Locale::firstOrCreate(['code' => 'th'], ['display_name' => 'TH', 'enabled' => true]);
});

test('products export queues the sample-data job scoped to the chosen groups', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    $request = Request::create('/catalog/products/export-data', 'POST', ['format' => 'xlsx', 'scope' => 'groups', 'categories' => [5, 7]]);
    $request->setUserResolver(fn () => $user);
    $response = app(ProductController::class)->exportData($request);

    expect($response->getStatusCode())->toBe(302);
    $tracker = JobTracker::where('config_code', 'product_export')->latest('id')->first();
    expect($tracker->user_id)->toBe($user->id);
    Queue::assertPushed(BuildImportSampleDataJob::class, fn ($job) => $job->jobTrackerId === $tracker->id
        && $job->params['scope'] === 'groups' && $job->params['categories'] === [5, 7] && $job->params['format'] === 'xlsx');
});

test('the products export job notifies with the products download link', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $group = Category::create(['code' => 'z', 'name' => 'Z']);
    $product = Product::create(['sku' => 'PEX-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $product->categories()->attach($group->id);
    Product::create(['sku' => 'OUT-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'product_export', 'status' => 'pending', 'user_id' => $user->id]);

    app()->call([new BuildImportSampleDataJob($tracker->id, [
        'format' => 'csv', 'family' => null, 'scope' => 'groups', 'categories' => [$group->id], 'scope_families' => [], 'locale' => 'en',
    ]), 'handle']);

    $tracker->refresh();
    expect($tracker->status)->toBe('completed')->and($tracker->total_rows_processed)->toBe(1);
    expect($user->notifications()->latest('id')->first()->data['url'] ?? null)->toBe("/catalog/products/export-data/{$tracker->id}/download");
});

test('only the owner can download a products export', function () {
    Storage::fake('local');
    $owner = User::factory()->create();
    $other = User::factory()->create();
    Storage::disk('local')->put('exports/x/p.csv', "sku\nA\n");
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'product_export', 'status' => 'completed', 'user_id' => $owner->id, 'result_file_path' => 'exports/x/p.csv']);

    $request = Request::create("/catalog/products/export-data/{$tracker->id}/download");
    $request->setUserResolver(fn () => $other);
    expect(fn () => app(ProductController::class)->downloadExportData($request, $tracker))->toThrow(HttpException::class);

    $request->setUserResolver(fn () => $owner);
    expect(app(ProductController::class)->downloadExportData($request, $tracker)->getStatusCode())->toBe(200);
});

test('master download gives only that level of the tree, in CSV or XLSX', function () {
    $main = Category::create(['code' => 'z', 'name' => 'Main Z']);
    $sub = Category::create(['code' => 'z001', 'name' => 'Sub Z1', 'parent_id' => $main->id]);
    Category::create(['code' => 'z001001', 'name' => 'Group Z11', 'parent_id' => $sub->id]);
    $user = exportUser(['subcategories.list_subcategories']);

    $request = Request::create('/catalog/master-export/subcategories', 'GET', ['format' => 'xlsx']);
    $request->setUserResolver(fn () => $user);
    $response = app(MasterExportController::class)($request, 'subcategories');

    $rows = IOFactory::load($response->getFile()->getPathname())->getSheet(0)->toArray(null, true, false);
    expect($rows[0])->toBe(['CatId', 'CatName', 'CatStatus', 'SeqNo', 'MainCatId', 'MainCatName'])
        ->and($rows)->toHaveCount(2)
        ->and($rows[1][0])->toBe('Z001');

    $request = Request::create('/catalog/master-export/subcategories', 'GET', ['format' => 'csv']);
    $request->setUserResolver(fn () => $user);
    expect(app(MasterExportController::class)($request, 'subcategories')->getFile()->getExtension())->toBe('csv');
});

test('master download needs that master page permission and a known type', function () {
    $user = exportUser(['subcategories.list_subcategories']);
    $request = Request::create('/catalog/master-export/brands');
    $request->setUserResolver(fn () => $user);

    expect(fn () => app(MasterExportController::class)($request, 'brands'))->toThrow(HttpException::class);
    expect(fn () => app(MasterExportController::class)($request, 'products'))->toThrow(HttpException::class);
});

test('products export answers JSON with a status url for the "Creating file" dialog', function () {
    Queue::fake();
    $user = User::factory()->create();
    $this->actingAs($user);

    $request = Request::create('/catalog/products/export-data', 'POST', ['format' => 'csv', 'scope' => 'all_groups']);
    $request->headers->set('Accept', 'application/json');
    $request->setUserResolver(fn () => $user);
    $response = app(ProductController::class)->exportData($request);

    $tracker = JobTracker::where('config_code', 'product_export')->latest('id')->first();
    expect($response->getStatusCode())->toBe(200)
        ->and($response->getData(true))->toBe([
            'tracker_id' => $tracker->id,
            'status_url' => "/import-export/my-files/{$tracker->id}/status",
        ]);
});

test('own file status is owner-only and gives the download url once completed', function () {
    $owner = User::factory()->create();
    $other = User::factory()->create();
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'product_export', 'status' => 'processing', 'user_id' => $owner->id]);
    $status = function (User $user) use ($tracker) {
        $request = Request::create("/import-export/my-files/{$tracker->id}/status");
        $request->setUserResolver(fn () => $user);

        return app(JobTrackerController::class)->ownFileStatus($request, $tracker->fresh())->getData(true);
    };

    expect(fn () => $status($other))->toThrow(HttpException::class);
    $tracker->update(['total_rows_processed' => 1500]);
    expect($status($owner))->toMatchArray(['status' => 'processing', 'download_url' => null, 'rows_processed' => 1500, 'queue_worker_alive' => null]);

    $tracker->update(['status' => 'completed', 'result_file_path' => 'exports/x/p.csv']);
    expect($status($owner))->toMatchArray(['status' => 'completed', 'download_url' => "/catalog/products/export-data/{$tracker->id}/download"]);
});

test('products export of the ticked rows queues just those products', function () {
    Queue::fake();
    $user = User::factory()->create();
    $request = Request::create('/catalog/products/export-data', 'POST', ['format' => 'csv', 'scope' => 'products', 'products' => [3, 9, 3]]);
    $request->setUserResolver(fn () => $user);
    app(ProductController::class)->exportData($request);

    Queue::assertPushed(BuildImportSampleDataJob::class, fn ($job) => $job->params['scope'] === 'products' && $job->params['products'] === [3, 9]);
});

test('products export of "all matching the filter" resolves the list\'s rows now', function () {
    Queue::fake();
    $user = User::factory()->create();
    $match = Product::create(['sku' => 'FLTX-A-'.uniqid(), 'type' => 'simple', 'enabled' => true, 'status' => 'active']);
    $deleted = Product::create(['sku' => 'FLTX-B-'.uniqid(), 'type' => 'simple', 'enabled' => true, 'status' => 'delete']);
    Product::create(['sku' => 'OTHER-'.uniqid(), 'type' => 'simple', 'enabled' => true, 'status' => 'active']);

    $request = Request::create('/catalog/products/export-data', 'POST', ['format' => 'xlsx', 'scope' => 'filter', 'search' => 'FLTX-', 'filters' => []]);
    $request->setUserResolver(fn () => $user);
    app(ProductController::class)->exportData($request);

    // the list hides Delete unless filtered for it — the export follows it
    Queue::assertPushed(BuildImportSampleDataJob::class, fn ($job) => $job->params['scope'] === 'products'
        && $job->params['products'] === [$match->id]);
    expect($deleted->id)->not->toBe($match->id);
});

test('products export of "all matching the filter" also takes the column header filters', function () {
    Queue::fake();
    $user = User::factory()->create();
    $kept = Product::create(['sku' => 'HDRX-KEEP-'.uniqid(), 'type' => 'simple', 'enabled' => true, 'status' => 'active']);
    Product::create(['sku' => 'HDRX-DROP-'.uniqid(), 'type' => 'simple', 'enabled' => true, 'status' => 'active']);

    $request = Request::create('/catalog/products/export-data', 'POST', ['format' => 'csv', 'scope' => 'filter', 'search' => 'HDRX-', 'f' => ['sku' => 'keep']]);
    $request->setUserResolver(fn () => $user);
    app(ProductController::class)->exportData($request);

    Queue::assertPushed(BuildImportSampleDataJob::class, fn ($job) => $job->params['products'] === [$kept->id]);
});

test('the products export job takes a product list without needing a product group', function () {
    Storage::fake('local');
    $user = User::factory()->create();
    $a = Product::create(['sku' => 'PLX-A-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    Product::create(['sku' => 'PLX-B-'.uniqid(), 'type' => 'simple', 'enabled' => true]);
    $tracker = JobTracker::create(['job_type' => 'export', 'entity_type' => 'products', 'config_code' => 'product_export', 'status' => 'pending', 'user_id' => $user->id]);

    app()->call([new BuildImportSampleDataJob($tracker->id, [
        'format' => 'csv', 'family' => null, 'scope' => 'products', 'categories' => [], 'products' => [$a->id], 'scope_families' => [], 'locale' => 'en',
    ]), 'handle']);

    expect($tracker->refresh()->total_rows_processed)->toBe(1);
});
