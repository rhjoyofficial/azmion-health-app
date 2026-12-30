<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Http\IndexingRule;
use App\Core\Settings\Checks\PhoneFormat;
use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * The two props every website page has beside the shared ones: `site`, the frame (menu, footer, language links), and
 * `seo`, the head (SiteFrame and SiteSeo in types/site-pages.d.ts).
 *
 *   return Inertia::render('website/faq', [...$props->page($request, new Seo(...)), 'topics' => $topics]);
 *
 * The error page takes error(), which on a 500 or 503 reads nothing: the database may be the thing that failed.
 */
final class SiteProps
{
    public function __construct(
        private readonly SiteLinks $links,
        private readonly IndexingRule $indexing,
        private readonly SettingsService $settings,
    ) {}

    /**
     * @param  array<string, string>  $languageHrefs  language => path, only where the switch leads elsewhere than to this
     *                                                page's live twin: a topic list names the bare blog of a language
     *                                                without that topic. A language with neither goes to its home.
     * @return array{site: array{menu: list<array{href: string, labelKey: string}>, ...<string, mixed>}, seo: array<string, mixed>}
     */
    public function page(Request $request, Seo $seo, array $languageHrefs = []): array
    {
        $preferences = UiPreferences::for($request);
        $locale = $preferences->locale();
        $own = $seo->canonical === null ? [] : [$locale => $seo->canonical];

        return [
            'site' => self::frame($locale, $this->links->frame($locale), $this->supportPhone(), [...self::homes($preferences->locales()), ...array_intersect_key(
                [...$own, ...$seo->alternates, ...$languageHrefs],
                array_flip($preferences->locales()),
            )]),
            'seo' => $seo->toArray($preferences->locales(), $this->indexing->allowed()),
        ];
    }

    /**
     * The error page: never indexed, no address of its own, both language links the homes, so every 404 has the same body
     * (decision 17).
     *
     * @param  bool  $mayRead  false on a 500 or 503: no query, only the links that need no CMS page
     * @return array{site: array<string, mixed>, seo: array<string, mixed>}
     */
    public function error(Request $request, int $status, bool $mayRead): array
    {
        $preferences = UiPreferences::for($request);
        $locale = $preferences->locale();
        $title = Words::get("feedback.error_page.{$status}.title");

        return [
            'site' => self::frame($locale, $mayRead ? $this->linksOrFixed($locale) : SiteLinks::fixed($locale), $mayRead ? rescue($this->supportPhone(...), report: false) : null, self::homes($preferences->locales())),
            'seo' => [
                'title' => $title,
                'description' => Words::get("feedback.error_page.{$status}.message"),
                'canonical' => null,
                'robots' => 'noindex, nofollow',
                'alternates' => [],
                'ogType' => 'website',
                'ogImage' => self::defaultImage(),
                'structuredData' => null,
            ],
        ];
    }

    /**
     * @param  array{menu: list<array{href: string, labelKey: string}>, footer: list<array{titleKey: string, links: list<array{href: string, labelKey: string}>}>}  $links
     * @param  array<string, string>  $languageHrefs
     * @return array{menu: list<array{href: string, labelKey: string}>, ...<string, mixed>}
     */
    private static function frame(string $locale, array $links, ?string $supportPhone, array $languageHrefs): array
    {
        return [
            'homeHref' => SiteUrl::path('site.home', $locale),
            ...$links,
            'languageHrefs' => $languageHrefs,
            'signInHref' => SiteUrl::other('app.sign-in') ?? '/app',
            // No doctor is chosen yet, so "Book a doctor" opens the list.
            'bookHref' => SiteUrl::path('site.doctors', $locale),
            'supportPhone' => $supportPhone,
        ];
    }

    /** In the footer once it is set (plan-WP-15 decision 32); null: nobody has typed one. */
    private function supportPhone(): ?string
    {
        return PhoneFormat::real($this->settings->string('brand.support_phone'));
    }

    /**
     * @param  list<string>  $locales
     * @return array<string, string>
     */
    private static function homes(array $locales): array
    {
        return array_combine($locales, array_map(fn (string $locale): string => SiteUrl::path('site.home', $locale), $locales));
    }

    /** @return array{menu: list<array{href: string, labelKey: string}>, footer: list<array{titleKey: string, links: list<array{href: string, labelKey: string}>}>} */
    private function linksOrFixed(string $locale): array
    {
        try {
            return $this->links->frame($locale);
        } catch (Throwable) {
            Log::warning('site: the live pages could not be read, the error page shows the fixed links only');

            return SiteLinks::fixed($locale);
        }
    }

    /** An unusable APP_URL may be the very failure this page reports, so it must not fail here a second time. */
    private static function defaultImage(): string
    {
        try {
            return SiteUrl::file(Seo::DEFAULT_IMAGE);
        } catch (RuntimeException) {
            return Seo::DEFAULT_IMAGE;
        }
    }
}
