<?php

namespace App\Services;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Throwable;

class DashboardCache
{
    private static function prefix(string $scope): string
    {
        return 'dashboard:'.config('services.nosql.space').':'.$scope;
    }

    public static function invalidate(string $scope): void
    {
        try {
            Cache::put(self::prefix($scope).':version', (string) Str::uuid(), 3600);
        } catch (Throwable) {
            logger()->warning('Dashboard invalidation unavailable.');
        }
    }

    /** Only cache the JSON body, never session headers or authorization decisions. */
    public static function response(string $scope, string $variant, int $ttl, callable $load): JsonResponse
    {
        try {
            $prefix = self::prefix($scope);
            $version = Cache::get("$prefix:version", '0');
            $key = "$prefix:$version:".hash('sha256', $variant);
            $body = Cache::get($key);
            if (is_string($body)) {
                return JsonResponse::fromJsonString($body)->header('X-Cache', 'HIT');
            }
        } catch (Throwable) {
            return $load()->header('X-Cache', 'BYPASS');
        }

        $response = $load();
        if ($response->status() === 200) {
            try {
                Cache::put($key, $response->getContent(), $ttl);
            } catch (Throwable) {
                return $response->header('X-Cache', 'BYPASS');
            }
        }

        return $response->header('X-Cache', 'MISS');
    }
}
