<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Jobs\ExportLazadaProductsJob;
use App\Jobs\ExportShopeeProductsJob;
use App\Jobs\ExportTikTokProductsJob;
use App\Jobs\ExportWooCommerceProductsJob;
use App\Jobs\FillLazadaBulkEditJob;
use App\Jobs\FillTikTokBulkEditJob;
use App\Models\JobTracker;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeCategory;
use App\Models\WooCommerceCategory;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaBulkEditFiller;
use App\Services\Lazada\LazadaProductListExporter;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\Shopee\ShopeeMassUpdateExporter;
use App\Services\TikTok\TikTokBulkEditFiller;
use App\Services\TikTok\TikTokProductListExporter;
use Illuminate\Http\File;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * "Export สินค้า" — a shop's live products (read-only) as the platform's own export file, built in
 * the background because a large shop takes minutes:
 *  - WooCommerce: the CSV of WordPress's Products → Export (WooCommerceProductCsvExporter)
 *  - Shopee: Seller Center's Mass Update xlsx files (ShopeeMassUpdateExporter)
 *  - Lazada, to look at: the shop's products as they are on Lazada now, in a plain xlsx
 *    (LazadaProductListExporter)
 *  - Lazada, to upload back: Seller Center's own bulk-edit files, uploaded here and filled with
 *    PIM's data (LazadaBulkEditFiller) — Lazada's files carry a checksum PIM can't make, so they
 *    can't be built from scratch and still be accepted back
 *  - TikTok Shop, the same two ways: the shop's products in a plain xlsx (TikTokProductListExporter),
 *    or Seller Center's batch-edit files filled with PIM's data (TikTokBulkEditFiller)
 */
class MarketplaceExportController extends Controller
{
    private const CONFIG_CODE = 'woocommerce_product_export';

    private const SHOPEE_CONFIG_CODE = 'shopee_product_export';

    private const LAZADA_CONFIG_CODE = 'lazada_bulk_edit_fill';

    private const LAZADA_LIST_CONFIG_CODE = 'lazada_product_export';

    private const TIKTOK_CONFIG_CODE = 'tiktok_bulk_edit_fill';

    private const TIKTOK_LIST_CONFIG_CODE = 'tiktok_product_export';

    /** exports that fill uploaded files: their rows say how many rows changed, and list warnings */
    private const FILL_CONFIG_CODES = [self::LAZADA_CONFIG_CODE, self::TIKTOK_CONFIG_CODE];

    private const CONFIG_PLATFORMS = [
        self::CONFIG_CODE => 'woocommerce',
        self::SHOPEE_CONFIG_CODE => 'shopee',
        self::LAZADA_CONFIG_CODE => 'lazada',
        self::LAZADA_LIST_CONFIG_CODE => 'lazada',
        self::TIKTOK_CONFIG_CODE => 'tiktok',
        self::TIKTOK_LIST_CONFIG_CODE => 'tiktok',
    ];

    /** Uploaded files to fill: at most this many, and a zip may unpack to at most this many bytes. */
    private const MAX_FILES = 30;

    private const MAX_UNZIPPED_BYTES = 300 * 1024 * 1024;

    /** TikTok's products/search takes at most this many seller SKUs. */
    private const TIKTOK_MAX_SKUS = 100;

    public function index(Request $request): Response
    {
        $user = $request->user();
        $platformId = SalesPlatform::where('code', 'woocommerce')->value('id');
        $shops = $platformId === null ? collect() : SalesPlatformShop::where('sales_platform_id', $platformId)
            ->whereNotNull('woocommerce_site_id')->with('woocommerceSite:id,name,url')->orderBy('name')->get()
            ->filter(fn (SalesPlatformShop $shop) => $user->canAccessShop($shop))->values();

        return Inertia::render('catalog/marketplace/export', [
            'shops' => $shops->map(fn (SalesPlatformShop $shop) => [
                'id' => $shop->id,
                'name' => $shop->name,
                'site' => $shop->woocommerceSite?->url,
                'categories' => $this->categoryOptions((int) $shop->woocommerce_site_id),
            ])->all(),
            'shopeeShops' => $this->shopeeShops($user),
            'lazadaShops' => $this->lazadaShops($user),
            'tiktokShops' => $this->tiktokShops($user),
            // Shopee's category tree ("Parent > Child", by Shopee category id) — shared by every shop
            'shopeeCategories' => fn () => $this->shopeeCategoryOptions(),
            'exports' => JobTracker::whereIn('config_code', array_keys(self::CONFIG_PLATFORMS))->where('user_id', $user->id)
                ->latest('id')->limit(10)->get()
                ->map(fn (JobTracker $job) => [
                    'id' => $job->id,
                    'platform' => self::CONFIG_PLATFORMS[$job->config_code] ?? null,
                    'status' => $job->status,
                    'rows' => (int) $job->total_rows_processed,
                    // filled files: rows changed / rows PIM couldn't fill (listed on the job's page)
                    'changed' => in_array($job->config_code, self::FILL_CONFIG_CODES, true) ? (int) $job->total_records_created : null,
                    'warnings' => in_array($job->config_code, self::FILL_CONFIG_CODES, true) ? count($job->error_log ?? []) : 0,
                    'file' => $job->result_file_path ? basename($job->result_file_path) : null,
                    'created_at' => $job->created_at?->toIso8601String(),
                    'completed_at' => $job->completed_at?->toIso8601String(),
                ])->all(),
        ]);
    }

    /** Shopee shops the user may open, and whether PIM holds a usable token for each. */
    private function shopeeShops($user): array
    {
        $platformId = SalesPlatform::where('code', 'shopee')->value('id');
        if ($platformId === null) {
            return [];
        }

        return SalesPlatformShop::where('sales_platform_id', $platformId)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (SalesPlatformShop $shop) => $user->canAccessShop($shop))
            ->map(fn (SalesPlatformShop $shop) => [
                'id' => $shop->id,
                'name' => $shop->name,
                'ready' => $this->shopeeReady($shop),
            ])->values()->all();
    }

    /** Lazada shops the user may open, and whether PIM holds a usable token for each. */
    private function lazadaShops($user): array
    {
        $platformId = SalesPlatform::where('code', 'lazada')->value('id');
        if ($platformId === null) {
            return [];
        }

        return SalesPlatformShop::where('sales_platform_id', $platformId)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (SalesPlatformShop $shop) => $user->canAccessShop($shop))
            ->map(fn (SalesPlatformShop $shop) => [
                'id' => $shop->id,
                'name' => $shop->name,
                // Seller Center puts the seller id in its file names — the page picks the shop from it
                'seller_id' => preg_match('/^seller_(\d+)$/', (string) $shop->code, $m) ? $m[1] : null,
                'ready' => $this->lazadaReady($shop),
            ])->values()->all();
    }

    /** TikTok shops the user may open, and whether PIM holds a usable token for each. */
    private function tiktokShops($user): array
    {
        $platformId = SalesPlatform::where('code', 'tiktok')->value('id');
        if ($platformId === null) {
            return [];
        }

        return SalesPlatformShop::where('sales_platform_id', $platformId)->where('is_active', true)->orderBy('name')->get()
            ->filter(fn (SalesPlatformShop $shop) => $user->canAccessShop($shop))
            ->map(fn (SalesPlatformShop $shop) => [
                'id' => $shop->id,
                'name' => $shop->name,
                'ready' => $this->tiktokReady($shop),
            ])->values()->all();
    }

    private function tiktokReady(SalesPlatformShop $shop): bool
    {
        try {
            return $shop->tiktokCredentials() !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function lazadaReady(SalesPlatformShop $shop): bool
    {
        try {
            return LazadaAccountResolver::forShop($shop) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    /** forShop() throws when the shop's own token can no longer be used. */
    private function shopeeReady(SalesPlatformShop $shop): bool
    {
        try {
            return ShopeeAccountResolver::forShop($shop) !== null;
        } catch (\Throwable) {
            return false;
        }
    }

    private function shopeeCategoryOptions(): array
    {
        $categories = ShopeeCategory::query()->get(['id', 'parent_id', 'name'])->keyBy('id');

        return $categories->map(function (ShopeeCategory $category) use ($categories) {
            $names = [];
            $seen = [];
            for ($node = $category; $node && ! isset($seen[$node->id]); $node = $node->parent_id ? $categories->get($node->parent_id) : null) {
                $seen[$node->id] = true;
                array_unshift($names, $node->name);
            }

            return ['id' => (int) $category->id, 'name' => implode(' > ', $names)];
        })->sortBy('name')->values()->all();
    }

    /** The site's synced categories ("Parent > Child", by term id) for the category filter. */
    private function categoryOptions(int $siteId): array
    {
        $categories = WooCommerceCategory::forSite($siteId)->get(['id', 'term_id', 'parent_id', 'name'])->keyBy('id');

        return $categories->map(function (WooCommerceCategory $category) use ($categories) {
            $names = [];
            $seen = [];
            for ($node = $category; $node && ! isset($seen[$node->id]); $node = $node->parent_id ? $categories->get($node->parent_id) : null) {
                $seen[$node->id] = true;
                array_unshift($names, html_entity_decode($node->name, ENT_QUOTES));
            }

            return ['id' => (int) $category->term_id, 'name' => implode(' > ', $names)];
        })->sortBy('name')->values()->all();
    }

    public function storeWooCommerce(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:sales_platform_shops,id'],
            'status' => ['nullable', Rule::in(['any', 'publish', 'draft', 'pending', 'private'])],
            'type' => ['nullable', Rule::in(['simple', 'variable', 'grouped', 'external'])],
            'stock_status' => ['nullable', Rule::in(['instock', 'outofstock', 'onbackorder'])],
            'category' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:200'],
            'language' => ['required', Rule::in(['th', 'en'])],
            'include_meta' => ['boolean'],
        ]);

        $shop = SalesPlatformShop::with('platform:id,code')->findOrFail($validated['shop_id']);
        abort_unless($shop->platform?->code === 'woocommerce', 404);
        abort_unless($request->user()->canAccessShop($shop), 403);
        if (! $shop->woocommerce_site_id) {
            return back()->with('error', __("Shop ':shop' has no WooCommerce site — choose one on the WooCommerce Connection page.", ['shop' => $shop->name]));
        }

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => self::CONFIG_CODE,
            'status' => 'pending',
            'user_id' => $request->user()->id,
        ]);

        ExportWooCommerceProductsJob::dispatch(
            $tracker->id,
            $shop->id,
            collect($validated)->only(['status', 'type', 'stock_status', 'category', 'search'])->filter(fn ($v) => $v !== null && $v !== '')->all(),
            ['language' => $validated['language'], 'include_meta' => (bool) ($validated['include_meta'] ?? true)],
        );

        return back()->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'));
    }

    public function storeShopee(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:sales_platform_shops,id'],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::in(ShopeeMassUpdateExporter::STATUSES)],
            'forms' => ['required', 'array', 'min:1'],
            'forms.*' => [Rule::in(ShopeeMassUpdateExporter::FORMS)],
            'category' => ['nullable', 'integer', 'min:1'],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        $shop = SalesPlatformShop::with('platform:id,code')->findOrFail($validated['shop_id']);
        abort_unless($shop->platform?->code === 'shopee', 404);
        abort_unless($request->user()->canAccessShop($shop), 403);
        if (! $this->shopeeReady($shop)) {
            return back()->with('error', __("Shop ':shop' has no usable Shopee token — connect it on the Marketplace connection page.", ['shop' => $shop->name]));
        }

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => self::SHOPEE_CONFIG_CODE,
            'status' => 'pending',
            'user_id' => $request->user()->id,
        ]);

        ExportShopeeProductsJob::dispatch(
            $tracker->id,
            $shop->id,
            collect($validated)->only(['status', 'category', 'search'])->filter(fn ($v) => $v !== null && $v !== '' && $v !== [])->all(),
            array_values($validated['forms']),
        );

        return back()->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'));
    }

    /** Lazada, to look at only: the shop's products as they are on Lazada now, in a plain xlsx. */
    public function storeLazadaList(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:sales_platform_shops,id'],
            'filter' => ['required', Rule::in(LazadaProductListExporter::FILTERS)],
            'search' => ['nullable', 'string', 'max:200'],
        ]);

        $shop = SalesPlatformShop::with('platform:id,code')->findOrFail($validated['shop_id']);
        abort_unless($shop->platform?->code === 'lazada', 404);
        abort_unless($request->user()->canAccessShop($shop), 403);
        if (! $this->lazadaReady($shop)) {
            return back()->with('error', __("Shop ':shop' has no usable Lazada token — connect it on the Marketplace connection page.", ['shop' => $shop->name]));
        }

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => self::LAZADA_LIST_CONFIG_CODE,
            'status' => 'pending',
            'user_id' => $request->user()->id,
        ]);

        $search = trim((string) ($validated['search'] ?? ''));
        ExportLazadaProductsJob::dispatch($tracker->id, $shop->id, $validated['filter'], $search === '' ? null : $search);

        return back()->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'));
    }

    public function storeLazada(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:sales_platform_shops,id'],
            'groups' => ['required', 'array', 'min:1'],
            'groups.*' => [Rule::in(LazadaBulkEditFiller::GROUPS)],
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:51200', 'extensions:xlsx,zip'],
        ]);

        $shop = SalesPlatformShop::with('platform:id,code')->findOrFail($validated['shop_id']);
        abort_unless($shop->platform?->code === 'lazada', 404);
        abort_unless($request->user()->canAccessShop($shop), 403);
        if (! $this->lazadaReady($shop)) {
            return back()->with('error', __("Shop ':shop' has no usable Lazada token — connect it on the Marketplace connection page.", ['shop' => $shop->name]));
        }

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => self::LAZADA_CONFIG_CODE,
            'status' => 'pending',
            'user_id' => $request->user()->id,
        ]);

        try {
            $stored = $this->storeUploadedFiles($request->file('files'), "exports/{$tracker->id}/source");
        } catch (\RuntimeException $e) {
            Storage::disk('local')->deleteDirectory("exports/{$tracker->id}");
            $tracker->delete();

            return back()->withErrors(['files' => $e->getMessage()]);
        }
        if ($stored === 0) {
            Storage::disk('local')->deleteDirectory("exports/{$tracker->id}");
            $tracker->delete();

            return back()->withErrors(['files' => __('No .xlsx file found in the upload.')]);
        }

        FillLazadaBulkEditJob::dispatch($tracker->id, $shop->id, array_values($validated['groups']));

        return back()->with('success', __('Filling the Lazada files with PIM data — you will be notified (bell icon) when they are ready to download.'));
    }

    /** TikTok, to look at only: the shop's products as they are on TikTok now, in a plain xlsx. */
    public function storeTikTokList(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:sales_platform_shops,id'],
            'filter' => ['required', Rule::in(TikTokProductListExporter::FILTERS)],
            'skus' => ['nullable', 'string', 'max:2000'],
            'details' => ['boolean'],
        ]);

        $skus = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,]+/', (string) ($validated['skus'] ?? '')) ?: []))));
        if (count($skus) > self::TIKTOK_MAX_SKUS) {
            return back()->withErrors(['skus' => __('At most :max SKUs at a time.', ['max' => self::TIKTOK_MAX_SKUS])]);
        }

        $shop = $this->tiktokShopFor($request, (int) $validated['shop_id']);
        if (! $this->tiktokReady($shop)) {
            return back()->with('error', __("Shop ':shop' has no usable TikTok token — connect it on the Marketplace connection page.", ['shop' => $shop->name]));
        }

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => self::TIKTOK_LIST_CONFIG_CODE,
            'status' => 'pending',
            'user_id' => $request->user()->id,
        ]);

        ExportTikTokProductsJob::dispatch($tracker->id, $shop->id, $validated['filter'], $skus, (bool) ($validated['details'] ?? false));

        return back()->with('success', __('Preparing your export file — you will be notified (bell icon) when it is ready to download.'));
    }

    /** TikTok, to upload back: Seller Center's batch-edit files filled with PIM's data. */
    public function storeTikTok(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['required', 'integer', 'exists:sales_platform_shops,id'],
            'groups' => ['required', 'array', 'min:1'],
            'groups.*' => [Rule::in(TikTokBulkEditFiller::GROUPS)],
            'files' => ['required', 'array', 'min:1', 'max:'.self::MAX_FILES],
            'files.*' => ['file', 'max:51200', 'extensions:xlsx,zip'],
        ]);

        $shop = $this->tiktokShopFor($request, (int) $validated['shop_id']);
        if (! $this->tiktokReady($shop)) {
            return back()->with('error', __("Shop ':shop' has no usable TikTok token — connect it on the Marketplace connection page.", ['shop' => $shop->name]));
        }

        $tracker = JobTracker::create([
            'job_type' => 'export',
            'entity_type' => 'products',
            'config_code' => self::TIKTOK_CONFIG_CODE,
            'status' => 'pending',
            'user_id' => $request->user()->id,
        ]);

        try {
            $stored = $this->storeUploadedFiles($request->file('files'), "exports/{$tracker->id}/source");
        } catch (\RuntimeException $e) {
            Storage::disk('local')->deleteDirectory("exports/{$tracker->id}");
            $tracker->delete();

            return back()->withErrors(['files' => $e->getMessage()]);
        }
        if ($stored === 0) {
            Storage::disk('local')->deleteDirectory("exports/{$tracker->id}");
            $tracker->delete();

            return back()->withErrors(['files' => __('No .xlsx file found in the upload.')]);
        }

        FillTikTokBulkEditJob::dispatch($tracker->id, $shop->id, array_values($validated['groups']));

        return back()->with('success', __('Filling the TikTok files with PIM data — you will be notified (bell icon) when they are ready to download.'));
    }

    private function tiktokShopFor(Request $request, int $shopId): SalesPlatformShop
    {
        $shop = SalesPlatformShop::with('platform:id,code')->findOrFail($shopId);
        abort_unless($shop->platform?->code === 'tiktok', 404);
        abort_unless($request->user()->canAccessShop($shop), 403);

        return $shop;
    }

    /**
     * The uploaded xlsx files, and the xlsx files inside an uploaded zip, under $dir by their own
     * names (base name only — a zip entry's folders are dropped).
     *
     * @param  list<UploadedFile>  $files
     */
    private function storeUploadedFiles(array $files, string $dir): int
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory($dir);
        $count = 0;
        $put = function (string $name, string $fromPath) use ($disk, $dir, &$count) {
            $name = preg_replace('/[^\w.\-]+/u', '_', basename($name)) ?: 'file.xlsx';
            if ($disk->exists("{$dir}/{$name}")) {
                return; // the same file twice (picked on its own and inside a zip)
            }
            if ($count >= self::MAX_FILES) {
                throw new \RuntimeException(__('At most :max files at a time.', ['max' => self::MAX_FILES]));
            }
            $disk->putFileAs($dir, new File($fromPath), $name);
            $count++;
        };

        foreach ($files as $file) {
            if (strtolower($file->getClientOriginalExtension()) === 'xlsx') {
                $put($file->getClientOriginalName(), $file->getRealPath());

                continue;
            }

            $zip = new ZipArchive;
            if ($zip->open($file->getRealPath()) !== true) {
                throw new \RuntimeException(__(':file is not a valid zip file.', ['file' => $file->getClientOriginalName()]));
            }
            try {
                $unzipped = 0;
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $entry = $zip->statIndex($i);
                    if (! $entry || str_ends_with($entry['name'], '/') || strtolower(pathinfo($entry['name'], PATHINFO_EXTENSION)) !== 'xlsx' || str_starts_with(basename($entry['name']), '.')) {
                        continue;
                    }
                    $unzipped += $entry['size'];
                    if ($unzipped > self::MAX_UNZIPPED_BYTES) {
                        throw new \RuntimeException(__(':file is too large once unzipped.', ['file' => $file->getClientOriginalName()]));
                    }
                    $temp = tempnam(sys_get_temp_dir(), 'lzd');
                    file_put_contents($temp, $zip->getFromIndex($i));
                    try {
                        $put($entry['name'], $temp);
                    } finally {
                        @unlink($temp);
                    }
                }
            } finally {
                $zip->close();
            }
        }

        return $count;
    }

    /** Only the user who asked for the export downloads it. */
    public function download(Request $request, JobTracker $jobTracker): StreamedResponse
    {
        abort_unless(
            isset(self::CONFIG_PLATFORMS[$jobTracker->config_code])
                && $jobTracker->user_id === $request->user()?->id
                && $jobTracker->status === 'completed'
                && $jobTracker->result_file_path
                && Storage::disk('local')->exists($jobTracker->result_file_path),
            404
        );

        $type = match (pathinfo($jobTracker->result_file_path, PATHINFO_EXTENSION)) {
            'csv' => 'text/csv; charset=UTF-8',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/zip',
        };

        return Storage::disk('local')->download($jobTracker->result_file_path, basename($jobTracker->result_file_path), ['Content-Type' => $type]);
    }
}
