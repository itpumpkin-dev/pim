<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Services\Shopee\ShopeeAccountResolver;
use App\Services\Shopee\ShopeeAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Shopee Access Token" page — this app's own Shopee connection. A shop
 * linked to one of these tokens (sales_platform_shops.marketplace_token_id)
 * calls Shopee with it instead of n8n's shopee_tokens (ShopeeAccountResolver):
 * partner_id / partner_key per environment, "Connect shop" (Shopee's
 * authorisation page → callback → tokens), manual refresh and disconnect.
 * Automatic refresh: `marketplace:refresh-tokens` (every 30 minutes).
 */
class ShopeeConnectionController extends Controller
{
    private const SESSION_KEY = 'shopee_auth';

    public function __construct(private readonly ShopeeAuthService $auth) {}

    public function index(Request $request): Response
    {
        $apps = MarketplaceApp::where('platform', 'shopee')->get()->keyBy('environment');
        $linkedShops = SalesPlatformShop::whereNotNull('marketplace_token_id')->pluck('name', 'marketplace_token_id');

        return Inertia::render('catalog/marketplace-connections/shopee', [
            'apps' => collect(MarketplaceApp::ENVIRONMENTS)->mapWithKeys(fn (string $env) => [$env => $apps->has($env) ? [
                'id' => $apps[$env]->id,
                'partner_id' => $apps[$env]->partner_id,
                'has_key' => true,
                'updated_at' => $apps[$env]->updated_at?->toIso8601String(),
            ] : null])->all(),
            'tokens' => MarketplaceToken::with('app:id,environment', 'connectedBy:id,first_name,last_name')
                ->where('platform', 'shopee')
                ->orderBy('shop_name')
                ->get()
                ->map(fn (MarketplaceToken $t) => [
                    'id' => $t->id,
                    'environment' => $t->app?->environment,
                    'shop_id' => $t->shop_id,
                    'shop_name' => $t->shop_name,
                    'region' => $t->region,
                    'status' => $t->status,
                    'access_token_expires_at' => $t->access_token_expires_at?->toIso8601String(),
                    'refresh_token_expires_at' => $t->refresh_token_expires_at?->toIso8601String(),
                    'authorization_expires_at' => $t->authorization_expires_at?->toIso8601String(),
                    'last_refreshed_at' => $t->last_refreshed_at?->toIso8601String(),
                    'last_error' => $t->last_error,
                    'connected_by' => $t->connectedBy?->name,
                    'linked_shop' => $linkedShops[$t->id] ?? null,
                ]),
            'callbackUrl' => route('catalog.marketplaceConnections.shopee.callback'),
            'canManage' => (bool) $request->user()?->hasPermission('marketplace_connections', 'manage_marketplace_connections'),
        ]);
    }

    public function saveApp(Request $request, string $environment): RedirectResponse
    {
        abort_unless(in_array($environment, MarketplaceApp::ENVIRONMENTS, true), 404);
        $app = MarketplaceApp::firstOrNew(['platform' => 'shopee', 'environment' => $environment]);

        $validated = $request->validate([
            'partner_id' => ['required', 'regex:/^\d+$/', 'max:20'],
            // blank on an existing app = keep the stored key
            'partner_key' => [Rule::requiredIf(! $app->exists), 'nullable', 'string', 'max:255'],
        ]);

        $app->partner_id = $validated['partner_id'];
        if (($validated['partner_key'] ?? '') !== '') {
            $app->partner_key = trim($validated['partner_key']);
        }
        $app->updated_by = $request->user()?->id;
        $wasNew = ! $app->exists;
        $app->save();

        // never the key itself
        AuditLog::record($wasNew ? 'created' : 'updated', $app, null, ['environment' => $environment, 'partner_id' => $app->partner_id, 'partner_key_changed' => ($validated['partner_key'] ?? '') !== '']);

        return back()->with('success', __('Shopee app settings saved.'));
    }

    /** Sends the browser to Shopee's authorisation page. */
    public function connect(Request $request, string $environment): RedirectResponse
    {
        $app = MarketplaceApp::where(['platform' => 'shopee', 'environment' => $environment])->first();
        if (! $app) {
            return back()->with('error', __('Save the Shopee app settings for this environment first.'));
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'app_id' => $app->id, 'started_at' => now()->getTimestamp()]);

        $redirect = route('catalog.marketplaceConnections.shopee.callback', ['state' => $state]);

        return redirect()->away($this->auth->authUrl($app, $redirect));
    }

    /** Shopee redirects here with ?code=&shop_id= (or main_account_id=). */
    public function callback(Request $request): RedirectResponse
    {
        $index = redirect()->route('catalog.marketplaceConnections.shopee.index');
        $pending = $request->session()->pull(self::SESSION_KEY);

        // state rides along in our redirect URL; should Shopee ever drop that
        // query string, the request must at least come from the session that
        // started it, within 10 minutes
        $state = $request->query('state');
        $valid = $pending && ($state !== null
            ? hash_equals((string) $pending['state'], (string) $state)
            : now()->getTimestamp() - (int) ($pending['started_at'] ?? 0) <= 600);
        if (! $valid) {
            return $index->with('error', __('The Shopee authorisation link has expired. Please click Connect shop again.'));
        }
        $code = (string) $request->query('code', '');
        if ($code === '') {
            return $index->with('error', __('Shopee did not return an authorisation code.'));
        }

        $app = MarketplaceApp::findOrFail($pending['app_id']);

        try {
            $tokens = $this->auth->exchangeCode($app, $code, $request->query('shop_id'), $request->query('main_account_id'));
        } catch (\Throwable $e) {
            Log::warning('Shopee token exchange failed', ['error' => $e->getMessage()]);

            return $index->with('error', __('Shopee token request failed: :message', ['message' => $e->getMessage()]));
        }

        $names = [];
        foreach ($tokens['shop_ids'] as $shopId) {
            $token = MarketplaceToken::updateOrCreate(
                ['marketplace_app_id' => $app->id, 'shop_id' => $shopId],
                [
                    'platform' => 'shopee',
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $tokens['refresh_token'],
                    'access_token_expires_at' => now()->addSeconds($tokens['expire_in']),
                    'refresh_token_expires_at' => now()->addDays(ShopeeAuthService::REFRESH_TOKEN_DAYS),
                    'status' => MarketplaceToken::STATUS_ACTIVE,
                    'last_refreshed_at' => now(),
                    'last_error' => null,
                    'expiry_notified_at' => null,
                    'connected_by' => $request->user()?->id,
                ],
            );

            try {
                $token->fill($this->auth->fetchShopInfo($token))->save();
            } catch (\Throwable $e) {
                // tokens are saved; the name / expiry just stays blank
                Log::info('Shopee get_shop_info failed after connect', ['shop_id' => $shopId, 'error' => $e->getMessage()]);
            }

            $names[] = $token->shop_name ?: $shopId;
            AuditLog::record('connected', $token, null, ['shop_id' => $shopId, 'shop_name' => $token->shop_name, 'environment' => $app->environment]);
        }

        // an existing Shopee shop with the same shop_id starts using the new (live) token right away
        ShopeeAccountResolver::linkShops();

        return $index->with('success', __('Connected Shopee shop: :shops', ['shops' => implode(', ', $names)]));
    }

    public function refresh(Request $request, MarketplaceToken $token): RedirectResponse
    {
        abort_unless($token->platform === 'shopee', 404);

        try {
            $this->auth->refresh($token);
        } catch (\Throwable $e) {
            $token->update(['status' => MarketplaceToken::STATUS_REFRESH_FAILED, 'last_error' => $e->getMessage()]);

            return back()->with('error', __('Token refresh failed: :message', ['message' => $e->getMessage()]));
        }

        return back()->with('success', __('Access token refreshed.'));
    }

    /** Removes the stored tokens (the seller can also cancel the authorisation in Shopee Seller Centre). */
    public function destroy(Request $request, MarketplaceToken $token): RedirectResponse
    {
        abort_unless($token->platform === 'shopee', 404);
        AuditLog::record('deleted', $token, ['shop_id' => $token->shop_id, 'shop_name' => $token->shop_name]);
        $token->delete();

        return back()->with('success', __('Shop disconnected.'));
    }
}
