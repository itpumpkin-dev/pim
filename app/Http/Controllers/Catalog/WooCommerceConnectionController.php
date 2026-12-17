<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceApp;
use App\Models\MarketplaceListing;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Services\WooCommerce\WooCommerceCredentials;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "WooCommerce Connection" page — the WooCommerce site's REST API key (and
 * the WordPress Application Password for media uploads) kept in this app
 * instead of .env; WooCommerceClient reads them through
 * WooCommerceCredentials (.env stays the fallback). WooCommerce keys don't
 * expire, so there is nothing to refresh — instead:
 *
 *  - Save: enter / change them by hand (blank secret = keep the stored one).
 *  - Connect: WooCommerce's own key generation (/wc-auth/v1/authorize) — the
 *    admin approves on the store, WooCommerce POSTs a new read_write key to
 *    callback() (api route: server to server, no session), and sends the
 *    browser back to returned(). user_id carries a one-time nonce (cache,
 *    30 min) that callback() checks.
 *  - Test: one authenticated wc/v3 call (+ wp/v2/users/me for the media login).
 *
 * The page also lists the WooCommerce shops set up in PIM (sales_platform_shops) with
 * their listing counts — display only: every one of them calls the single site above.
 */
class WooCommerceConnectionController extends Controller
{
    private const NONCE_PREFIX = 'woocommerce_auth:';

    public function index(Request $request): Response
    {
        $app = WooCommerceCredentials::app();
        $current = WooCommerceCredentials::current();
        $meta = $app?->meta ?? [];

        return Inertia::render('catalog/marketplace-connections/woocommerce', [
            'app' => $app ? [
                'url' => $meta['url'] ?? '',
                'consumer_key_masked' => WooCommerceCredentials::mask($app->partner_id),
                'has_secret' => (string) $app->partner_key !== '',
                'wp_username' => $meta['wp_username'] ?? '',
                'has_wp_app_password' => ! empty($meta['wp_app_password']),
                'key_permissions' => $meta['key_permissions'] ?? null,
                'connected_at' => $meta['connected_at'] ?? null,
                'updated_at' => $app->updated_at?->toIso8601String(),
            ] : null,
            'active' => [
                'source' => WooCommerceCredentials::configured() ? $current['source'] : null,
                'url' => $current['url'],
                'consumer_key_masked' => WooCommerceCredentials::mask($current['consumer_key']),
                'has_wp_login' => ! empty($current['wp_username']) && ! empty($current['wp_app_password']),
            ],
            'lastTest' => $meta['last_test'] ?? null,
            'shops' => $this->shops($request),
            'callbackUrl' => route('api.woocommerce.authCallback'),
            'canManage' => (bool) $request->user()?->hasPermission('marketplace_connections', 'manage_marketplace_connections'),
        ]);
    }

    /** WooCommerce shops of PIM the user may see, with how many listings each has synced. */
    private function shops(Request $request): array
    {
        $platformId = SalesPlatform::where('code', 'woocommerce')->value('id');
        if ($platformId === null) {
            return [];
        }
        $user = $request->user();
        $shops = SalesPlatformShop::where('sales_platform_id', $platformId)->orderBy('name')->get()
            ->filter(fn (SalesPlatformShop $shop) => $user->canAccessShop($shop))->values();

        $stats = MarketplaceListing::whereIn('sales_platform_shop_id', $shops->pluck('id'))
            ->groupBy('sales_platform_shop_id')
            ->selectRaw('sales_platform_shop_id, count(*) as total, count(*) filter (where is_active) as active, max(last_synced_at) as last_synced_at')
            ->get()->keyBy('sales_platform_shop_id');

        return $shops->map(fn (SalesPlatformShop $shop) => [
            'id' => $shop->id,
            'code' => $shop->code,
            'name' => $shop->name,
            'is_active' => (bool) $shop->is_active,
            'listings_total' => (int) ($stats[$shop->id]->total ?? 0),
            'listings_active' => (int) ($stats[$shop->id]->active ?? 0),
            'last_synced_at' => isset($stats[$shop->id]) && $stats[$shop->id]->last_synced_at
                ? Carbon::parse($stats[$shop->id]->last_synced_at)->toIso8601String()
                : null,
        ])->all();
    }

    public function saveApp(Request $request): RedirectResponse
    {
        $app = WooCommerceCredentials::app() ?? new MarketplaceApp([
            'platform' => WooCommerceCredentials::PLATFORM,
            'environment' => WooCommerceCredentials::ENVIRONMENT,
            'partner_id' => '',
            'partner_key' => '',
        ]);

        $validated = $request->validate([
            'url' => ['required', 'url:http,https', 'max:255'],
            // key + secret travel together; both blank = keep what is stored
            'consumer_key' => ['nullable', 'string', 'regex:/^ck_[A-Za-z0-9]+$/', 'max:100', 'required_with:consumer_secret'],
            'consumer_secret' => ['nullable', 'string', 'regex:/^cs_[A-Za-z0-9]+$/', 'max:100', 'required_with:consumer_key'],
            'wp_username' => ['nullable', 'string', 'max:100'],
            'wp_app_password' => ['nullable', 'string', 'max:100'],
        ]);

        $meta = $app->meta ?? [];
        $meta['url'] = rtrim($validated['url'], '/');
        $meta['wp_username'] = trim((string) ($validated['wp_username'] ?? ''));
        if (($validated['wp_app_password'] ?? '') !== '') {
            $meta['wp_app_password'] = Crypt::encryptString(trim($validated['wp_app_password']));
        }
        $keyChanged = ($validated['consumer_key'] ?? '') !== '';
        if ($keyChanged) {
            $app->partner_id = trim($validated['consumer_key']);
            $app->partner_key = trim($validated['consumer_secret']);
            $meta['key_permissions'] = null;
            $meta['connected_at'] = null;
        }
        $app->meta = $meta;
        $app->updated_by = $request->user()?->id;
        $wasNew = ! $app->exists;
        $app->save();

        // never the secrets themselves
        AuditLog::record($wasNew ? 'created' : 'updated', $app, null, [
            'platform' => 'woocommerce',
            'url' => $meta['url'],
            'consumer_key' => WooCommerceCredentials::mask($app->partner_id),
            'key_changed' => $keyChanged,
            'wp_app_password_changed' => ($validated['wp_app_password'] ?? '') !== '',
        ]);

        return back()->with('success', __('WooCommerce settings saved.'));
    }

    /** Sends the browser to the store's WooCommerce key-generation page. */
    public function connect(Request $request): RedirectResponse
    {
        $app = WooCommerceCredentials::app();
        $url = $app?->meta['url'] ?? null;
        if (! $url) {
            return back()->with('error', __('Save the WooCommerce store URL first.'));
        }

        $nonce = Str::random(40);
        Cache::put(self::NONCE_PREFIX.$nonce, ['app_id' => $app->id, 'user_id' => $request->user()?->id], now()->addMinutes(30));
        $request->session()->put('woocommerce_auth_nonce', $nonce);

        return redirect()->away($url.'/wc-auth/v1/authorize?'.http_build_query([
            'app_name' => config('app.name', 'PIM'),
            'scope' => 'read_write',
            'user_id' => $nonce,
            'return_url' => route('catalog.marketplaceConnections.woocommerce.returned'),
            'callback_url' => route('api.woocommerce.authCallback'),
        ]));
    }

    /**
     * WooCommerce POSTs the generated key here (JSON: key_id, user_id,
     * consumer_key, consumer_secret, key_permissions) before it redirects the
     * browser. Server to server — no session or CSRF; the one-time nonce in
     * user_id is the authorisation.
     */
    public function callback(Request $request): JsonResponse
    {
        $nonce = (string) $request->input('user_id', '');
        $pending = $nonce !== '' ? Cache::pull(self::NONCE_PREFIX.$nonce) : null;
        if (! $pending) {
            return response()->json(['message' => 'Unknown or expired request.'], 403);
        }

        $key = (string) $request->input('consumer_key', '');
        $secret = (string) $request->input('consumer_secret', '');
        if (! preg_match('/^ck_[A-Za-z0-9]+$/', $key) || ! preg_match('/^cs_[A-Za-z0-9]+$/', $secret)) {
            return response()->json(['message' => 'Missing consumer key / secret.'], 422);
        }

        $app = MarketplaceApp::find($pending['app_id']);
        if (! $app) {
            return response()->json(['message' => 'Connection settings were removed.'], 410);
        }

        $app->partner_id = $key;
        $app->partner_key = $secret;
        $app->meta = array_merge($app->meta ?? [], [
            'key_permissions' => $request->input('key_permissions'),
            'connected_at' => now()->toIso8601String(),
            'connected_nonce' => hash('sha256', $nonce),
        ]);
        $app->updated_by = $pending['user_id'];
        $app->save();

        AuditLog::record('connected', $app, null, [
            'platform' => 'woocommerce',
            'consumer_key' => WooCommerceCredentials::mask($key),
            'key_permissions' => $request->input('key_permissions'),
        ], $pending['user_id']);

        return response()->json(['ok' => true]);
    }

    /** The browser comes back here (?success=1|0&user_id=nonce) after approving / denying. */
    public function returned(Request $request): RedirectResponse
    {
        $index = redirect()->route('catalog.marketplaceConnections.woocommerce.index');
        $nonce = (string) $request->session()->pull('woocommerce_auth_nonce', '');

        if ($request->query('success') !== '1') {
            return $index->with('error', __('The WooCommerce key was not approved.'));
        }

        $app = WooCommerceCredentials::app();
        if ($nonce !== '' && hash_equals((string) ($app?->meta['connected_nonce'] ?? ''), hash('sha256', $nonce))) {
            return $index->with('success', __('WooCommerce connected — a new API key was saved.'));
        }

        return $index->with('error', __('WooCommerce approved the key, but it did not reach this system. The store must be able to call the callback URL over HTTPS.'));
    }

    /** One authenticated wc/v3 call, plus the WordPress media login when set. */
    public function test(Request $request): RedirectResponse
    {
        $c = WooCommerceCredentials::current();
        if (! WooCommerceCredentials::configured()) {
            return back()->with('error', __('WooCommerce is not configured yet.'));
        }

        $base = rtrim((string) $c['url'], '/').'/wp-json';
        $result = ['at' => now()->toIso8601String(), 'source' => $c['source']];

        try {
            $api = Http::withBasicAuth($c['consumer_key'], $c['consumer_secret'])->timeout(20)->acceptJson()
                ->get($base.'/wc/v3/products', ['per_page' => 1]);
            $result['api_ok'] = $api->successful();
            $result['api_message'] = $api->successful() ? null : trim(strip_tags((string) ($api->json('message') ?? 'HTTP '.$api->status())));

            if (! empty($c['wp_username']) && ! empty($c['wp_app_password'])) {
                $wp = Http::withBasicAuth($c['wp_username'], $c['wp_app_password'])->timeout(20)->acceptJson()
                    ->get($base.'/wp/v2/users/me', ['context' => 'edit']);
                $result['wp_ok'] = $wp->successful();
                $result['wp_message'] = $wp->successful() ? null : trim(strip_tags((string) ($wp->json('message') ?? 'HTTP '.$wp->status())));
            } else {
                $result['wp_ok'] = null;
                $result['wp_message'] = null;
            }
        } catch (\Throwable $e) {
            Log::info('WooCommerce connection test failed', ['error' => $e->getMessage()]);
            $result = array_merge($result, ['api_ok' => false, 'api_message' => $e->getMessage(), 'wp_ok' => null, 'wp_message' => null]);
        }

        if ($app = WooCommerceCredentials::app()) {
            $app->meta = array_merge($app->meta ?? [], ['last_test' => $result]);
            $app->save();
        }

        return $result['api_ok'] && $result['wp_ok'] !== false
            ? back()->with('success', __('WooCommerce connection works.'))
            : back()->with('error', __('WooCommerce connection test failed: :message', ['message' => $result['api_message'] ?? $result['wp_message']]));
    }
}
