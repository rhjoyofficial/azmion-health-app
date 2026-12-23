<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Ui\UiPreferences;

/**
 * One address in each language in which it is live, for Seo::$alternates (plan-WP-10 decisions 6 and 16). A language that is
 * switched off is dropped later, by SiteProps and Seo.
 */
final class SiteAlternates
{
    /**
     * @param  array<string, mixed>  $parameters
     * @param  list<string>  $locales  where the address is live: a fixed page in every language, a CMS text where
     *                                 ReadLiveCms::alternates() says
     * @return array<string, string> language => path
     */
    public static function of(string $route, array $parameters = [], array $locales = UiPreferences::LOCALES): array
    {
        return array_combine($locales, array_map(fn (string $locale): string => SiteUrl::path($route, $locale, $parameters), $locales));
    }
}
