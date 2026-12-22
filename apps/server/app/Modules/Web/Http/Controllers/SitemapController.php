<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use Illuminate\Http\Response;

/**
 * GET /sitemap.xml (site.sitemap). Stub of round 1: the answer of a website that is closed to search engines, a plain
 * empty 404 (plan-WP-10 decision 12). Never abort(): this route has no page to show.
 */
final class SitemapController
{
    public function __invoke(): Response
    {
        return new Response('', 404, ['Content-Type' => 'text/plain; charset=utf-8']);
    }
}
