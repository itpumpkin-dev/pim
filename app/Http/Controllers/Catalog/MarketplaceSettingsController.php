<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\Channel;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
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
 */
class MarketplaceSettingsController extends Controller
{
    public function index(Request $request): Response
    {
        $user = $request->user();
        $canChannels = (bool) $user?->hasPermission('channels', 'list_channels');
        $canConnections = (bool) $user?->hasPermission('marketplace_connections', 'list_marketplace_connections');
        abort_unless($canChannels || $canConnections, 403, 'You do not have permission to perform this action.');

        $tokens = [];
        if ($canConnections) {
            foreach (['shopee', 'lazada', 'tiktok'] as $platform) {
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
}
