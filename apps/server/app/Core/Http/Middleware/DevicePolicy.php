<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * No page may use the camera, except the one that says so itself (plan-WP-16 decision 13: the page of a call). The microphone stays with
 * our own pages: a patient speaks the answer to a form (plan-WP-12). A photo taken for an upload is made by the phone, not by the page.
 */
final class DevicePolicy
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $response->headers->has('Permissions-Policy')) {
            $response->headers->set('Permissions-Policy', 'camera=(), microphone=(self)');
        }

        return $response;
    }
}
