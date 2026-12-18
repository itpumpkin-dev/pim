<?php

namespace App\Http\Controllers\Catalog;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\MarketplaceListing;
use App\Models\SalesPlatform;
use App\Models\SalesPlatformShop;
use App\Models\WooCommerceAttributeMapping;
use App\Models\WooCommerceSite;
use App\Services\WooCommerce\WooCommerceCredentials;
use App\Services\WooCommerce\WooCommerceSiteMappings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * "WooCommerce Connection" page — the WooCommerce sites (woocommerce_sites): each one's URL, REST API
 * key and WordPress Application Password (media uploads), and which site every WooCommerce shop of
 * PIM calls. WooCommerce keys don't expire, so there is nothing to refresh — instead, per site:
 *
 *  - store / update: enter or change it by hand (blank key + secret = keep the stored ones).
 *  - connect: WooCommerce's own key generation (/wc-auth/v1/authorize) — the admin approves on the
 *    store, WooCommerce POSTs a new read_write key to callback() (api route: server to server, no
 *    session), and sends the browser back to returned(). user_id carries a one-time nonce (cache,
 *    30 min) naming the site, which callback() checks.
 *  - test: one authenticated wc/v3 call (+ wp/v2/users/me for the media login).
 *  - makePrimary: the default site of the WooCommerce pages and TranslatePress; its category /
 *    brand mappings sit in the older single-site columns (WooCommerceSiteMappings::swapPrimary).
 *  - linkShop: which site a WooCommerce shop calls.
 */
class WooCommerceConnectionController extends Controller
{
    private const NONCE_PREFIX = 'woocommerce_auth:';

    public function index(Request $request): Response
    {
        $sites = WooCommerceSite::withCount('shops')->orderByDesc('is_primary')->orderBy('name')->get();
        $primaryId = WooCommerceSite::primary()?->id;

        return Inertia::render('catalog/marketplace-connections/woocommerce', [
            'sites' => $sites->map(fn (WooCommerceSite $site) => [
                'id' => $site->id,
                'name' => $site->name,
                'url' => $site->url,
                'is_primary' => $site->id === $primaryId,
                'consumer_key_masked' => WooCommerceCredentials::mask($site->consumer_key),
                'has_secret' => (string) $site->consumer_secret !== '',
                'wp_username' => $site->wp_username ?? '',
                'has_wp_app_password' => (string) $site->wp_app_password !== '',
                'key_permissions' => $site->key_permissions,
                'connected_at' => $site->connected_at?->toIso8601String(),
                'last_test' => $site->last_test,
                'shops_count' => $site->shops_count,
            ])->values(),
            'shops' => $this->shops($request),
            // .env still answers for the masters until a site is added
            'envFallback' => $sites->isEmpty() && WooCommerceCredentials::configured() ? WooCommerceCredentials::current()['url'] : null,
            'callbackUrl' => route('api.woocommerce.authCallback'),
            'canManage' => (bool) $request->user()?->hasPermission('marketplace_connections', 'manage_marketplace_connections'),
        ]);
    }

    /** WooCommerce shops of PIM the user may see: their site and how many listings each has synced. */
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
            'woocommerce_site_id' => $shop->woocommerce_site_id,
            'listings_total' => (int) ($stats[$shop->id]->total ?? 0),
            'listings_active' => (int) ($stats[$shop->id]->active ?? 0),
            'last_synced_at' => isset($stats[$shop->id]) && $stats[$shop->id]->last_synced_at
                ? Carbon::parse($stats[$shop->id]->last_synced_at)->toIso8601String()
                : null,
        ])->all();
    }

    public function store(Request $request): RedirectResponse
    {
        $site = new WooCommerceSite;
        $this->fill($request, $site);
        // the first site is the primary one
        $site->is_primary = ! WooCommerceSite::where('is_primary', true)->exists();
        $site->save();
        $this->audit('created', $site, true, $request->filled('wp_app_password'));
        if (! $site->is_primary) {
            $this->copyContentMappings($site);
        }

        return back()->with('success', __('WooCommerce site added.'));
    }

    public function update(Request $request, WooCommerceSite $site): RedirectResponse
    {
        $keyChanged = $this->fill($request, $site);
        $site->save();
        $this->audit('updated', $site, $keyChanged, $request->filled('wp_app_password'));

        return back()->with('success', __('WooCommerce settings saved.'));
    }

    /** @return bool whether the key was changed */
    private function fill(Request $request, WooCommerceSite $site): bool
    {
        $request->merge(['url' => rtrim(trim((string) $request->input('url')), '/')]);
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'url' => ['required', 'url:http,https', 'max:255', Rule::unique('woocommerce_sites', 'url')->ignore($site->id)],
            // key + secret travel together; both blank = keep what is stored (a new site needs them)
            'consumer_key' => [$site->exists ? 'nullable' : 'required', 'string', 'regex:/^ck_[A-Za-z0-9]+$/', 'max:100', 'required_with:consumer_secret'],
            'consumer_secret' => [$site->exists ? 'nullable' : 'required', 'string', 'regex:/^cs_[A-Za-z0-9]+$/', 'max:100', 'required_with:consumer_key'],
            'wp_username' => ['nullable', 'string', 'max:100'],
            'wp_app_password' => ['nullable', 'string', 'max:100'],
        ]);

        $site->name = trim($validated['name']);
        $site->url = $validated['url'];
        $site->wp_username = trim((string) ($validated['wp_username'] ?? '')) ?: null;
        if (($validated['wp_app_password'] ?? '') !== '') {
            $site->wp_app_password = trim($validated['wp_app_password']);
        }
        $keyChanged = ($validated['consumer_key'] ?? '') !== '';
        if ($keyChanged) {
            $site->consumer_key = trim($validated['consumer_key']);
            $site->consumer_secret = trim($validated['consumer_secret']);
            $site->key_permissions = null;
            $site->connected_at = null;
        }
        $site->updated_by = $request->user()?->id;

        return $keyChanged;
    }

    public function destroy(Request $request, WooCommerceSite $site): RedirectResponse
    {
        if ($site->shops()->exists()) {
            return back()->with('error', __('Shops still use this WooCommerce site — move them to another site first.'));
        }
        // the primary site holds the older single-site mappings; removing it would drop them
        if ($site->id === WooCommerceSite::primary()?->id) {
            return back()->with('error', __('Make another WooCommerce site the primary one first.'));
        }
        $this->audit('deleted', $site, false, false);
        $site->delete();

        return back()->with('success', __('WooCommerce site removed.'));
    }

    /** The default site; its category / brand mappings move into the single-site columns. */
    public function makePrimary(Request $request, WooCommerceSite $site): RedirectResponse
    {
        $old = WooCommerceSite::primary();
        if ($old && $old->id !== $site->id) {
            // every site keeps its own mappings — they only move between the old columns and the per-site tables
            app(WooCommerceSiteMappings::class)->swapPrimary($old->id, $site->id);
        } else {
            $site->forceFill(['is_primary' => true])->save();
        }
        AuditLog::record('primary_set', $site, null, ['platform' => 'woocommerce', 'url' => $site->url]);

        return back()->with('success', __('Primary WooCommerce site changed.'));
    }

    /**
     * A new site starts with the primary site's content mappings (name, price, description, ... —
     * the PIM side is the same for every site). WooCommerce attribute mappings are left out: they
     * point at the primary site's own attributes; map them after syncing the new site's attributes.
     */
    private function copyContentMappings(WooCommerceSite $site): void
    {
        $primaryId = WooCommerceSite::primary()?->id;
        if (! $primaryId || $primaryId === $site->id) {
            return;
        }
        $now = now();
        $rows = WooCommerceAttributeMapping::forSite($primaryId)->where('target_field', '!=', 'wc_attribute')->get()
            ->map(fn (WooCommerceAttributeMapping $m) => [
                'woocommerce_site_id' => $site->id,
                'attribute_id' => $m->attribute_id,
                'target_field' => $m->target_field,
                'sort_order' => $m->sort_order,
                'created_by' => auth()->id(),
                'updated_by' => auth()->id(),
                'created_at' => $now,
                'updated_at' => $now,
            ])->all();
        if ($rows !== []) {
            DB::table('woocommerce_attribute_mappings')->insert($rows);
            WooCommerceAttributeMapping::bumpListVersion();
        }
    }

    /** Which WooCommerce site a shop calls (null = none: the shop calls nothing). */
    public function linkShop(Request $request, SalesPlatformShop $shop): RedirectResponse
    {
        abort_unless($shop->platform?->code === 'woocommerce', 404);
        abort_unless($request->user()->canAccessShop($shop), 403);
        $validated = $request->validate(['woocommerce_site_id' => ['nullable', 'integer', 'exists:woocommerce_sites,id']]);

        $old = $shop->woocommerce_site_id;
        $shop->woocommerce_site_id = $validated['woocommerce_site_id'] ?? null;
        $shop->save();
        AuditLog::record('woocommerce_site_linked', $shop, ['woocommerce_site_id' => $old], ['woocommerce_site_id' => $shop->woocommerce_site_id]);

        return back()->with('success', __('WooCommerce site of the shop saved.'));
    }

    /** Sends the browser to the store's WooCommerce key-generation page. */
    public function connect(Request $request, WooCommerceSite $site): RedirectResponse
    {
        $nonce = Str::random(40);
        Cache::put(self::NONCE_PREFIX.$nonce, ['site_id' => $site->id, 'user_id' => $request->user()?->id], now()->addMinutes(30));
        $request->session()->put('woocommerce_auth_nonce', $nonce);
        $request->session()->put('woocommerce_auth_site', $site->id);

        return redirect()->away($site->url.'/wc-auth/v1/authorize?'.http_build_query([
            'app_name' => config('app.name', 'PIM'),
            'scope' => 'read_write',
            'user_id' => $nonce,
            'return_url' => route('catalog.marketplaceConnections.woocommerce.returned'),
            'callback_url' => route('api.woocommerce.authCallback'),
        ]));
    }

    /**
     * WooCommerce POSTs the generated key here (JSON: key_id, user_id, consumer_key, consumer_secret,
     * key_permissions) before it redirects the browser. Server to server — no session or CSRF; the
     * one-time nonce in user_id is the authorisation, and names the site the key is for.
     */
    public function callback(Request $request): JsonResponse
    {
        $nonce = (string) $request->input('user_id', '');
        $pending = $nonce !== '' ? Cache::pull(self::NONCE_PREFIX.$nonce) : null;
        if (! $pending || empty($pending['site_id'])) {
            return response()->json(['message' => 'Unknown or expired request.'], 403);
        }

        $key = (string) $request->input('consumer_key', '');
        $secret = (string) $request->input('consumer_secret', '');
        if (! preg_match('/^ck_[A-Za-z0-9]+$/', $key) || ! preg_match('/^cs_[A-Za-z0-9]+$/', $secret)) {
            return response()->json(['message' => 'Missing consumer key / secret.'], 422);
        }

        $site = WooCommerceSite::find($pending['site_id']);
        if (! $site) {
            return response()->json(['message' => 'The WooCommerce site was removed.'], 410);
        }

        $site->forceFill([
            'consumer_key' => $key,
            'consumer_secret' => $secret,
            'key_permissions' => $request->input('key_permissions'),
            'connected_at' => now(),
            'connected_nonce' => hash('sha256', $nonce),
            'updated_by' => $pending['user_id'],
        ])->save();

        AuditLog::record('connected', $site, null, [
            'platform' => 'woocommerce',
            'url' => $site->url,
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
        $siteId = $request->session()->pull('woocommerce_auth_site');
        $site = $siteId ? WooCommerceSite::find($siteId) : null;

        if ($request->query('success') !== '1') {
            return $index->with('error', __('The WooCommerce key was not approved.'));
        }

        if ($site && $nonce !== '' && hash_equals((string) $site->connected_nonce, hash('sha256', $nonce))) {
            return $index->with('success', __('WooCommerce connected — a new API key was saved.'));
        }

        return $index->with('error', __('WooCommerce approved the key, but it did not reach this system. The store must be able to call the callback URL over HTTPS.'));
    }

    /** One authenticated wc/v3 call, plus the WordPress media login when set. */
    public function test(Request $request, WooCommerceSite $site): RedirectResponse
    {
        if (! $site->isConfigured()) {
            return back()->with('error', __('WooCommerce is not configured yet.'));
        }

        $base = rtrim($site->url, '/').'/wp-json';
        $result = ['at' => now()->toIso8601String(), 'source' => 'database'];

        try {
            $api = Http::withBasicAuth($site->consumer_key, $site->consumer_secret)->timeout(20)->acceptJson()
                ->get($base.'/wc/v3/products', ['per_page' => 1]);
            $result['api_ok'] = $api->successful();
            // WordPress puts HTML (<strong>Error:</strong> …) in its messages — shown as plain text
            $result['api_message'] = $api->successful() ? null : trim(strip_tags((string) ($api->json('message') ?? 'HTTP '.$api->status())));

            if ($site->wp_username && $site->wp_app_password) {
                $wp = Http::withBasicAuth($site->wp_username, $site->wp_app_password)->timeout(20)->acceptJson()
                    ->get($base.'/wp/v2/users/me', ['context' => 'edit']);
                $result['wp_ok'] = $wp->successful();
                $result['wp_message'] = $wp->successful() ? null : trim(strip_tags((string) ($wp->json('message') ?? 'HTTP '.$wp->status())));
            } else {
                $result['wp_ok'] = null;
                $result['wp_message'] = null;
            }
        } catch (\Throwable $e) {
            Log::info('WooCommerce connection test failed', ['site' => $site->id, 'error' => $e->getMessage()]);
            $result = array_merge($result, ['api_ok' => false, 'api_message' => $e->getMessage(), 'wp_ok' => null, 'wp_message' => null]);
        }

        $site->forceFill(['last_test' => $result])->save();

        return $result['api_ok'] && $result['wp_ok'] !== false
            ? back()->with('success', __('WooCommerce connection works.'))
            : back()->with('error', __('WooCommerce connection test failed: :message', ['message' => $result['api_message'] ?? $result['wp_message']]));
    }

    /** never the secrets themselves */
    private function audit(string $event, WooCommerceSite $site, bool $keyChanged, bool $wpPasswordChanged): void
    {
        AuditLog::record($event, $site, null, [
            'platform' => 'woocommerce',
            'name' => $site->name,
            'url' => $site->url,
            'consumer_key' => WooCommerceCredentials::mask($site->consumer_key),
            'key_changed' => $keyChanged,
            'wp_app_password_changed' => $wpPasswordChanged,
        ]);
    }
}
