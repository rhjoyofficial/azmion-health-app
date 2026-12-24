<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The security headers of every website page (spec/03 8.10): no page of ours stands in a frame of another site, a browser
 * never guesses a type, and another site is not told which page of ours, a doctor's for example, a visitor came from.
 *
 * It stands outside the ETag, the language and the limiter, so a 304, a 404, a 429 and an error page carry the headers too.
 * The policy names frames only: a policy for scripts, styles and pictures needs a value per answer or a list of hosts and
 * comes for the whole app, with HSTS and Permissions-Policy.
 */
final class SiteSecurityHeaders
{
    private const array HEADERS = [
        'X-Content-Type-Options' => 'nosniff',
        'Referrer-Policy' => 'same-origin',
        'Content-Security-Policy' => "frame-ancestors 'none'",
    ];

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->add(self::HEADERS);

        return $response;
    }
}
