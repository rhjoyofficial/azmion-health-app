<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Middleware;

use App\Core\Http\PagePolicy;
use App\Core\Http\PublicUrl;
use Closure;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Support\Header;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page of a call may use the camera and the microphone, and speaks to nobody but us and the call server (plan-WP-16 decision 13).
 * A browser takes such rules from the first load of a page and keeps them while the app moves inside it. So a move inside the app to a
 * call becomes a load of its own: on the page before, the camera is switched off (DevicePolicy).
 */
final class CallPageHeaders
{
    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->header(Header::INERTIA) !== null && $request->header(Header::PARTIAL_COMPONENT) === null) {
            return Inertia::location(PublicUrl::to($request->getRequestUri()));
        }
        $calls = rtrim(config()->string('services.livekit.public_url'), '/');
        // The client of the call server opens a socket, and asks once over http when that fails.
        PagePolicy::alsoAsks($request, $calls, (string) preg_replace('/^ws/', 'http', $calls));
        $response = $next($request);
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(self)');

        return $response;
    }
}
