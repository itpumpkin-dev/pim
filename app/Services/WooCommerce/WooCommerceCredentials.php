<?php

namespace App\Services\WooCommerce;

use App\Models\SalesPlatformShop;
use App\Models\WooCommerceSite;
use RuntimeException;

/**
 * Where WooCommerceClient gets its credentials. There can be several WooCommerce sites
 * (woocommerce_sites, WooCommerce Connection page):
 *
 *  - forShop(): the site the shop points at (sales_platform_shops.woocommerce_site_id). A shop with
 *    no site calls nothing — never another shop's site.
 *  - current(): the primary site, for the global masters (category / brand / attribute sync). Only
 *    while no site exists at all does it fall back to config('services.woocommerce') (.env).
 */
class WooCommerceCredentials
{
    public const PLATFORM = 'woocommerce';

    /**
     * @return array{url: ?string, consumer_key: ?string, consumer_secret: ?string, wp_username: ?string, wp_app_password: ?string, source: 'database'|'env', site_id: ?int}
     */
    public static function current(): array
    {
        $site = WooCommerceSite::primary();
        if ($site) {
            return self::forSite($site);
        }

        $env = (array) config('services.woocommerce');

        return [
            'url' => $env['url'] ?? null,
            'consumer_key' => $env['consumer_key'] ?? null,
            'consumer_secret' => $env['consumer_secret'] ?? null,
            'wp_username' => $env['wp_username'] ?? null,
            'wp_app_password' => $env['wp_app_password'] ?? null,
            'source' => 'env',
            'site_id' => null,
        ];
    }

    /** @return array{url: ?string, consumer_key: ?string, consumer_secret: ?string, wp_username: ?string, wp_app_password: ?string, source: 'database', site_id: int} */
    public static function forSite(WooCommerceSite $site): array
    {
        return [
            'url' => $site->url,
            'consumer_key' => $site->consumer_key,
            'consumer_secret' => $site->consumer_secret,
            'wp_username' => $site->wp_username ?: null,
            'wp_app_password' => $site->wp_app_password ?: null,
            'source' => 'database',
            'site_id' => $site->id,
        ];
    }

    public static function forShop(SalesPlatformShop $shop): array
    {
        $site = $shop->woocommerceSite;
        if (! $site) {
            throw new RuntimeException("Shop '{$shop->name}' has no WooCommerce site — choose one on the WooCommerce Connection page.");
        }

        return self::forSite($site);
    }

    public static function configured(): bool
    {
        $c = self::current();

        return ! empty($c['url']) && ! empty($c['consumer_key']) && ! empty($c['consumer_secret']);
    }

    /** "ck_…a1b2" — enough to recognise a key, useless to anyone else. */
    public static function mask(?string $key): ?string
    {
        if (! $key) {
            return null;
        }

        return strlen($key) <= 8 ? '••••' : substr($key, 0, 3).'…'.substr($key, -4);
    }
}
