<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Services\Lazada\LazadaAccountResolver;
use App\Services\Lazada\LazadaAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "Lazada Access Token" page — this app's own Lazada connection. A shop
 * linked to one of these tokens (sales_platform_shops.marketplace_token_id)
 * calls Lazada with it instead of n8n's lazada_tokens (LazadaAccountResolver): the
 * Seller In-house App's app_key / app_secret (one app, stored as environment
 * "live"), "Connect shop" (Lazada's authorisation page → callback → tokens),
 * manual refresh and disconnect. Automatic refresh:
 * `marketplace:refresh-tokens`.
 *
 * Lazada must redirect to exactly the Callback URL registered on the app, so
 * nothing is appended to it; `state` goes as its own authorise parameter and
 * the callback also accepts its absence within 10 minutes of Connect (same
 * session), like the Shopee page.
 */
class LazadaConnectionController extends Controller
{
    private const SESSION_KEY = 'lazada_auth';

    private const ENVIRONMENT = 'live';

    public function __construct(private readonly LazadaAuthService $auth) {}

    public function index(Request $request): Response
    {
        $app = MarketplaceApp::where(['platform' => 'lazada', 'environment' => self::ENVIRONMENT])->first();
        $linkedShops = SalesPlatformShop::whereNotNull('marketplace_token_id')->pluck('name', 'marketplace_token_id');

        return Inertia::render('catalog/marketplace-connections/lazada', [
            'app' => $app ? [
                'id' => $app->id,
                'app_key' => $app->partner_id,
                'updated_at' => $app->updated_at?->toIso8601String(),
            ] : null,
            'tokens' => MarketplaceToken::with('connectedBy:id,first_name,last_name')
                ->where('platform', 'lazada')
                ->orderBy('shop_name')
                ->get()
                ->map(fn (MarketplaceToken $t) => [
                    'id' => $t->id,
                    'shop_id' => $t->shop_id,
                    'shop_name' => $t->shop_name,
                    'region' => $t->region,
                    'status' => $t->status,
                    'access_token_expires_at' => $t->access_token_expires_at?->toIso8601String(),
                    'refresh_token_expires_at' => $t->refresh_token_expires_at?->toIso8601String(),
                    'last_refreshed_at' => $t->last_refreshed_at?->toIso8601String(),
                    'last_error' => $t->last_error,
                    'connected_by' => $t->connectedBy?->name,
                    'linked_shop' => $linkedShops[$t->id] ?? null,
                ]),
            'callbackUrl' => route('catalog.marketplaceConnections.lazada.callback'),
            'canManage' => (bool) $request->user()?->hasPermission('marketplace_connections', 'manage_marketplace_connections'),
        ]);
    }

    public function saveApp(Request $request): RedirectResponse
    {
        $app = MarketplaceApp::firstOrNew(['platform' => 'lazada', 'environment' => self::ENVIRONMENT]);

        $validated = $request->validate([
            'app_key' => ['required', 'regex:/^\d+$/', 'max:20'],
            // blank on an existing app = keep the stored secret
            'app_secret' => [Rule::requiredIf(! $app->exists), 'nullable', 'string', 'max:255'],
        ]);

        $app->partner_id = $validated['app_key'];
        if (($validated['app_secret'] ?? '') !== '') {
            $app->partner_key = trim($validated['app_secret']);
        }
        $app->updated_by = $request->user()?->id;
        $wasNew = ! $app->exists;
        $app->save();

        // never the secret itself
        AuditLog::record($wasNew ? 'created' : 'updated', $app, null, ['platform' => 'lazada', 'app_key' => $app->partner_id, 'app_secret_changed' => ($validated['app_secret'] ?? '') !== '']);

        return back()->with('success', __('Lazada app settings saved.'));
    }

    /** Sends the browser to Lazada's authorisation page. */
    public function connect(Request $request): RedirectResponse
    {
        $app = MarketplaceApp::where(['platform' => 'lazada', 'environment' => self::ENVIRONMENT])->first();
        if (! $app) {
            return back()->with('error', __('Save the Lazada App Key and App Secret first.'));
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'app_id' => $app->id, 'started_at' => now()->getTimestamp()]);

        return redirect()->away($this->auth->authUrl($app, route('catalog.marketplaceConnections.lazada.callback'), $state));
    }

    /** Lazada redirects here with ?code= (and ?state= when it passes it back). */
    public function callback(Request $request): RedirectResponse
    {
        $index = redirect()->route('catalog.marketplaceConnections.lazada.index');
        $pending = $request->session()->pull(self::SESSION_KEY);

        $state = $request->query('state');
        $valid = $pending && ($state !== null
            ? hash_equals((string) $pending['state'], (string) $state)
            : now()->getTimestamp() - (int) ($pending['started_at'] ?? 0) <= 600);
        if (! $valid) {
            return $index->with('error', __('The Lazada authorisation link has expired. Please click Connect shop again.'));
        }
        $code = (string) $request->query('code', '');
        if ($code === '') {
            return $index->with('error', __('Lazada did not return an authorisation code.'));
        }

        $app = MarketplaceApp::findOrFail($pending['app_id']);

        try {
            $tokens = $this->auth->exchangeCode($app, $code);
        } catch (\Throwable $e) {
            Log::warning('Lazada token exchange failed', ['error' => $e->getMessage()]);

            return $index->with('error', __('Lazada token request failed: :message', ['message' => $e->getMessage()]));
        }

        $names = [];
        foreach ($tokens['sellers'] as $seller) {
            $token = MarketplaceToken::updateOrCreate(
                ['marketplace_app_id' => $app->id, 'shop_id' => $seller['seller_id']],
                array_merge(LazadaAuthService::expiries($tokens), [
                    'platform' => 'lazada',
                    'region' => $seller['country'],
                    'shop_name' => $tokens['account'],
                    'access_token' => $tokens['access_token'],
                    'refresh_token' => $tokens['refresh_token'],
                    'status' => MarketplaceToken::STATUS_ACTIVE,
                    'last_refreshed_at' => now(),
                    'last_error' => null,
                    'expiry_notified_at' => null,
                    'connected_by' => $request->user()?->id,
                ]),
            );

            try {
                $info = $this->auth->fetchSellerInfo($token);
                if ($info['shop_name']) {
                    $token->update(['shop_name' => $info['shop_name']]);
                }
            } catch (\Throwable $e) {
                // tokens are saved; the name just stays the login account
                Log::info('Lazada seller/get failed after connect', ['seller_id' => $seller['seller_id'], 'error' => $e->getMessage()]);
            }

            $names[] = $token->shop_name ?: $seller['seller_id'];
            AuditLog::record('connected', $token, null, ['platform' => 'lazada', 'seller_id' => $seller['seller_id'], 'shop_name' => $token->shop_name, 'country' => $seller['country']]);
        }

        // an existing Lazada shop with the same seller_id starts using the new token right away
        LazadaAccountResolver::linkShops();

        return $index->with('success', __('Connected Lazada shop: :shops', ['shops' => implode(', ', $names)]));
    }

    public function refresh(Request $request, MarketplaceToken $token): RedirectResponse
    {
        abort_unless($token->platform === 'lazada', 404);

        try {
            $this->auth->refresh($token);
        } catch (\Throwable $e) {
            $token->update(['status' => MarketplaceToken::STATUS_REFRESH_FAILED, 'last_error' => $e->getMessage()]);

            return back()->with('error', __('Token refresh failed: :message', ['message' => $e->getMessage()]));
        }

        return back()->with('success', __('Access token refreshed.'));
    }

    /** Removes the stored tokens (the seller can also revoke the app in Lazada Seller Center). */
    public function destroy(Request $request, MarketplaceToken $token): RedirectResponse
    {
        abort_unless($token->platform === 'lazada', 404);
        AuditLog::record('deleted', $token, ['shop_id' => $token->shop_id, 'shop_name' => $token->shop_name]);
        $token->delete();

        return back()->with('success', __('Shop disconnected.'));
    }
}
