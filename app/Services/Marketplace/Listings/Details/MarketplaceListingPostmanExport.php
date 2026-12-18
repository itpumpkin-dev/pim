<?php

namespace App\Services\Marketplace\Listings\Details;

use App\Models\MarketplaceListing;
use App\Models\SalesPlatformShop;
use App\Services\Lazada\LazadaClient;
use App\Services\Shopee\ShopeeClient;
use App\Services\TikTok\TikTokClient;
use App\Services\WooCommerce\WooCommerceClient;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * A Postman (v2.1) collection holding the same read-only API calls the listing detail fetchers
 * make for one listing, ready to send: the clients sign each request here, so the file carries
 * the shop's access token and a finished signature but never the app secret / partner key.
 * Shopee, Lazada and TikTok only accept a signature for a few minutes after its timestamp, so the
 * collection is meant to be downloaded and sent straight away. WooCommerce has no signing: its
 * requests carry the store's consumer key/secret in the Authorization header.
 *
 * Sends nothing to the platform itself. Built for the Raw JSON dialog's admin-only download
 * (ProductMatchingDetailController::postman).
 */
class MarketplaceListingPostmanExport
{
    /** How long the platforms are documented to accept a signed timestamp; shown in the collection. */
    public const SIGNATURE_MINUTES = 5;

    public function build(MarketplaceListing $listing): array
    {
        $itemId = (string) $listing->item_id;
        if (! ctype_digit($itemId)) {
            throw new InvalidArgumentException("Invalid item id '{$itemId}'.");
        }
        $shop = $listing->shop;

        $requests = match ($listing->platform) {
            'shopee' => $this->shopee($shop, $itemId),
            'lazada' => $this->lazada($shop, $itemId),
            'tiktok' => $this->tiktok($shop, $itemId),
            'woocommerce' => $this->woocommerce($shop, $itemId),
            default => throw new InvalidArgumentException("Platform '{$listing->platform}' is not supported."),
        };

        $generated = now();
        $note = $listing->platform === 'woocommerce'
            ? 'WooCommerce ไม่มีการเซ็น request: header Authorization มี consumer key/secret ของร้าน — เก็บไฟล์นี้เป็นความลับ'
            : 'ลายเซ็น (sign) ผูกกับเวลาที่สร้าง ส่งได้ภายในประมาณ '.self::SIGNATURE_MINUTES.' นาที หลังจากนั้นให้ดาวน์โหลดใหม่ ไฟล์มี access token ของร้าน — เก็บเป็นความลับ';

        return [
            'info' => [
                '_postman_id' => (string) Str::uuid(),
                'name' => "{$shop->name} · {$listing->platform} item {$itemId}",
                'description' => "สร้างจาก PIM เมื่อ {$generated->toIso8601String()}\n{$note}",
                'schema' => 'https://schema.getpostman.com/json/collection/v2.1.0/collection.json',
            ],
            'item' => array_map(fn (array $r) => $this->item($r), $requests),
        ];
    }

    /** @return list<array{name: string, method: string, url: string, headers: array<string, string>}> */
    private function shopee(SalesPlatformShop $shop, string $itemId): array
    {
        $client = new ShopeeClient($shop->shopeeCredentials() ?? throw new RuntimeException("Shop '{$shop->name}' has no linked Shopee account."));

        return [
            ['name' => ShopeeListingDetailFetcher::BASE_INFO, ...$client->presignedGet('/api/v2/product/get_item_base_info', ['item_id_list' => $itemId])],
            ['name' => ShopeeListingDetailFetcher::MODEL_LIST, ...$client->presignedGet('/api/v2/product/get_model_list', ['item_id' => $itemId])],
        ];
    }

    private function lazada(SalesPlatformShop $shop, string $itemId): array
    {
        $client = new LazadaClient($shop->lazadaCredentials() ?? throw new RuntimeException("Shop '{$shop->name}' has no linked Lazada account."));

        return [['name' => LazadaListingDetailFetcher::ENDPOINT, ...$client->presignedGet('/product/item/get', ['item_id' => $itemId])]];
    }

    private function tiktok(SalesPlatformShop $shop, string $itemId): array
    {
        $client = new TikTokClient($shop->tiktokCredentials() ?? throw new RuntimeException("Shop '{$shop->name}' has no linked TikTok account."));

        return [['name' => TikTokListingDetailFetcher::ENDPOINT, ...$client->presignedGet("/product/202309/products/{$itemId}")]];
    }

    private function woocommerce(SalesPlatformShop $shop, string $itemId): array
    {
        $client = WooCommerceClient::forShop($shop);

        return [
            ['name' => WooCommerceListingDetailFetcher::PRODUCT, ...$client->presignedGet("/products/{$itemId}")],
            ['name' => WooCommerceListingDetailFetcher::VARIATIONS, ...$client->presignedGet("/products/{$itemId}/variations", ['page' => 1, 'per_page' => 100])],
        ];
    }

    /** One Postman request item; the URL is given both raw and split so Postman shows the params. */
    private function item(array $r): array
    {
        $parts = parse_url($r['url']);
        parse_str($parts['query'] ?? '', $query);

        return [
            'name' => $r['name'],
            'request' => [
                'method' => $r['method'],
                'header' => array_map(fn (string $k, string $v) => ['key' => $k, 'value' => $v, 'type' => 'text'], array_keys($r['headers']), $r['headers']),
                'url' => [
                    'raw' => $r['url'],
                    'protocol' => $parts['scheme'] ?? 'https',
                    'host' => explode('.', $parts['host'] ?? ''),
                    ...(isset($parts['port']) ? ['port' => (string) $parts['port']] : []),
                    'path' => array_values(array_filter(explode('/', $parts['path'] ?? ''), fn ($s) => $s !== '')),
                    'query' => array_map(fn ($k, $v) => ['key' => (string) $k, 'value' => (string) $v], array_keys($query), $query),
                ],
            ],
        ];
    }
}
