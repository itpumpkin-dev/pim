<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWooCommerceSite;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Local cache of WooCommerce's native global Product Attributes taxonomy
 * (pa_color, pa_material, ...) — see
 * WooCommerceAttributeMappingController::syncWoocommerceAttributes() for
 * how this is populated from WooCommerceClient::getAttributes(). Mirrors
 * WooCommerceBrand's shape exactly (external, non-incrementing PK).
 */
class WooCommerceAttribute extends Model
{
    // Laravel's snake-case table-name guess splits "WooCommerce" into
    // "woo_commerce" (each capital treated as a new word) — same mismatch
    // WooCommerceBrand/WooCommerceAttributeMapping work around.
    use BelongsToWooCommerceSite;

    protected $table = 'woocommerce_attributes';

    // `id` is our own key; `term_id` is the attribute's id on its WooCommerce site (sent on push).

    protected $fillable = [
        'id',
        'woocommerce_site_id',
        'term_id',
        'name',
        'slug',
        'type',
    ];

    private const LIST_VERSION_KEY = 'woocommerce_attributes:list:version';

    /**
     * The picker list MarketplaceAttributeMappingController::index() needs
     * — was a fresh orderBy('name')->get() on every visit to the "จับคู่เนื้อหา
     * Marketplace" page; same versioned-cache shape as Attribute::cachedList().
     * Call bumpListVersion() after any write here (see
     * WooCommerceAttributeMappingController::syncWoocommerceAttributes()).
     */
    public static function cachedList(): Collection
    {
        return Cache::rememberForever(
            'woocommerce_attributes.list:s'.WooCommerceSiteContext::id().':v'.static::listVersion(),
            fn () => static::orderBy('name')->get(['id', 'term_id', 'name', 'slug'])
        );
    }

    public static function listVersion(): int
    {
        return (int) Cache::get(self::LIST_VERSION_KEY, 1);
    }

    public static function bumpListVersion(): void
    {
        Cache::forever(self::LIST_VERSION_KEY, self::listVersion() + 1);
    }
}
