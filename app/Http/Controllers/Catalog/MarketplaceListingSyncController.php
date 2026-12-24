<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\ListsMarketplaceListingShops;
use App\Http\Controllers\Controller;
use App\Jobs\SyncMarketplaceListingsJob;
use App\Models\MarketplaceListingSyncRun;
use App\Models\SalesPlatformShop;
use App\Services\Marketplace\Listings\MarketplaceListingSyncRunner;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ซิงค์สินค้ามาร์เก็ตเพลส": every shop's listing sync state (listing counts, last run) with a
 * sync button per shop / for the ticked shops / for all of them, and
 * "ประวัติการซิงค์สินค้ามาร์เก็ตเพลส": the latest sync runs of every shop. A sync re-reads one
 * shop's listings (read-only marketplace calls) and re-runs the auto-match — queued
 * (SyncMarketplaceListingsJob → MarketplaceListingSyncRunner, which records the runs). The
 * listings themselves are on the Product Matching page (ProductMatchingController).
 */
class MarketplaceListingSyncController extends Controller
{
    use ListsMarketplaceListingShops;

    private const STATUSES = [MarketplaceListingSyncRun::STATUS_RUNNING, MarketplaceListingSyncRun::STATUS_SUCCESS, MarketplaceListingSyncRun::STATUS_FAILED];

    public function __construct(private readonly MarketplaceListingSyncRunner $runner) {}

    public function index(Request $request): Response
    {
        $shopRows = $this->shopRows($this->accessibleShops($request));

        return Inertia::render('catalog/marketplace/listing-sync', [
            'shops' => $shopRows->map(fn (array $shop) => $shop + ['running' => $this->runner->isRunning($shop['id'])])->all(),
            'platforms' => $this->platformOptions($shopRows),
        ]);
    }

    public function history(Request $request): Response
    {
        $shopRows = $this->shopRows($this->accessibleShops($request));
        $shopsById = $shopRows->keyBy('id');

        $platform = (string) $request->input('platform', '');
        if (! in_array($platform, self::PLATFORM_ORDER, true)) {
            $platform = '';
        }
        $scope = $platform === '' ? $shopRows : $shopRows->where('platform', $platform);
        $shopId = (int) $request->input('shop_id', 0);
        if ($shopId && ! $scope->contains('id', $shopId)) {
            $shopId = 0;
        }
        $status = in_array($request->input('status'), self::STATUSES, true) ? $request->input('status') : '';
        $trigger = in_array($request->input('trigger'), MarketplaceListingSyncRun::TRIGGERS, true) ? $request->input('trigger') : '';
        $perPage = (int) $request->input('per_page', 25);
        if (! in_array($perPage, [25, 50, 100], true)) {
            $perPage = 25;
        }

        // the column header filters and sort (TableQuery); a run's platform is its shop's
        $shopName = DB::raw('(select s.name from sales_platform_shops s where s.id = marketplace_listing_sync_runs.sales_platform_shop_id)');
        $table = TableQuery::make($request, [
            'started' => TableColumn::date('started_at'),
            'platform' => TableColumn::option()
                ->filterUsing(fn ($q, string $value) => $q->whereIn('sales_platform_shop_id', $shopRows->where('platform', $value)->pluck('id')->all()))
                ->sortBy(false),
            'shop' => TableColumn::option('sales_platform_shop_id')->sortBy($shopName),
            'trigger' => TableColumn::option('trigger'),
            'status' => TableColumn::option('status'),
            'duration' => TableColumn::sortOnly('duration_ms'),
        ]);

        $runs = MarketplaceListingSyncRun::query()
            ->whereIn('sales_platform_shop_id', $shopId ? [$shopId] : $scope->pluck('id')->all())
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($trigger !== '', fn ($q) => $q->where('trigger', $trigger))
            ->tap(fn ($q) => $table->apply($q, fn ($q) => $q->orderByDesc('started_at')))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString()
            ->through(fn (MarketplaceListingSyncRun $run) => $this->runPayload($run) + [
                'shop_id' => $run->sales_platform_shop_id,
                'shop_name' => $shopsById[$run->sales_platform_shop_id]['name'] ?? null,
                'platform' => $shopsById[$run->sales_platform_shop_id]['platform'] ?? null,
                'platform_label' => $shopsById[$run->sales_platform_shop_id]['platform_label'] ?? null,
            ]);

        return Inertia::render('catalog/marketplace/listing-sync-history', [
            'runs' => $runs,
            'shops' => $shopRows->map(fn (array $shop) => [
                'id' => $shop['id'],
                'name' => $shop['name'],
                'platform' => $shop['platform'],
                'platform_label' => $shop['platform_label'],
            ])->all(),
            'platforms' => $this->platformOptions($shopRows),
            'filters' => [
                'platform' => $platform,
                'shop_id' => $shopId ?: null,
                'status' => $status,
                'trigger' => $trigger,
                'per_page' => $perPage,
                ...$table->props(),
            ],
        ]);
    }

    /**
     * Queues a listing re-sync for one shop (shop_id), the ticked shops (shop_ids), or every
     * shop the user can access (neither).
     */
    public function sync(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'shop_id' => ['nullable', 'integer', 'exists:sales_platform_shops,id'],
            'shop_ids' => ['nullable', 'array', 'max:200'],
            'shop_ids.*' => ['integer', 'exists:sales_platform_shops,id'],
        ]);

        $shops = $this->accessibleShops($request);
        $wanted = collect($validated['shop_ids'] ?? [])
            ->when(! empty($validated['shop_id']), fn ($ids) => $ids->push($validated['shop_id']))
            ->map(fn ($id) => (int) $id)->unique();
        if ($wanted->isNotEmpty()) {
            $shops = $shops->whereIn('id', $wanted->all())->values();
            if ($shops->count() !== $wanted->count()) {
                abort(403);
            }
        }
        if ($shops->isEmpty()) {
            return back()->with('warning', 'ไม่มีร้านที่ซิงค์ได้');
        }

        // a shop whose sync is already running (button pressed twice, or the
        // nightly run is on it right now) isn't queued again
        $busy = $shops->filter(fn (SalesPlatformShop $shop) => $this->runner->isRunning($shop->id))->values();
        if ($busy->count() === $shops->count()) {
            return back()->with('warning', $shops->count() === 1
                ? "กำลังซิงค์ร้าน {$shops->first()->name} อยู่ — รอให้เสร็จแล้วรีเฟรชหน้านี้"
                : 'ทุกร้านที่เลือกกำลังซิงค์อยู่ — รอให้เสร็จก่อน');
        }
        $shops = $shops->reject(fn (SalesPlatformShop $shop) => $busy->contains('id', $shop->id))->values();

        foreach ($shops as $shop) {
            SyncMarketplaceListingsJob::dispatch($shop->id);
        }

        $message = $shops->count() === 1
            ? "เริ่มซิงค์ร้าน {$shops->first()->name} แล้ว — ข้อมูลจะอัปเดตเมื่อเสร็จ (อาจใช้เวลาหลายนาที)"
            : "เริ่มซิงค์ {$shops->count()} ร้านแล้ว — ข้อมูลจะอัปเดตเมื่อเสร็จ (อาจใช้เวลาหลายนาที)";
        if ($busy->isNotEmpty()) {
            $message .= ' — ข้าม '.$busy->pluck('name')->implode(', ').' (กำลังซิงค์อยู่)';
        }

        return back()->with('success', $message);
    }
}
