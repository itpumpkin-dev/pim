<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class CheckPermission
{
    /**
     * permission:resource,action — or several pairs, any of which lets the request through:
     * permission:products,list_products,work_grids,view_products
     */
    public function handle(Request $request, Closure $next, string ...$pairs): Response
    {
        $user = $request->user();
        $allowed = false;
        foreach (array_chunk($pairs, 2) as $pair) {
            if ($user && count($pair) === 2 && $user->hasPermission($pair[0], $pair[1])) {
                $allowed = true;
                break;
            }
        }

        abort_unless($allowed, 403, 'You do not have permission to perform this action.');

        return $next($request);
    }
}
