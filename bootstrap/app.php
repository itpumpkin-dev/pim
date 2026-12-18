<?php

use App\Exceptions\ForbiddenResponder;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\EnsureFreshPermissions;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\SetLocale;
use App\Http\Middleware\SetWooCommerceSiteContext;
use App\Http\Middleware\VerifyApiKey;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Sentry\Laravel\Integration;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    // Listeners are registered explicitly in AppServiceProvider::boot()
    // (Event::subscribe / Event::listen, each with its rationale). Laravel's
    // auto-discovery of app/Listeners registered every one of them a SECOND
    // time — each login/logout wrote two audit rows, and every
    // ProductDataChanged queued two marketplace syncs.
    ->withEvents(discover: false)
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->trustProxies(
            at: '*',
            headers: Request::HEADER_X_FORWARDED_FOR | Request::HEADER_X_FORWARDED_HOST | Request::HEADER_X_FORWARDED_PORT | Request::HEADER_X_FORWARDED_PROTO
        );

        $middleware->web(append: [
            SetLocale::class,
            EnsureFreshPermissions::class,
            SetWooCommerceSiteContext::class,
            HandleInertiaRequests::class,
            // capped: a full page load of a chunk-heavy page (product edit: 60+ chunks) made one `Link`
            // header > 8 KB, which Apache's proxy_fcgi can't parse — "Premature end of script headers" →
            // empty 500 (2026-11-13). Every chunk is still preloaded by the <link rel="modulepreload">
            // tags @vite writes into the HTML; the header only hints the first ones early.
            AddLinkHeadersForPreloadedAssets::using(20),
        ]);

        $middleware->alias([
            'permission' => CheckPermission::class,
            'api_key' => VerifyApiKey::class,
        ]);

        $middleware->throttleApi();
    })
    ->withExceptions(function (Exceptions $exceptions) {
        Integration::handles($exceptions);

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request) {
            if ($response->getStatusCode() === 419) {
                return back(303)->with([
                    'status' => __('messages.session_expired'),
                ]);
            }

            if ($response->getStatusCode() === 403) {
                return ForbiddenResponder::handle($response, $exception, $request);
            }

            return $response;
        });
    })->create();
