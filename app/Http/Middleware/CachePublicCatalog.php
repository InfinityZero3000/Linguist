<?php

namespace App\Http\Middleware;

use App\Services\DashboardCache;
use Closure;
use Illuminate\Http\Request;

class CachePublicCatalog
{
    public function handle(Request $request, Closure $next)
    {
        // These four list routes return public resources only. Bound cache growth for arbitrary queries.
        if (strlen($request->getRequestUri()) > 512 || $request->integer('page', 1) > 10 || $request->filled('search')) {
            return $next($request);
        }

        return DashboardCache::response('catalog', $request->getRequestUri(), 90, fn () => $next($request));
    }
}
