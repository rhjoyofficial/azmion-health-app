<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Http\IndexingRule;
use App\Core\Settings\SettingsService;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Response;

/**
 * GET /robots.txt (site.robots; plan-WP-10 decisions 7, 12 and 13): everything is closed until the website is open to
 * search engines. Then the pages and the pictures are open (a link preview fetches its picture), the signed-in surfaces,
 * the API and the developer tools stay closed. It keeps honest crawlers out and protects nothing: each surface asks for a
 * sign-in itself.
 */
final class RobotsController
{
    private const array CLOSED = ['/app', '/console', '/admin', '/api', '/dev'];

    public function __invoke(IndexingRule $indexing, SettingsService $settings): Response
    {
        $lines = $indexing->allowed()
            ? ['Allow: /', ...array_map(fn (string $path): string => "Disallow: {$path}", self::CLOSED), '', 'Sitemap: '.SiteUrl::file('/sitemap.xml')]
            : ['Disallow: /'];

        return new Response(implode("\n", ['User-agent: *', ...$lines])."\n", 200, [
            'Content-Type' => 'text/plain; charset=utf-8',
            'Cache-Control' => 'public, max-age='.$settings->int('site.feeds_max_age_seconds'),
        ]);
    }
}
