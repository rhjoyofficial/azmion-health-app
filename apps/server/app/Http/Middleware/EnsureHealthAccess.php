<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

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
 * The counts live in their own store (`health.limiter_store`, the file store), not in Valkey,
 * so a Valkey outage neither breaks this answer nor lifts the guessing limit. With several app
 * servers each keeps its own count (the limit is per server).
 */
final class EnsureHealthAccess
{
    private const WINDOW_SECONDS = 60;

    public function handle(Request $request, Closure $next): Response
    {
        $limiter = new RateLimiter(Cache::store(config()->string('health.limiter_store')));
        $ip = (string) $request->ip();
        $token = config('health.token');

        if (! is_string($token) || $token === '') {
            abort_unless(app()->environment('local', 'testing'), 404);

            return $this->withinAllowance($limiter, $ip, $request, $next);
        }

        $given = $request->header('X-Health-Token');
        abort_unless(is_string($given) && $given !== '', 404);

        $failKey = 'health:fail:'.$ip;
        abort_if($limiter->tooManyAttempts($failKey, config()->integer('health.failed_tokens_per_minute')), 404);

        if (! hash_equals($token, $given)) {
            $limiter->hit($failKey, self::WINDOW_SECONDS);
            abort(404);
        }

        return $this->withinAllowance($limiter, $ip, $request, $next);
    }

    private function withinAllowance(RateLimiter $limiter, string $ip, Request $request, Closure $next): Response
    {
        $key = 'health:ok:'.$ip;

        if ($limiter->tooManyAttempts($key, config()->integer('health.rate_limit_per_minute'))) {
            throw new ThrottleRequestsException('Too Many Attempts.', null, [
                'Retry-After' => $limiter->availableIn($key),
            ]);
        }

        $limiter->hit($key, self::WINDOW_SECONDS);

        return $next($request);
    }
}
