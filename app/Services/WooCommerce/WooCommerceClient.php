<?php

namespace App\Services\WooCommerce;

use App\Models\SalesPlatformShop;
use App\Models\WooCommerceSite;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Thin wrapper around WooCommerce's REST API v3 (plain HTTPS + JSON, HTTP
 * Basic Auth with a Consumer Key/Secret pair) — no request signing, no OAuth
 * refresh, unlike LazadaClient/ShopeeClient. Credentials come from
 * WooCommerceCredentials: forShop() calls the site that shop points at (there can be
 * several WooCommerce sites); `new WooCommerceClient` with no credentials calls the
 * primary site, for the global masters (category / brand / attribute sync).
 *
 * Two separate credential pairs, not one — see uploadMedia()'s docblock for
 * why a second (WordPress Application Password, not the WooCommerce key) is
 * needed just for image uploads.
 */
class WooCommerceClient
{
    private string $siteUrl;

    private string $baseUrl;

    private string $consumerKey;

    private string $consumerSecret;

    private ?string $wpUsername;

    private ?string $wpAppPassword;

    /** @param  array<string, mixed>|null  $config  WooCommerceCredentials::forSite()/forShop(); null = the primary site */
    public function __construct(?array $config = null)
    {
        $config ??= WooCommerceCredentials::current();

        if (empty($config['url']) || empty($config['consumer_key']) || empty($config['consumer_secret'])) {
            throw new RuntimeException('WooCommerce is not configured — set the store URL and API key on the WooCommerce Connection page (or WOOCOMMERCE_URL/WOOCOMMERCE_CONSUMER_KEY/WOOCOMMERCE_CONSUMER_SECRET).');
        }

        $this->siteUrl = rtrim($config['url'], '/');
        $this->baseUrl = $this->siteUrl.'/wp-json/wc/v3';
        $this->consumerKey = $config['consumer_key'];
        $this->consumerSecret = $config['consumer_secret'];
        // Not required to construct the client — only uploadMedia() needs
        // these, and throws its own clear error if they're missing when
        // actually called, so every other method still works without them.
        $this->wpUsername = $config['wp_username'] ?: null;
        $this->wpAppPassword = $config['wp_app_password'] ?: null;
    }

    /**
     * GET /products?sku={sku} — WooCommerce's `sku` filter is an exact
     * match, so this is the equivalent of LazadaClient::findProductBySku()/
     * ShopeeClient's item-by-SellerSku lookup: how push()/deactivate()/
     * checkLiveStatus() decide whether a listing already exists, without
     * tracking our own platform_item_id lookup table.
     */
    public function findProductBySku(string $sku): ?array
    {
        $products = $this->request('GET', '/products', ['sku' => $sku]);

        return $products[0] ?? null;
    }

    public function getProduct(int $id): ?array
    {
        try {
            return $this->request('GET', "/products/{$id}");
        } catch (RuntimeException) {
            return null;
        }
    }

    /** A client for the WooCommerce site this shop points at — throws when it has none. */
    public static function forShop(SalesPlatformShop $shop): self
    {
        return new self(WooCommerceCredentials::forShop($shop));
    }

    public static function forSite(WooCommerceSite $site): self
    {
        return new self(WooCommerceCredentials::forSite($site));
    }

    /**
     * A GET with its auth for exporting to Postman (MarketplaceListingPostmanExport). WooCommerce
     * has no request signing: the Authorization header carries the store's consumer key/secret.
     *
     * @return array{method: string, url: string, headers: array<string, string>}
     */
    public function presignedGet(string $path, array $params = []): array
    {
        return [
            'method' => 'GET',
            'url' => $this->baseUrl.$path.($params ? '?'.http_build_query($params) : ''),
            'headers' => ['Authorization' => 'Basic '.base64_encode($this->consumerKey.':'.$this->consumerSecret)],
        ];
    }

    /**
     * GET /products/{id} — like getProduct() but throws on any API error
     * (404, 401, transient 500) instead of returning null, so a caller can
     * tell "gone" from "couldn't ask". READ-ONLY. Used by the listing detail
     * fetcher (WooCommerceListingDetailFetcher). Confirmed live 2026-11-09.
     */
    public function getProductOrFail(int $id): array
    {
        return $this->request('GET', "/products/{$id}");
    }

    /**
     * GET /settings/products/{id} — one store setting of the "products"
     * group, e.g. woocommerce_weight_unit / woocommerce_dimension_unit
     * (`value` = 'kg'|'g'|'lbs'|'oz' / 'm'|'cm'|'mm'|'in'|'yd'). READ-ONLY.
     * Confirmed live 2026-11-09: the REST key can read these (HTTP 200).
     */
    public function getProductSetting(string $id): array
    {
        return $this->request('GET', "/settings/products/{$id}");
    }

    /**
     * GET /products — one page of every product regardless of status
     * (`status=any`). READ-ONLY. Pagination is the caller's job (loop until a
     * page comes back shorter than $perPage) — used by the Product Matching
     * listing fetcher (WooCommerceListingFetcher).
     *
     * Confirmed live 2026-11-06: the store intermittently answers a heavy
     * page (per_page=100 + orderby=id) with a WordPress HTML 500 page, while
     * per_page=50 with the default ordering is reliable — keep pages small.
     */
    public function listProducts(int $page = 1, int $perPage = 50): array
    {
        return $this->request('GET', '/products', ['page' => $page, 'per_page' => $perPage, 'status' => 'any']);
    }

    /**
     * GET /products with WooCommerce's own filters (status, type, category, stock_status, search,
     * sku) — one page plus the totals WooCommerce sends in its X-WP-Total / X-WP-TotalPages headers.
     * READ-ONLY. Used by the product export (WooCommerceProductCsvExporter).
     *
     * @param  array<string, scalar>  $filters
     * @return array{items: list<array<string, mixed>>, total: int, total_pages: int}
     */
    public function searchProducts(array $filters, int $page = 1, int $perPage = 50): array
    {
        $path = '/products';
        $response = $this->send('GET', $path, ['status' => 'any', ...$filters, 'page' => $page, 'per_page' => $perPage]);
        $items = $this->handleResponse($response, 'GET', $path);

        return [
            'items' => $items,
            'total' => (int) $response->header('X-WP-Total'),
            'total_pages' => max(1, (int) $response->header('X-WP-TotalPages')),
        ];
    }

    /** GET /products/shipping_classes — one page. READ-ONLY. */
    public function getShippingClasses(int $page = 1, int $perPage = 100): array
    {
        return $this->request('GET', '/products/shipping_classes', ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * GET /products/{id}/variations — one page of a variable product's
     * variations. READ-ONLY.
     */
    public function listVariations(int $productId, int $page = 1, int $perPage = 100): array
    {
        return $this->request('GET', "/products/{$productId}/variations", ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * FIRES A REAL, LIVE WRITE TO WOOCOMMERCE — creates an actual listing on
     * the store, visible to real customers if $payload['status'] is
     * 'publish'. Never call this without the user's explicit, specific
     * go-ahead on a real product.
     */
    public function createProduct(array $payload): array
    {
        return $this->request('POST', '/products', $payload);
    }

    /**
     * FIRES A REAL, LIVE WRITE TO WOOCOMMERCE — edits an actual existing
     * listing (including deactivate()'s status:'draft' write). Same
     * explicit-go-ahead rule as createProduct().
     */
    public function updateProduct(int $id, array $payload): array
    {
        return $this->request('PUT', "/products/{$id}", $payload);
    }

    /**
     * GET /products/categories — one page (WooCommerce's default/max
     * per_page is 100). Pagination across pages is the caller's
     * responsibility (see CategoryController::syncWoocommerceCategories()),
     * same split LazadaClient/ShopeeClient keep between "one page" and their
     * sync services' pagination loop.
     */
    public function getCategories(int $page = 1, int $perPage = 100): array
    {
        return $this->request('GET', '/products/categories', ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * GET /products/brands — WooCommerce's native Product Brands taxonomy
     * (confirmed live, 2026-08-21: the real store has 4 brands returned in
     * this exact shape — {id, name, slug, parent, description, image,
     * count, ...}, identical to /products/categories). Same one-page-per-
     * call split as getCategories(); pagination loop is the caller's job.
     */
    public function getBrands(int $page = 1, int $perPage = 100): array
    {
        return $this->request('GET', '/products/brands', ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * GET /products/attributes — WooCommerce's global Product Attributes
     * taxonomy list (confirmed live, 2026-08-21: the real store has 12 —
     * brand, color, condition, cord/cordless, diameter, fitting-position,
     * litters, material, operating-voltage, product-feature, size,
     * tires-type — each {id, name, slug, type, order_by, has_archives}).
     * Same one-page-per-call split as getCategories()/getBrands(); the
     * caller pages through it (see
     * WooCommerceAttributeMappingController::syncWoocommerceAttributes()).
     * Deliberately doesn't also fetch each attribute's terms
     * (/products/attributes/{id}/terms) — a product push only needs to
     * send {id, options: [value]} for a global attribute, and WooCommerce
     * matches or creates the term itself.
     */
    public function getAttributes(int $page = 1, int $perPage = 100): array
    {
        return $this->request('GET', '/products/attributes', ['page' => $page, 'per_page' => $perPage]);
    }

    /**
     * POST /wp-json/wp/v2/media — uploads image bytes to WordPress's own
     * Media Library, returning the created attachment (notably `id` and
     * `source_url`). Needed because sending a product's images[].src as a
     * plain URL makes WordPress try to sideload it itself, which rejects our
     * storage URLs outright — confirmed live, 2026-08-20:
     * "getting remote image ... no usable URL provided", WordPress's own
     * SSRF protection against private/internal IP addresses (not a real
     * network-reachability problem — everything else about this connection
     * works). Uploading the bytes ourselves sidesteps that check entirely.
     *
     * Uses wp_username/wp_app_password (a WordPress core Application
     * Password), NOT the WooCommerce consumer_key/consumer_secret — also
     * confirmed live, 2026-08-20: the WooCommerce key gets a 401
     * rest_cannot_create against this endpoint, since WooCommerce's REST
     * Basic Auth is scoped to its own wc/v3 namespace only.
     *
     * Reads local files directly off the public disk rather than through a
     * self-HTTP GET, same deadlock-avoidance reasoning as
     * LazadaClient::uploadImage()/ShopeeClient::uploadImage().
     */
    public function uploadMedia(string $imageUrl): array
    {
        if (!$this->wpUsername || !$this->wpAppPassword) {
            throw new RuntimeException('WordPress media upload is not configured — set the WordPress username / Application Password on the WooCommerce Connection page (or WOOCOMMERCE_WP_USERNAME/WOOCOMMERCE_WP_APP_PASSWORD) — not the WooCommerce API key.');
        }

        $localPath = $this->resolveLocalPublicStoragePath($imageUrl);
        if ($localPath !== null) {
            $bytes = Storage::disk('public')->get($localPath);
            $mimeType = Storage::disk('public')->mimeType($localPath) ?: 'application/octet-stream';
        } else {
            $remote = Http::timeout(30)->retry(2, 200)->get($imageUrl);
            $bytes = $remote->body();
            $mimeType = $remote->header('Content-Type') ?: 'application/octet-stream';
        }

        if (!$bytes) {
            throw new RuntimeException("Could not read image to upload to WooCommerce: {$imageUrl}");
        }

        $filename = basename((string) parse_url($imageUrl, PHP_URL_PATH)) ?: 'image.jpg';

        $response = Http::withBasicAuth($this->wpUsername, $this->wpAppPassword)
            ->timeout(30)
            ->withBody($bytes, $mimeType)
            ->withHeaders(['Content-Disposition' => "attachment; filename=\"{$filename}\""])
            ->post($this->siteUrl.'/wp-json/wp/v2/media');

        return $this->handleResponse($response, 'POST', '/wp/v2/media');
    }

    /**
     * Reverses Storage::disk('public')->url($path) — identical to
     * LazadaClient's/ShopeeClient's version of this helper.
     */
    private function resolveLocalPublicStoragePath(string $imageUrl): ?string
    {
        $prefix = rtrim(Storage::disk('public')->url(''), '/').'/';

        if (!str_starts_with($imageUrl, $prefix)) {
            return null;
        }

        $path = substr($imageUrl, strlen($prefix));

        return Storage::disk('public')->exists($path) ? $path : null;
    }

    private function request(string $method, string $path, array $params = []): array
    {
        // timeout() bounds how long a hung/slow WooCommerce response can
        // hold a request thread open; retry() only fires on connection-level
        // failures (timeout, DNS, refused) — handleResponse() below throws
        // on WooCommerce's own error responses without retrying them, same
        // "never blindly resend a real API error" reasoning as ShopeeClient.
        //
        // throw: false is required — retry()'s own default ($throw: true)
        // throws Illuminate\Http\Client\RequestException itself once retries
        // are exhausted on any failed (non-2xx) response, with a truncated
        // message and before handleResponse() below ever runs. Unlike
        // Lazada/Shopee (whose APIs return HTTP 200 with an error code in the
        // body even for business-logic failures, so this never came up for
        // ShopeeClient), WooCommerce's REST API uses real 4xx/5xx status
        // codes for errors — confirmed live, 2026-08-20: a 400 with a real
        // JSON error body (woocommerce_product_image_upload_error) surfaced
        // as this truncated RequestException instead of handleResponse()'s
        // full, readable RuntimeException until this was set explicitly.
        return $this->handleResponse($this->send($method, $path, $params), $method, $path);
    }

    private function send(string $method, string $path, array $params = []): Response
    {
        $http = Http::withBasicAuth($this->consumerKey, $this->consumerSecret)->timeout(30)->retry(2, 200, throw: false);

        return match ($method) {
            'GET' => $http->get($this->baseUrl.$path, $params),
            'POST' => $http->post($this->baseUrl.$path, $params),
            'PUT' => $http->put($this->baseUrl.$path, $params),
            default => throw new RuntimeException("Unsupported HTTP method: {$method}"),
        };
    }

    private function handleResponse(Response $response, string $method, string $path): array
    {
        $data = $response->json();

        if ($data === null) {
            throw new RuntimeException("WooCommerce API returned a non-JSON response (HTTP {$response->status()}) for {$method} {$path}: ".$response->body());
        }

        if ($response->failed()) {
            Log::error('WooCommerce API error', [
                'method' => $method,
                'path' => $path,
                'status' => $response->status(),
                'response' => $data,
            ]);

            throw new WooCommerceApiException(
                "WooCommerce API error [{$response->status()}] for {$method} {$path}: ".($data['message'] ?? 'unknown error'),
                apiErrorCode: $data['code'] ?? null,
                errorData: $data['data'] ?? [],
            );
        }

        return $data;
    }
}
