<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Http\IndexingRule;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Also marks the request as an anonymous website request, so it must never stand on a signed-in route.
 *
 * The first middleware of every public website route and of the public picture routes (shared base of WP-10 and
 * WP-11; plan-WP-10 decisions 5 and 12). It lives in Core because routes of several modules carry it (Web, Admin,
 * Doctors) and a module may not use another module's classes. It does two things:
 *
 * 1. It sets the site mark: the request attribute SITE_REQUEST is true before the next middleware runs. Code behind
 *    it reads the mark with isSiteRequest() and then never asks who is reading (no session, no user).
 * 2. While IndexingRule says no, it puts `X-Robots-Tag: noindex, nofollow` on every answer that passes it on the way
 *    out: a page, a redirect, a 404, a 429 of an inner limiter and an error answer alike. An answer for a path no
 *    route matched never passes a route middleware: the website catches those with its own fallback route.
 *
 * tests/Feature/Core/Http/SiteRobotsPlacementTest.php fails for a route that carries it together with a session or any
 * sign-in middleware (plan review R2-16).
 *
 * Put it first in a group or on a route (`SiteRobotsHeader::class`): only answers made behind it get the header.
 */
final class SiteRobotsHeader
{
    /** The request attribute that marks a public website request. */
    public const string SITE_REQUEST = 'core.site_request';

    public const string HEADER = 'X-Robots-Tag';

    public const string CLOSED = 'noindex, nofollow';

    public function __construct(private readonly IndexingRule $indexing) {}

    public function handle(Request $request, Closure $next): Response
    {
        $request->attributes->set(self::SITE_REQUEST, true);

        /** @var Response $response */
        $response = $next($request);

        if (! $this->indexing->allowed()) {
            $response->headers->set(self::HEADER, self::CLOSED);
        }

        return $response;
    }

    public static function isSiteRequest(Request $request): bool
    {
        return $request->attributes->get(self::SITE_REQUEST) === true;
    }
}
