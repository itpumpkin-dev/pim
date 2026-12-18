<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Jobs\ExportWooCommerceProductsJob;
use App\Models\JobTracker;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\WooCommerceCategory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Export สินค้า" — a shop's products as the platform's own export file. WooCommerce first: the
 * live products of the shop's WooCommerce site (read-only, through the REST API) in the CSV that
 * WordPress's Products → Export writes (WooCommerceProductCsvExporter), built in the background
 * (ExportWooCommerceProductsJob) because a large store takes minutes.
 */
class MarketplaceExportController extends Controller
{
    private const CONFIG_CODE = 'woocommerce_product_export';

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
            'exports' => JobTracker::where('config_code', self::CONFIG_CODE)->where('user_id', $user->id)
                ->latest('id')->limit(10)->get()
                ->map(fn (JobTracker $job) => [
                    'id' => $job->id,
                    'status' => $job->status,
                    'rows' => (int) $job->total_rows_processed,
                    'file' => $job->result_file_path ? basename($job->result_file_path) : null,
                    'created_at' => $job->created_at?->toIso8601String(),
                    'completed_at' => $job->completed_at?->toIso8601String(),
                ])->all(),
        ]);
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

    /** Only the user who asked for the export downloads it. */
    public function download(Request $request, JobTracker $jobTracker): StreamedResponse
    {
        abort_unless(
            $jobTracker->config_code === self::CONFIG_CODE
                && $jobTracker->user_id === $request->user()?->id
                && $jobTracker->status === 'completed'
                && $jobTracker->result_file_path
                && Storage::disk('local')->exists($jobTracker->result_file_path),
            404
        );

        return Storage::disk('local')->download($jobTracker->result_file_path, basename($jobTracker->result_file_path), ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
