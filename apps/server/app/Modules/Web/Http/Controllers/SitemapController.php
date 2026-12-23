<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Http\IndexingRule;
use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Modules\Web\Actions\BuildSitemap;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * GET /sitemap.xml (site.sitemap; plan-WP-10 decisions 7, 12 and 13). While the website is closed to search engines it is a
 * plain empty 404 and nothing is read. Never abort(): this route has no page to show.
 */
final class SitemapController
{
    public function __invoke(Request $request, IndexingRule $indexing, SettingsService $settings, BuildSitemap $build): Response
    {
        $cache = ['Cache-Control' => 'public, max-age='.$settings->int('site.feeds_max_age_seconds')];
        if (! $indexing->allowed()) {
            return new Response('', 404, ['Content-Type' => 'text/plain; charset=utf-8', ...$cache]);
        }

        return new Response($build->handle(UiPreferences::for($request)->locales()), 200, ['Content-Type' => 'application/xml; charset=utf-8', ...$cache]);
    }
}
