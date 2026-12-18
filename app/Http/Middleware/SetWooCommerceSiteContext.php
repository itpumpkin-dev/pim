<?php

namespace App\Http\Middleware;

use App\Models\WooCommerceSite;
use App\Services\WooCommerce\WooCommerceSiteContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * `?woo_site={id}` (query or body) picks the WooCommerce site that per-site WooCommerce data is read
 * and written for during this request — the site selector of the WooCommerce mapping pages. Absent
 * or unknown = the primary site.
 */
class SetWooCommerceSiteContext
{
    public function handle(Request $request, Closure $next): Response
    {
        $siteId = $request->input('woo_site');
        $context = WooCommerceSiteContext::current();
        if (is_numeric($siteId) && WooCommerceSite::whereKey((int) $siteId)->exists()) {
            $context->set((int) $siteId);
        }

        try {
            return $next($request);
        } finally {
            $context->set(null); // a long-lived worker serves the next request with the default
        }
    }
}
