<?php

declare(strict_types=1);

namespace App\Core\Http;

use App\Core\Settings\SettingsService;
use App\Core\Settings\UnknownSetting;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * May this build be shown by search engines? (shared base of WP-10 and WP-11; plan-WP-10 decision 12)
 *
 * Yes only when both are true: `system.sample_mode` is off AND `site.indexing_enabled` is on. Sample doctors and
 * draft legal texts must never reach a search index, and the owner opens the site by hand (the setting is off by
 * default). This is the one place that knows the rule: the page head, `/robots.txt`, the sitemap and the
 * `X-Robots-Tag` header (Middleware\SiteRobotsHeader) all ask here, so they can never disagree.
 *
 *   if (! $indexing->allowed()) { ... noindex, nofollow ... }
 *
 * A database whose setting definitions were never seeded answers no (closed), never an error: a public page must not
 * fail because of this question. The values are read through the settings cache, like every page read.
 */
final class IndexingRule
{
    public function __construct(private readonly SettingsService $settings) {}

    public function allowed(): bool
    {
        try {
            return ! $this->settings->bool('system.sample_mode') && $this->settings->bool('site.indexing_enabled');
        } catch (UnknownSetting) {
            return false;
        } catch (Throwable) {
            // The database is gone: the error page that is on its way out stays closed to search engines too.
            Log::warning('site: the indexing settings could not be read, closed to search engines');

            return false;
        }
    }
}
