<?php

namespace App\Models;

use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One WooCommerce site (store): its URL, REST API key and the WordPress Application Password used
 * for media uploads. WooCommerce shops of PIM point at their site (SalesPlatformShop::woocommerceSite).
 * Each site has its own synced categories / brands / attributes and mappings (see
 * WooCommerceSiteContext, WooCommerceSiteMappings). One site is the primary: the default for
 * WooCommerce pages, TranslatePress, and the one whose category / brand mappings live in the
 * older single-site columns (categories.woocommerce_category_id, ...).
 */
class WooCommerceSite extends Model
{
    protected $table = 'woocommerce_sites';

    protected $fillable = [
        'name', 'url', 'consumer_key', 'consumer_secret', 'wp_username', 'wp_app_password', 'is_primary',
        'key_permissions', 'connected_at', 'connected_nonce', 'last_test', 'updated_by',
    ];

    protected $hidden = ['consumer_key', 'consumer_secret', 'wp_app_password', 'connected_nonce'];

    protected function casts(): array
    {
        return [
            'consumer_key' => 'encrypted',
            'consumer_secret' => 'encrypted',
            'wp_app_password' => 'encrypted',
            'is_primary' => 'boolean',
            'connected_at' => 'datetime',
            'last_test' => 'array',
        ];
    }

    protected static function booted(): void
    {
        $forget = fn () => app(WooCommerceSiteContext::class)->forgetPrimary();
        static::saved($forget);
        static::deleted($forget);
    }

    public function shops(): HasMany
    {
        return $this->hasMany(SalesPlatformShop::class, 'woocommerce_site_id');
    }

    /** URL + key + secret — enough to call the REST API. */
    public function isConfigured(): bool
    {
        return $this->url !== '' && (string) $this->consumer_key !== '' && (string) $this->consumer_secret !== '';
    }

    /** The primary site, else the first one (a single site needs no flag). */
    public static function primary(): ?self
    {
        return self::orderByDesc('is_primary')->orderBy('id')->first();
    }
}
