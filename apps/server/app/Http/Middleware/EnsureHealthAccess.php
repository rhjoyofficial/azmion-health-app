<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The detailed health answer runs real checks and shows timings, so it is not public.
 * Caller must send the X-Health-Token header matching HEALTH_TOKEN.
 * If no token is set, only the local PC and the test suite may call it (fails closed elsewhere).
 * Anyone else gets 404, as if the route did not exist. The public liveness answer is /up.
 */
final class EnsureHealthAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = config('health.token');

        $allowed = is_string($token) && $token !== ''
            ? hash_equals($token, (string) $request->header('X-Health-Token'))
            : app()->environment('local', 'testing');

        abort_unless($allowed, 404);

        return $next($request);
    }
}
