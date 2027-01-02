<?php

declare(strict_types=1);

namespace App\Core\Http\Middleware;

use App\Core\Http\PagePolicy;
use App\Core\Http\SiteRequest;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

/**
 * The headers that keep a browser careful (plan-WP-25 decision 24), around every answer of the server, also a 404, a 429 and a failure. What an
 * answer says of itself stays: a file, an export or the page that checks a paper knows better and is stricter.
 */
final class PageHeaders
{
    private const string YEAR = 'max-age=31536000';

    /** @param  Closure(Request): Response  $next */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $headers = ['X-Content-Type-Options' => 'nosniff', 'Referrer-Policy' => 'same-origin'];
        if ($request->isSecure()) {
            $headers['Strict-Transport-Security'] = self::YEAR;
        }
        // The website asks IndexingRule (SiteRobotsHeader). Everything else is for nobody's search.
        if (! SiteRobotsHeader::isSiteRequest($request)) {
            $headers[SiteRobotsHeader::HEADER] = SiteRobotsHeader::CLOSED;
        }
        // The Vite server of a developer stands at another address.
        if ($this->isPage($request, $response) && ! $response->headers->has('Content-Security-Policy') && ! Vite::isRunningHot()) {
            $headers += PagePolicy::headersFor($request);
        }
        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    private function isPage(Request $request, Response $response): bool
    {
        // "You still have it" has no type any more, and the headers a browser kept are replaced by these.
        return str_starts_with((string) $response->headers->get('Content-Type'), 'text/html')
            || in_array(SiteRequest::PAGES, $request->route()?->middleware() ?? [], true);
    }
}
