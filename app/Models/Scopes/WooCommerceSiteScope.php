<?php

namespace App\Models\Scopes;

use App\Services\WooCommerce\WooCommerceSiteContext;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Scope;

/** Limits a per-site WooCommerce model to the current WooCommerceSiteContext site. */
class WooCommerceSiteScope implements Scope
{
    public function apply(Builder $builder, Model $model): void
    {
        $builder->where($model->qualifyColumn('woocommerce_site_id'), WooCommerceSiteContext::id());
    }
}
