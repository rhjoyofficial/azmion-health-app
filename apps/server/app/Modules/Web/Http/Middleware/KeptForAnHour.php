<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The emergency page may be kept by the browser for an hour, and shown for a week while our server is away (plan-WP-15 decision 33).
 * Private, because the choices of the reader (low data, large text, dark) are in it: they are cookies, so another choice is another page.
 */
final class KeptForAnHour
{
    public const string CACHE = 'max-age=3600, stale-if-error=604800';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (in_array($response->getStatusCode(), [200, 304], true)) {
            $response->headers->set('Cache-Control', 'private, '.self::CACHE);
            $response->setVary('Cookie', false);
        }

        return $response;
    }
}
