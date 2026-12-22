<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Is this a page of the public website (plan-WP-10 decisions 5, 15 and 41)? A page is a request whose route carries the
 * middleware group `site` (bootstrap/app.php). The rate limits and the error pages ask it: a page answers with the
 * website's own error page, while the feeds, `/` and the pictures, which carry the site mark of SiteRobotsHeader but
 * no page, answer in plain text. In Core because Core may not name a class of the Web module.
 */
final class SiteRequest
{
    /** The middleware group of every website page. */
    public const string PAGES = 'site';

    /** The middleware group of /sitemap.xml and /robots.txt. */
    public const string FEEDS = 'site-feed';

    public static function isPage(Request $request): bool
    {
        $route = $request->route();

        return $route instanceof Route && in_array(self::PAGES, $route->gatherMiddleware(), true);
    }
}
