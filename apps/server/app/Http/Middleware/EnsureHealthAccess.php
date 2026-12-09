<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The detailed health answer runs real checks and shows timings, so it is not public.
 * Caller must send the X-Health-Token header matching HEALTH_TOKEN.
 * If no token is set, only the local PC and the test suite may call it (fails closed elsewhere).
 * Anyone else gets 404, as if the route did not exist. The public liveness answer is /up.
 *
 * Rate limits live here, not in a route `throttle` (Laravel's middleware priority would run
 * that first, and then callers without a token could use up the monitor's allowance):
 * - no token sent: 404, nothing counted (it cannot guess anything);
 * - wrong token: counted per IP; past the limit every token from that IP gets 404 for a minute
 *   (stops guessing, still hides the route; a guesser on the monitor's IP can lock it out briefly);
 * - right token: its own per-IP allowance, then 429.
 * If the cache holding the counts is down, the limits step aside (see whileCacheUp).
 */
final class EnsureHealthAccess
{
    private const WINDOW_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();
        $token = config('health.token');

        if (! is_string($token) || $token === '') {
            abort_unless(app()->environment('local', 'testing'), 404);

            return $this->withinAllowance($ip, $request, $next);
        }

        $given = $request->header('X-Health-Token');
        abort_unless(is_string($given) && $given !== '', 404);

        $failKey = 'health:fail:'.$ip;
        $locked = self::whileCacheUp(
            fn (): bool => RateLimiter::tooManyAttempts($failKey, config()->integer('health.failed_tokens_per_minute')),
            false,
        );
        abort_if($locked, 404);

        if (! hash_equals($token, $given)) {
            self::whileCacheUp(fn (): int => RateLimiter::hit($failKey, self::WINDOW_SECONDS), 0);
            abort(404);
        }

        return $this->withinAllowance($ip, $request, $next);
    }

    private function withinAllowance(string $ip, Request $request, Closure $next): Response
    {
        $key = 'health:ok:'.$ip;

        $retryAfter = self::whileCacheUp(function () use ($key): ?int {
            if (RateLimiter::tooManyAttempts($key, config()->integer('health.rate_limit_per_minute'))) {
                return RateLimiter::availableIn($key);
            }
            RateLimiter::hit($key, self::WINDOW_SECONDS);

            return null;
        }, null);

        if ($retryAfter !== null) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, ['Retry-After' => $retryAfter]);
        }

        return $next($request);
    }

    /**
     * The limits are kept in the cache (Valkey). When the cache is down the limits step aside,
     * so the checks still run and the answer is 503 naming `cache` instead of a bare 500.
     * The token rules above still apply.
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @param  T  $whenDown
     * @return T
     */
    private static function whileCacheUp(Closure $call, mixed $whenDown): mixed
    {
        try {
            return $call();
        } catch (Throwable $e) {
            Log::warning('Health rate limit skipped: cache unavailable', ['error' => $e->getMessage()]);

            return $whenDown;
        }
    }
}
