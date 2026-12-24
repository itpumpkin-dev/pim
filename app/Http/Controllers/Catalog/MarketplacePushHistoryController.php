<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Catalog\Concerns\ListsMarketplaceListingShops;
use App\Http\Controllers\Controller;
use App\Models\Attribute;
use App\Models\ProductMarketplaceSyncJob;
use App\Models\SalesPlatformShop;
use App\Services\Catalog\ProductNameLookup;
use App\Services\Marketplace\Listings\MarketplaceListingFetcherResolver;
use App\Support\Tables\TableColumn;
use App\Support\Tables\TableQuery;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ประวัติการแชร์สินค้าไปมาร์เก็ตเพลส": every push / deactivate / delete of a PIM product to a
 * marketplace shop (the ProductMarketplaceSyncJob rows MarketplaceSyncDispatcher records — one
 * per call, from the Product Mapping object page's push step or auto-sync), newest first, for
 * the shops the user can access. Read-only; the pushes themselves happen in PlatformPushController
 * / ProductController. Not to be confused with the listing sync history
 * (MarketplaceListingSyncController::history), which is about reading listings *from* the shops.
 */
class MarketplacePushHistoryController extends Controller
{
    use ListsMarketplaceListingShops;

    private const ACTIONS = ['push', 'deactivate', 'delete'];

    private const STATUSES = ['queued', 'processing', 'completed', 'failed'];

    /** manual = a user pressed the button (user_id set); auto = auto-sync (user_id null) */
    private const TRIGGERS = ['manual', 'auto'];

    private const PER_PAGE = [25, 50, 100];

    public function index(Request $request): Response
    {
        $shops = $this->accessibleShops($request)->map(function (SalesPlatformShop $shop) {
            $platform = MarketplaceListingFetcherResolver::platformKey($shop);

            return [
                'id' => $shop->id,
                'name' => $shop->name,
                'platform' => $platform,
                'platform_label' => self::PLATFORM_LABEL[$platform] ?? $platform,
            ];
        })->values();
        $shopsById = $shops->keyBy('id');

        $platform = (string) $request->input('platform', '');
        if (! in_array($platform, self::PLATFORM_ORDER, true)) {
            $platform = '';
        }
        $scope = $platform === '' ? $shops : $shops->where('platform', $platform);
        $shopId = (int) $request->input('shop_id', 0);
        if ($shopId && ! $scope->contains('id', $shopId)) {
            $shopId = 0;
        }
        $action = in_array($request->input('action'), self::ACTIONS, true) ? $request->input('action') : '';
        $status = in_array($request->input('status'), self::STATUSES, true) ? $request->input('status') : '';
        $trigger = in_array($request->input('trigger'), self::TRIGGERS, true) ? $request->input('trigger') : '';
        $search = trim((string) $request->input('search', ''));
        $perPage = (int) $request->input('per_page', 25);
        if (! in_array($perPage, self::PER_PAGE, true)) {
            $perPage = 25;
        }

        // the column header filters and sort (TableQuery): the product by SKU or name as the search does,
        // a job's platform is its shop's, the user as the rows show it (none = sent automatically)
        $t = 'product_marketplace_sync_jobs';
        $table = TableQuery::make($request, [
            'time' => TableColumn::date("{$t}.created_at"),
            'product' => TableColumn::text()
                ->filterUsing(fn (Builder $q, string $value) => match ($value) {
                    TableColumn::EMPTY => $q->whereNull("{$t}.product_id"),
                    TableColumn::FILLED => $q->whereNotNull("{$t}.product_id"),
                    default => $this->applySearch($q, $value),
                })
                ->sortBy(DB::raw("(select p.sku from products p where p.id = {$t}.product_id)")),
            'platform' => TableColumn::option()
                ->filterUsing(fn (Builder $q, string $value) => $q->whereIn("{$t}.sales_platform_shop_id", $shops->where('platform', $value)->pluck('id')->all() ?: [0]))
                ->sortBy(false),
            'shop' => TableColumn::option("{$t}.sales_platform_shop_id")
                ->sortBy(DB::raw("(select s.name from sales_platform_shops s where s.id = {$t}.sales_platform_shop_id)")),
            'action' => TableColumn::option("{$t}.action"),
            'status' => TableColumn::option("{$t}.status"),
            'user' => TableColumn::text(DB::raw("(select coalesce(nullif(trim(concat_ws(' ', u.first_name, u.last_name)), ''), u.username) from users u where u.id = {$t}.user_id)")),
            'message' => TableColumn::text("{$t}.message"),
        ]);

        $jobs = ProductMarketplaceSyncJob::query()
            ->with(['product:id,sku,parent_id', 'user:id,username,first_name,last_name'])
            ->whereIn('sales_platform_shop_id', $shopId ? [$shopId] : ($scope->pluck('id')->all() ?: [0]))
            ->when($action !== '', fn (Builder $q) => $q->where('action', $action))
            ->when($status !== '', fn (Builder $q) => $q->where('status', $status))
            ->when($trigger === 'manual', fn (Builder $q) => $q->whereNotNull('user_id'))
            ->when($trigger === 'auto', fn (Builder $q) => $q->whereNull('user_id'))
            ->when($search !== '', fn (Builder $q) => $this->applySearch($q, $search))
            ->tap(fn (Builder $q) => $table->apply($q, fn ($q) => $q->orderByDesc('created_at')))
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();

        $names = ProductNameLookup::names(collect($jobs->items())->pluck('product_id'));

        $jobs->through(function (ProductMarketplaceSyncJob $job) use ($shopsById, $names) {
            $shop = $shopsById->get($job->sales_platform_shop_id);
            $user = $job->user;
            $userName = $user ? trim("{$user->first_name} {$user->last_name}") : '';

            return [
                'id' => $job->id,
                'product_id' => $job->product_id,
                // the Product Mapping object page lists top-level products — a variant opens its parent
                'open_product_id' => $job->product?->parent_id ?? $job->product_id,
                'sku' => $job->product?->sku,
                'name' => $names[$job->product_id] ?? null,
                'shop_id' => $job->sales_platform_shop_id,
                'shop_name' => $shop['name'] ?? null,
                'platform' => $shop['platform'] ?? $job->platform,
                'platform_label' => $shop['platform_label'] ?? (self::PLATFORM_LABEL[$job->platform] ?? $job->platform),
                'action' => $job->action,
                'status' => $job->status,
                'message' => $job->message,
                'user' => $user ? ($userName !== '' ? $userName : $user->username) : null,
                'created_at' => $job->created_at?->toIso8601String(),
                'updated_at' => $job->updated_at?->toIso8601String(),
            ];
        });

        return Inertia::render('catalog/marketplace/push-history', [
            'jobs' => $jobs,
            'shops' => $shops->all(),
            'platforms' => collect(self::PLATFORM_ORDER)
                ->filter(fn (string $p) => $shops->contains('platform', $p))
                ->map(fn (string $p) => ['value' => $p, 'label' => self::PLATFORM_LABEL[$p]])
                ->values()
                ->all(),
            'filters' => [
                'search' => $search,
                'platform' => $platform,
                'shop_id' => $shopId ?: null,
                'action' => $action,
                'status' => $status,
                'trigger' => $trigger,
                'per_page' => $perPage,
                ...$table->props(),
            ],
        ]);
    }

    /** SKU, or the product name (pname) in any locale */
    private function applySearch(Builder $q, string $search): void
    {
        $like = '%'.addcslashes($search, '%_\\').'%';
        $nameAttrId = Attribute::idForCode('pname');

        $q->whereIn('product_id', function ($sub) use ($like, $nameAttrId) {
            $sub->select('products.id')->from('products')->where(function ($w) use ($like, $nameAttrId) {
                $w->where('products.sku', 'ilike', $like);
                if ($nameAttrId) {
                    $w->orWhereExists(fn ($e) => $e->select(DB::raw(1))->from('product_values')
                        ->whereColumn('product_values.product_id', 'products.id')
                        ->where('product_values.attribute_id', $nameAttrId)
                        ->where('product_values.value', 'ilike', $like));
                }
            });
        });
    }
}
