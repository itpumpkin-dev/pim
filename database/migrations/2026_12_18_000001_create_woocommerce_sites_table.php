<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Several WooCommerce sites instead of one: each woocommerce_sites row holds a site's URL, REST API
 * key and WordPress media login, and each WooCommerce shop points at its site
 * (sales_platform_shops.woocommerce_site_id). One site is the primary: the global WooCommerce masters
 * (category / brand / attribute mappings, TranslatePress) still belong to it.
 *
 * Existing settings move over: the WooCommerce Connection row (marketplace_apps, platform=woocommerce)
 * and the .env values, one site per distinct host. Shops are linked only when it is clear which site
 * is theirs (a single site, or the site's host appears in the shop's name / code); the rest stay
 * unlinked, and an unlinked shop calls no site at all. The marketplace_apps row is kept for rollback.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('woocommerce_sites', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('url', 255)->unique();
            $table->text('consumer_key')->nullable();        // encrypted
            $table->text('consumer_secret')->nullable();     // encrypted
            $table->string('wp_username', 100)->nullable();
            $table->text('wp_app_password')->nullable();     // encrypted
            $table->boolean('is_primary')->default(false);
            $table->string('key_permissions', 20)->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->string('connected_nonce', 64)->nullable();
            $table->json('last_test')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('sales_platform_shops', function (Blueprint $table) {
            $table->foreignId('woocommerce_site_id')->nullable()->after('marketplace_shop_id')->constrained('woocommerce_sites')->nullOnDelete();
        });

        $this->moveExistingSettings();
    }

    public function down(): void
    {
        Schema::table('sales_platform_shops', function (Blueprint $table) {
            $table->dropConstrainedForeignId('woocommerce_site_id');
        });
        Schema::dropIfExists('woocommerce_sites');
    }

    private function moveExistingSettings(): void
    {
        $candidates = [];

        $app = DB::table('marketplace_apps')->where(['platform' => 'woocommerce', 'environment' => 'live'])->first();
        if ($app) {
            $meta = json_decode((string) $app->meta, true) ?: [];
            $secret = $this->decrypt($app->partner_key);
            if (! empty($meta['url']) && $app->partner_id !== '' && $secret) {
                $candidates[] = [
                    'url' => $meta['url'],
                    'consumer_key' => $app->partner_id,
                    'consumer_secret' => $secret,
                    'wp_username' => ($meta['wp_username'] ?? '') ?: null,
                    'wp_app_password' => ! empty($meta['wp_app_password']) ? $this->decrypt($meta['wp_app_password']) : null,
                    'key_permissions' => $meta['key_permissions'] ?? null,
                    'connected_at' => $meta['connected_at'] ?? null,
                    'last_test' => isset($meta['last_test']) ? json_encode($meta['last_test']) : null,
                ];
            }
        }

        $env = (array) config('services.woocommerce');
        if (! empty($env['url']) && ! empty($env['consumer_key']) && ! empty($env['consumer_secret'])) {
            $candidates[] = [
                'url' => $env['url'],
                'consumer_key' => $env['consumer_key'],
                'consumer_secret' => $env['consumer_secret'],
                'wp_username' => ($env['wp_username'] ?? '') ?: null,
                'wp_app_password' => ($env['wp_app_password'] ?? '') ?: null,
                'key_permissions' => null,
                'connected_at' => null,
                'last_test' => null,
            ];
        }

        // one site per host; the media login of a later source fills a gap on the same host only
        $sites = [];
        foreach ($candidates as $c) {
            $url = rtrim(trim($c['url']), '/');
            $host = $this->host($url);
            if ($host === '') {
                continue;
            }
            if (isset($sites[$host])) {
                if (empty($sites[$host]['wp_username']) && ! empty($c['wp_username']) && ! empty($c['wp_app_password'])) {
                    $sites[$host]['wp_username'] = $c['wp_username'];
                    $sites[$host]['wp_app_password'] = $c['wp_app_password'];
                }

                continue;
            }
            $sites[$host] = ['url' => $url] + $c;
        }
        if ($sites === []) {
            return;
        }

        $platformId = DB::table('sales_platforms')->where('code', 'woocommerce')->value('id');
        $shops = $platformId ? DB::table('sales_platform_shops')->where('sales_platform_id', $platformId)->get(['id', 'name', 'code']) : collect();
        $shopHost = fn ($shop) => collect(array_keys($sites))->first(fn ($host) => $this->mentions($shop, $host));

        // primary: the site a shop names, else the Connection page's site (the first candidate)
        $primaryHost = $shops->map($shopHost)->filter()->first() ?? array_key_first($sites);

        $ids = [];
        foreach ($sites as $host => $s) {
            $ids[$host] = DB::table('woocommerce_sites')->insertGetId([
                'name' => $host,
                'url' => $s['url'],
                'consumer_key' => Crypt::encryptString($s['consumer_key']),
                'consumer_secret' => Crypt::encryptString($s['consumer_secret']),
                'wp_username' => $s['wp_username'],
                'wp_app_password' => $s['wp_app_password'] ? Crypt::encryptString($s['wp_app_password']) : null,
                'is_primary' => $host === $primaryHost,
                'key_permissions' => $s['key_permissions'],
                'connected_at' => $s['connected_at'] ? date('Y-m-d H:i:s', strtotime($s['connected_at'])) : null,
                'last_test' => $s['last_test'],
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        foreach ($shops as $shop) {
            $host = count($ids) === 1 ? array_key_first($ids) : $shopHost($shop);
            if ($host !== null) {
                DB::table('sales_platform_shops')->where('id', $shop->id)->update(['woocommerce_site_id' => $ids[$host]]);
            }
        }
    }

    private function decrypt(?string $value): ?string
    {
        if (! $value) {
            return null;
        }
        try {
            return Crypt::decryptString($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function host(string $url): string
    {
        return preg_replace('/^www\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    private function mentions(object $shop, string $host): bool
    {
        return str_contains(strtolower($shop->name.' '.$shop->code), $host);
    }
};
