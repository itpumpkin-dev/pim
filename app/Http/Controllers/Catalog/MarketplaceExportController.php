<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Jobs\ExportShopeeProductsJob;
use App\Jobs\ExportWooCommerceProductsJob;
use App\Models\JobTracker;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\ShopeeCategory;
use App\Models\WooCommerceCategory;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\Shopee\ShopeeMassUpdateExporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * "Export สินค้า" — a shop's live products (read-only) as the platform's own export file, built in
 * the background because a large shop takes minutes:
 *  - WooCommerce: the CSV of WordPress's Products → Export (WooCommerceProductCsvExporter)
 *  - Shopee: Seller Center's Mass Update xlsx files (ShopeeMassUpdateExporter)
 */
class MarketplaceExportController extends Controller
{
    private const CONFIG_CODE = 'woocommerce_product_export';

    private const SHOPEE_CONFIG_CODE = 'shopee_product_export';

    private const CONFIG_PLATFORMS = [self::CONFIG_CODE => 'woocommerce', self::SHOPEE_CONFIG_CODE => 'shopee'];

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
            // Shopee's category tree ("Parent > Child", by Shopee category id) — shared by every shop
            'shopeeCategories' => fn () => $this->shopeeCategoryOptions(),
            'exports' => JobTracker::whereIn('config_code', array_keys(self::CONFIG_PLATFORMS))->where('user_id', $user->id)
                ->latest('id')->limit(10)->get()
                ->map(fn (JobTracker $job) => [
                    'id' => $job->id,
                    'platform' => self::CONFIG_PLATFORMS[$job->config_code] ?? null,
                    'status' => $job->status,
                    'rows' => (int) $job->total_rows_processed,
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
