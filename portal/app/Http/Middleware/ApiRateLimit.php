<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

final class ApiRateLimit
{
    private const LIMIT = 120;

    public function handle(Request $request, Closure $next, string $scope = 'api'): Response
    {
        // All web workers on the hub share this directory. Avoid SQLite writes per request.
        $cache = Cache::store(config('cache.api_limiter', 'file'));
        $limiter = new RateLimiter($cache);
        $limit = $scope === 'management' ? 900 : self::LIMIT;
        $key = $scope.':'.$request->user()->getAuthIdentifier();

        // FileStore increments are read-modify-write. Release before running the endpoint.
        try {
            [$remaining, $retry] = $cache->lock($key.':lock', 5)->betweenBlockedAttemptsSleepFor(10)
                ->block(2, function () use ($limiter, $key, $limit) {
                    if ($limiter->tooManyAttempts($key, $limit)) {
                        return [0, max(1, $limiter->availableIn($key))];
                    }

                    return [$limit - $limiter->hit($key, 60), 0];
                });
        } catch (LockTimeoutException) {
            abort(503, 'Probeer het over een seconde opnieuw.', ['Retry-After' => 1]);
        }

        $headers = ['X-RateLimit-Limit' => $limit, 'X-RateLimit-Remaining' => $remaining];
        if ($retry > 0) {
            abort(429, 'Te veel verzoeken.', $headers + [
                'Retry-After' => $retry,
                'X-RateLimit-Reset' => time() + $retry,
            ]);
        }

        $response = $next($request);
        if (! $response->headers->has('X-RateLimit-Remaining') || (int) $response->headers->get('X-RateLimit-Remaining') > $remaining) {
            $response->headers->add($headers);
        }

        return $response;
    }
}
