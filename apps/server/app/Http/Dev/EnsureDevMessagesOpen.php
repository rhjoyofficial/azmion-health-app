<?php

declare(strict_types=1);

namespace App\Http\Dev;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The request-time guard of `/dev/messages` (R22): 404 unless all four locks are open right now. */
final class EnsureDevMessagesOpen
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless(DevMessageRoutes::enabled(), 404);

        return $next($request);
    }
}
