<?php

namespace App\Models;

use App\Models\Concerns\BelongsToWooCommerceSite;
use Illuminate\Database\Eloquent\Model;

/**
 * Local cache of WooCommerce's native "Product Brands" taxonomy — see
 * BrandController::syncWoocommerceBrands() for how this is populated from
 * WooCommerceClient::getBrands(). Mirrors WooCommerceCategory's shape
 * (external, non-incrementing PK) but flatter — no parent/children, since
 * the store's real brand list has no hierarchy.
 */
class WooCommerceBrand extends Model
{
    // Laravel's snake-case table-name guess splits "WooCommerce" into
    // "woo_commerce" (each capital treated as a new word) — same mismatch
    // WooCommerceCategory works around.
    use BelongsToWooCommerceSite;

    protected $table = 'woocommerce_brands';

    // `id` is our own key; `term_id` is the brand's id on its WooCommerce site (sent on push).

    protected $fillable = [
        'id',
        'woocommerce_site_id',
        'term_id',
        'name',
        'slug',
    ];
}
