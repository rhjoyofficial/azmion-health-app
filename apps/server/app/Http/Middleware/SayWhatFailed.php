<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every failure that Inertia gets says which request it is about. After a write the browser follows the redirect by itself, so the
 * page sees one answer only: when that is a refusal, it is the refusal of the write or of the page behind it, and that is the
 * difference between "nothing was saved" and "nobody knows". A payment that had gone through was told as "too many tries" so.
 *
 * Read by resources/js/lib/who-asked.ts. Global and outside every other middleware that can refuse, so no failure is without it.
 */
final class SayWhatFailed
{
    public const string HEADER = 'X-Dorodi-Failed';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($response->getStatusCode() >= 400 && $request->hasHeader('X-Inertia')) {
            $response->headers->set(self::HEADER, $request->getMethod());
        }

        return $response;
    }
}
