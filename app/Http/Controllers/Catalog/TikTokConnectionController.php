<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceToken;
use App\Models\SalesPlatformShop;
use App\Services\TikTok\TikTokAccountResolver;
use App\Services\TikTok\TikTokAuthService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "TikTok Access Token" page — this app's own TikTok Shop connection. A
 * shop linked to one of these tokens' shops (sales_platform_shops
 * .marketplace_token_id + marketplace_shop_id) calls TikTok with it instead
 * of n8n's tiktok_tokens (TikTokAccountResolver): the
 * Partner Center app's App Key / App Secret / Service ID (one app, stored as
 * environment "live"), "Connect shop" (TikTok's authorise page → callback →
 * tokens + shop list), manual refresh and disconnect. Automatic refresh:
 * `marketplace:refresh-tokens`. One token row per seller (open_id); the
 * shops it covers (with their shop_cipher) are in meta.shops.
 */
class TikTokConnectionController extends Controller
{
    private const SESSION_KEY = 'tiktok_auth';

    private const ENVIRONMENT = 'live';

    public function __construct(private readonly TikTokAuthService $auth) {}

    public function index(Request $request): Response
    {
        $linked = [];
        foreach (SalesPlatformShop::whereNotNull('marketplace_token_id')->whereNotNull('marketplace_shop_id')->get(['name', 'marketplace_token_id', 'marketplace_shop_id']) as $s) {
            $linked[$s->marketplace_token_id.':'.$s->marketplace_shop_id] = $s->name;
        }

        $app = MarketplaceApp::where(['platform' => 'tiktok', 'environment' => self::ENVIRONMENT])->first();

        return Inertia::render('catalog/marketplace-connections/tiktok', [
            'app' => $app ? [
                'id' => $app->id,
                'app_key' => $app->partner_id,
                'service_id' => $app->meta['service_id'] ?? '',
                'updated_at' => $app->updated_at?->toIso8601String(),
            ] : null,
            'tokens' => MarketplaceToken::with('connectedBy:id,first_name,last_name')
                ->where('platform', 'tiktok')
                ->orderBy('shop_name')
                ->get()
                ->map(fn (MarketplaceToken $t) => [
                    'id' => $t->id,
                    'shop_id' => $t->shop_id,
                    'shop_name' => $t->shop_name,
                    'region' => $t->region,
                    // never the cipher — only what the page shows
                    'shops' => collect($t->meta['shops'] ?? [])->map(fn (array $s) => [
                        'id' => $s['id'] ?? '',
                        'name' => $s['name'] ?? null,
                        'region' => $s['region'] ?? null,
                        'linked_shop' => $linked[$t->id.':'.($s['id'] ?? '')] ?? null,
                    ])->values(),
                    'status' => $t->status,
                    'access_token_expires_at' => $t->access_token_expires_at?->toIso8601String(),
                    'refresh_token_expires_at' => $t->refresh_token_expires_at?->toIso8601String(),
                    'last_refreshed_at' => $t->last_refreshed_at?->toIso8601String(),
                    'last_error' => $t->last_error,
                    'connected_by' => $t->connectedBy?->name,
                ]),
            'callbackUrl' => route('catalog.marketplaceConnections.tiktok.callback'),
            'canManage' => (bool) $request->user()?->hasPermission('marketplace_connections', 'manage_marketplace_connections'),
        ]);
    }

    public function saveApp(Request $request): RedirectResponse
    {
        $app = MarketplaceApp::firstOrNew(['platform' => 'tiktok', 'environment' => self::ENVIRONMENT]);

        $validated = $request->validate([
            'app_key' => ['required', 'alpha_num', 'max:50'],
            // blank on an existing app = keep the stored secret
            'app_secret' => [Rule::requiredIf(! $app->exists), 'nullable', 'string', 'max:255'],
            'service_id' => ['required', 'regex:/^\d+$/', 'max:30'],
        ]);

        $app->partner_id = $validated['app_key'];
        if (($validated['app_secret'] ?? '') !== '') {
            $app->partner_key = trim($validated['app_secret']);
        }
        $app->meta = array_merge($app->meta ?? [], ['service_id' => $validated['service_id']]);
        $app->updated_by = $request->user()?->id;
        $wasNew = ! $app->exists;
        $app->save();

        // never the secret itself
        AuditLog::record($wasNew ? 'created' : 'updated', $app, null, ['platform' => 'tiktok', 'app_key' => $app->partner_id, 'service_id' => $validated['service_id'], 'app_secret_changed' => ($validated['app_secret'] ?? '') !== '']);

        return back()->with('success', __('TikTok app settings saved.'));
    }

    /** Sends the browser to TikTok Shop's authorisation page. */
    public function connect(Request $request): RedirectResponse
    {
        $app = MarketplaceApp::where(['platform' => 'tiktok', 'environment' => self::ENVIRONMENT])->first();
        if (! $app || empty($app->meta['service_id'])) {
            return back()->with('error', __('Save the TikTok App Key, App Secret and Service ID first.'));
        }

        $state = Str::random(40);
        $request->session()->put(self::SESSION_KEY, ['state' => $state, 'app_id' => $app->id, 'started_at' => now()->getTimestamp()]);

        return redirect()->away($this->auth->authUrl($app, $state));
    }

    /** TikTok redirects here with ?code=&state= */
    public function callback(Request $request): RedirectResponse
    {
        $index = redirect()->route('catalog.marketplaceConnections.tiktok.index');
        $pending = $request->session()->pull(self::SESSION_KEY);

        $state = $request->query('state');
        $valid = $pending && ($state !== null
            ? hash_equals((string) $pending['state'], (string) $state)
            : now()->getTimestamp() - (int) ($pending['started_at'] ?? 0) <= 600);
        if (! $valid) {
            return $index->with('error', __('The TikTok authorisation link has expired. Please click Connect shop again.'));
        }
        $code = (string) $request->query('code', '');
        if ($code === '') {
            return $index->with('error', __('TikTok did not return an authorisation code.'));
        }

        $app = MarketplaceApp::findOrFail($pending['app_id']);

        try {
            $data = $this->auth->exchangeCode($app, $code);
        } catch (\Throwable $e) {
            Log::warning('TikTok token exchange failed', ['error' => $e->getMessage()]);

            return $index->with('error', __('TikTok token request failed: :message', ['message' => $e->getMessage()]));
        }

        $sellerId = (string) ($data['open_id'] ?? '');
        if ($sellerId === '') {
            return $index->with('error', __('TikTok token request failed: :message', ['message' => 'no open_id']));
        }

        $token = MarketplaceToken::updateOrCreate(
            ['marketplace_app_id' => $app->id, 'shop_id' => $sellerId],
            array_merge(TikTokAuthService::tokenColumns($data), [
                'platform' => 'tiktok',
                'shop_name' => $data['seller_name'] ?? null,
                'region' => $data['seller_base_region'] ?? null,
                'status' => MarketplaceToken::STATUS_ACTIVE,
                'last_refreshed_at' => now(),
                'last_error' => null,
                'expiry_notified_at' => null,
                'connected_by' => $request->user()?->id,
            ]),
        );

        try {
            $token->update(['meta' => array_merge($token->meta ?? [], ['shops' => $this->auth->fetchShops($token)])]);
        } catch (\Throwable $e) {
            // tokens are saved; the shop list can be fetched again with Refresh
            Log::info('TikTok get authorized shops failed after connect', ['open_id' => $sellerId, 'error' => $e->getMessage()]);
        }

        AuditLog::record('connected', $token, null, ['platform' => 'tiktok', 'open_id' => $sellerId, 'seller_name' => $token->shop_name, 'shops' => count($token->meta['shops'] ?? [])]);

        // existing TikTok shops of this seller start using the new token right away
        TikTokAccountResolver::linkShops();

        return $index->with('success', __('Connected TikTok seller: :shops', ['shops' => $token->shop_name ?: $sellerId]));
    }

    /** Refreshes the token and re-reads the seller's shop list. */
    public function refresh(Request $request, MarketplaceToken $token): RedirectResponse
    {
        abort_unless($token->platform === 'tiktok', 404);

        try {
            $this->auth->refresh($token);
        } catch (\Throwable $e) {
            $token->update(['status' => MarketplaceToken::STATUS_REFRESH_FAILED, 'last_error' => $e->getMessage()]);

            return back()->with('error', __('Token refresh failed: :message', ['message' => $e->getMessage()]));
        }

        try {
            $token->update(['meta' => array_merge($token->meta ?? [], ['shops' => $this->auth->fetchShops($token)])]);
        } catch (\Throwable $e) {
            // the token itself is fine — keep the previous shop list
            Log::info('TikTok get authorized shops failed on refresh', ['open_id' => $token->shop_id, 'error' => $e->getMessage()]);
        }

        return back()->with('success', __('Access token refreshed.'));
    }

    /** Removes the stored tokens (the seller can also revoke the app in TikTok Shop Seller Center). */
    public function destroy(Request $request, MarketplaceToken $token): RedirectResponse
    {
        abort_unless($token->platform === 'tiktok', 404);
        AuditLog::record('deleted', $token, ['shop_id' => $token->shop_id, 'shop_name' => $token->shop_name]);
        $token->delete();

        return back()->with('success', __('Shop disconnected.'));
    }
}
