<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Services\Marketplace\ShopTokenSource;
use App\Services\WooCommerce\WooCommerceCredentials;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "ตั้งค่ามาร์เก็ตเพลส" — one sidebar entry for the sales channel pages and
 * the Shopee / Lazada / TikTok Access Token and WooCommerce Connection
 * pages, shown as cards with a short status each. Cards follow the
 * viewer's permissions (channels.list_channels /
 * marketplace_connections.list_marketplace_connections); neither → 403.
 *
 * tokenHealth(): the "สุขภาพ Token" page for the n8n → PIM switch-over —
 * every own token with what is wrong / coming up, and every Shopee /
 * Lazada / TikTok shop with what it calls the API with now.
 */
class MarketplaceSettingsController extends Controller
{
    private const PLATFORMS = ['shopee', 'lazada', 'tiktok'];

    /** a refresh token / seller authorisation ending within this many days is a warning */
    private const WARN_DAYS = 7;

    /** no successful refresh for this long is a warning (the job runs every 30 minutes) */
    private const STALE_HOURS = ['shopee' => 6, 'lazada' => 48, 'tiktok' => 48];

    public function index(Request $request): Response
    {
        $user = $request->user();
        $canChannels = (bool) $user?->hasPermission('channels', 'list_channels');
        $canConnections = (bool) $user?->hasPermission('marketplace_connections', 'list_marketplace_connections');
        abort_unless($canChannels || $canConnections, 403, 'You do not have permission to perform this action.');

        $tokens = [];
        if ($canConnections) {
            foreach (self::PLATFORMS as $platform) {
                $rows = MarketplaceToken::where('platform', $platform)->get(['id', 'status', 'access_token_expires_at', 'meta', 'last_refreshed_at']);
                $problems = $rows->filter(fn (MarketplaceToken $t) => $t->status !== MarketplaceToken::STATUS_ACTIVE
                    || ($t->access_token_expires_at && $t->access_token_expires_at->isPast()))->count();
                $tokens[$platform] = [
                    'connected' => $platform === 'tiktok'
                        // one TikTok token per seller covers several shops
                        ? $rows->sum(fn (MarketplaceToken $t) => count((array) ($t->meta['shops'] ?? [])))
                        : $rows->count(),
                    'problems' => $problems,
                    'linked' => SalesPlatformShop::whereIn('marketplace_token_id', $rows->pluck('id'))->count(),
                    'last_refreshed_at' => $rows->max('last_refreshed_at')?->toIso8601String(),
                ];
            }
        }

        return Inertia::render('catalog/marketplace-settings/index', [
            'channels' => $canChannels ? [
                'channels' => Channel::count(),
                'shops' => SalesPlatformShop::count(),
            ] : null,
            'tokens' => $canConnections ? $tokens : null,
            'woocommerce' => $canConnections ? [
                'source' => WooCommerceCredentials::configured() ? WooCommerceCredentials::current()['source'] : null,
            ] : null,
        ]);
    }

    public function tokenHealth(): Response
    {
        $tokens = MarketplaceToken::with('app')->whereIn('platform', self::PLATFORMS)->orderBy('platform')->orderBy('id')->get()->keyBy('id');

        $shops = SalesPlatformShop::with('platform:id,code,name')
            ->whereHas('platform', fn ($q) => $q->whereIn('code', self::PLATFORMS))
            ->orderBy('sales_platform_id')->orderBy('name')
            ->get()
            ->map(fn (SalesPlatformShop $shop) => [
                'id' => $shop->id,
                'platform' => $shop->platform->code,
                'name' => $shop->name,
                'code' => $shop->code,
                'is_active' => (bool) $shop->is_active,
                'token_source' => ShopTokenSource::resolve($shop, $tokens),
            ])
            ->values();

        $linkedShops = SalesPlatformShop::whereNotNull('marketplace_token_id')->get(['name', 'marketplace_token_id'])
            ->groupBy('marketplace_token_id')->map(fn ($g) => $g->pluck('name')->all());

        $tokenRows = $tokens->values()->map(function (MarketplaceToken $t) use ($linkedShops) {
            [$health, $issues] = self::health($t, $linkedShops[$t->id] ?? []);

            return [
                'id' => $t->id,
                'platform' => $t->platform,
                'environment' => $t->app?->environment,
                'shop_name' => $t->shop_name,
                // TikTok's seller open_id is long and meaningless to people
                'shop_id' => $t->platform === 'tiktok' ? null : $t->shop_id,
                'region' => $t->region,
                'status' => $t->status,
                'access_token_expires_at' => $t->access_token_expires_at?->toIso8601String(),
                'refresh_token_expires_at' => $t->refresh_token_expires_at?->toIso8601String(),
                'authorization_expires_at' => $t->authorization_expires_at?->toIso8601String(),
                'last_refreshed_at' => $t->last_refreshed_at?->toIso8601String(),
                'last_error' => $t->status === MarketplaceToken::STATUS_ACTIVE ? null : $t->last_error,
                'linked_shops' => $linkedShops[$t->id] ?? [],
                'health' => $health,
                'issues' => $issues,
            ];
        })->values();

        $sources = $shops->countBy(fn ($s) => $s['token_source']['source'] ?? 'none');

        return Inertia::render('catalog/marketplace-settings/token-health', [
            'summary' => [
                'shops' => $shops->count(),
                'pim' => $sources['pim'] ?? 0,
                'n8n' => $sources['n8n'] ?? 0,
                'none' => $sources['none'] ?? 0,
                'tokens' => $tokenRows->count(),
                'errors' => $tokenRows->where('health', 'error')->count(),
                'warnings' => $tokenRows->where('health', 'warning')->count(),
            ],
            'tokens' => $tokenRows,
            'shops' => $shops,
            'checkedAt' => now()->toIso8601String(),
        ]);
    }

    /**
     * ok / warning / error and the issue codes behind it (the page words them).
     *
     * @param  list<string>  $linkedShops
     * @return array{0: 'ok'|'warning'|'error', 1: list<string>}
     */
    private static function health(MarketplaceToken $t, array $linkedShops): array
    {
        $errors = [];
        $warnings = [];
        $soon = now()->addDays(self::WARN_DAYS);

        if ($t->status === MarketplaceToken::STATUS_REFRESH_FAILED) {
            $errors[] = 'refresh_failed';
        } elseif ($t->status === MarketplaceToken::STATUS_EXPIRED) {
            $errors[] = 'expired';
        }
        if ($t->status === MarketplaceToken::STATUS_ACTIVE && $t->access_token_expires_at?->isPast()) {
            $errors[] = 'access_expired';
        }
        if ($t->refresh_token_expires_at?->isPast()) {
            $errors[] = 'refresh_token_expired';
        } elseif ($t->refresh_token_expires_at?->lt($soon)) {
            $warnings[] = 'refresh_token_expiring';
        }
        if ($t->authorization_expires_at?->isPast()) {
            $errors[] = 'authorization_expired';
        } elseif ($t->authorization_expires_at?->lt($soon)) {
            $warnings[] = 'authorization_expiring';
        }
        if ($t->status === MarketplaceToken::STATUS_ACTIVE
            && (! $t->last_refreshed_at || $t->last_refreshed_at->lt(now()->subHours(self::STALE_HOURS[$t->platform] ?? 48)))
            && ($t->last_refreshed_at || $t->created_at?->lt(now()->subHours(self::STALE_HOURS[$t->platform] ?? 48)))) {
            $warnings[] = 'not_refreshed';
        }
        if ($linkedShops === [] && $t->app?->environment !== 'test') {
            $warnings[] = 'not_linked';
        }

        $issues = array_values(array_unique([...$errors, ...$warnings]));

        return [$errors ? 'error' : ($warnings ? 'warning' : 'ok'), $issues];
    }
}
