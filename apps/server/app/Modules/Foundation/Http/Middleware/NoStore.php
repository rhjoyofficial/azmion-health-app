<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Alias `auth-page` (plan-WP-07 R20): sign-in and security pages and their answers are never kept by a browser or a
 * proxy cache (`Cache-Control: no-store`); the pages themselves use Inertia's encrypted history.
 */
final class NoStore
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('Pragma', 'no-cache');

        return $response;
    }
}
