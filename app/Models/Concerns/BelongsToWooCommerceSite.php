<?php

namespace App\Models\Concerns;

use App\Models\Scopes\WooCommerceSiteScope;
use App\Models\WooCommerceSite;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Per-site WooCommerce data: queries see only the current context site's rows
 * (WooCommerceSiteContext), new rows are stamped with it. forSite() reads another site explicitly.
 */
trait BelongsToWooCommerceSite
{
    public static function bootBelongsToWooCommerceSite(): void
    {
        static::addGlobalScope(new WooCommerceSiteScope);

        static::creating(function ($model) {
            $model->woocommerce_site_id ??= WooCommerceSiteContext::id() ?: null;
            // caches (not mappings): a row created with an explicit id is that term's (the pre-multi-site shape)
            if ($model->isFillable('term_id') && $model->getKey() !== null) {
                $model->term_id ??= $model->getKey();
            }
        });
    }

    public static function forSite(int $siteId): Builder
    {
        return static::withoutGlobalScope(WooCommerceSiteScope::class)->where((new static)->qualifyColumn('woocommerce_site_id'), $siteId);
    }

    public function woocommerceSite(): BelongsTo
    {
        return $this->belongsTo(WooCommerceSite::class, 'woocommerce_site_id');
    }
}
