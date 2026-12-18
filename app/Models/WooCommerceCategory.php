<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWooCommerceSite;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Local cache of WooCommerce's product categories — see CategoryController::
 * syncWoocommerceCategories() for how this is populated from
 * WooCommerceClient::getCategories(). Mirrors ShopeeCategory/LazadaCategory.
 */
class WooCommerceCategory extends Model
{
    // Laravel's snake-case table-name guess splits "WooCommerce" into
    // "woo_commerce" (each capital treated as a new word) — doesn't match
    // the actual `woocommerce_categories` table from the migration.
    use BelongsToWooCommerceSite;

    protected $table = 'woocommerce_categories';

    // `id` is our own key; `term_id` is the category's id on its WooCommerce site (sent on push).

    protected $fillable = [
        'id',
        'woocommerce_site_id',
        'term_id',
        'parent_id',
        'name',
        'slug',
        'description',
        'thumbnail_url',
        'is_leaf',
    ];

    protected $casts = [
        'is_leaf' => 'boolean',
    ];

    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }
}
