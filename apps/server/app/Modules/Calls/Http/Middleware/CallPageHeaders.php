<?php

declare(strict_types=1);

namespace App\Modules\Calls\Http\Middleware;

use App\Core\Http\PublicUrl;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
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
        $response = $next($request);
        $response->headers->set('Permissions-Policy', 'camera=(self), microphone=(self)');
        if (! Vite::isRunningHot()) {
            $response->headers->set('Content-Security-Policy', 'connect-src '.implode(' ', $this->mayAsk())."; frame-ancestors 'none'");
        }

        return $response;
    }

    /** @return list<string> */
    private function mayAsk(): array
    {
        $calls = rtrim(config()->string('services.livekit.public_url'), '/');

        // The client of the call server opens a socket, and asks once over http when that fails.
        return ["'self'", $calls, (string) preg_replace('/^ws/', 'http', $calls), config()->string('services.live.public_url')];
    }
}
