<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One WooCommerce site (store): its URL, REST API key and the WordPress Application Password used
 * for media uploads. WooCommerce shops of PIM point at their site (SalesPlatformShop::woocommerceSite).
 * Exactly one site is the primary: the global WooCommerce masters (category / brand / attribute
 * mappings and TranslatePress) belong to it, so products are pushed only to shops on that site.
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
