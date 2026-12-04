<?php

namespace App\Services\WooCommerce;

use App\Models\MarketplaceApp;
use Illuminate\Support\Facades\Crypt;

/**
 * Where WooCommerceClient gets its credentials: the WooCommerce Connection
 * page (marketplace_apps row platform=woocommerce) first, else
 * config('services.woocommerce') (.env) as before.
 *
 * Row layout: partner_id = consumer key (ck_…), partner_key = consumer secret
 * (encrypted cast), meta.url, meta.wp_username, meta.wp_app_password
 * (Crypt::encryptString — meta is plain json).
 */
class WooCommerceCredentials
{
    public const PLATFORM = 'woocommerce';

    public const ENVIRONMENT = 'live';

    public static function app(): ?MarketplaceApp
    {
        return MarketplaceApp::where(['platform' => self::PLATFORM, 'environment' => self::ENVIRONMENT])->first();
    }

    /**
     * @return array{url: ?string, consumer_key: ?string, consumer_secret: ?string, wp_username: ?string, wp_app_password: ?string, source: 'database'|'env'}
     */
    public static function current(): array
    {
        $env = (array) config('services.woocommerce');
        $app = self::app();

        if ($app && ! empty($app->meta['url']) && $app->partner_id !== '' && (string) $app->partner_key !== '') {
            return [
                'url' => $app->meta['url'],
                'consumer_key' => $app->partner_id,
                'consumer_secret' => $app->partner_key,
                // the media upload login falls back to .env until set on the page
                'wp_username' => ($app->meta['wp_username'] ?? '') ?: ($env['wp_username'] ?? null),
                'wp_app_password' => self::wpAppPassword($app) ?: ($env['wp_app_password'] ?? null),
                'source' => 'database',
            ];
        }

        return [
            'url' => $env['url'] ?? null,
            'consumer_key' => $env['consumer_key'] ?? null,
            'consumer_secret' => $env['consumer_secret'] ?? null,
            'wp_username' => $env['wp_username'] ?? null,
            'wp_app_password' => $env['wp_app_password'] ?? null,
            'source' => 'env',
        ];
    }

    public static function configured(): bool
    {
        $c = self::current();

        return ! empty($c['url']) && ! empty($c['consumer_key']) && ! empty($c['consumer_secret']);
    }

    public static function wpAppPassword(MarketplaceApp $app): ?string
    {
        $stored = $app->meta['wp_app_password'] ?? null;

        return $stored ? Crypt::decryptString($stored) : null;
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
