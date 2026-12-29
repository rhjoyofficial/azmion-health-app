<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use App\Modules\Accounts\Actions\PublishedConsentTexts;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteBlocks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/legal (site.legal), /legal/consent (site.legal.consent) and /legal/{slug} (site.legal.page): WB-09,
 * plan-WP-10 decision 23. Two sources: the legal texts of the CMS, and the consent texts patients agree to, which the
 * Accounts module keeps. Each carries its own draft mark.
 */
final class LegalController
{
    public function __construct(
        private readonly ReadLiveCms $reader,
        private readonly PublishedConsentTexts $consent,
        private readonly SiteBlocks $blocks,
        private readonly SiteProps $props,
    ) {}

    public function index(Request $request, string $locale): Response
    {
        $texts = $this->consent->handle($locale);

        return Inertia::render('website/legal-index', [
            ...$this->props->page($request, new Seo(
                title: Words::get('site.legal.heading'),
                description: Words::get('site.seo.legal_description'),
                canonical: SiteUrl::path('site.legal', $locale),
                alternates: SiteAlternates::of('site.legal'),
            )),
            'pages' => array_map(fn (array $page): array => [
                'title' => $page['title'],
                'href' => SiteUrl::path('site.legal.page', $locale, ['slug' => $page['slug']]),
            ], $this->reader->liveSlugs('legal', $locale)),
            'consent' => $texts === [] ? null : [
                'titles' => array_column($texts, 'title'),
                'href' => SiteUrl::path('site.legal.consent', $locale),
            ],
        ]);
    }

    public function consent(Request $request, string $locale): Response
    {
        return Inertia::render('website/legal-consent', [
            ...$this->props->page($request, new Seo(
                title: Words::get('site.legal.consent_heading'),
                description: Words::get('site.legal.consent_intro'),
                canonical: SiteUrl::path('site.legal.consent', $locale),
                alternates: SiteAlternates::of('site.legal.consent'),
            )),
            'texts' => $this->consent->handle($locale),
        ]);
    }

    public function show(Request $request, string $locale, string $slug): Response
    {
        $page = $this->reader->page($slug, $locale);
        if ($page === null || $page['kind'] !== 'legal') {
            abort(404);
        }

        return Inertia::render('website/legal-page', [
            ...$this->props->page($request, new Seo(
                title: Seo::first($page['seo']['title'], $page['title']),
                description: Seo::first($page['seo']['description'], $page['summary']),
                canonical: SiteUrl::path('site.legal.page', $locale, ['slug' => $slug]),
                alternates: SiteAlternates::of('site.legal.page', ['slug' => $slug], $this->reader->alternates('legal', $slug)),
            )),
            'title' => $page['title'],
            'isDraft' => $page['draft'],
            'blocks' => $this->blocks->build($page['blocks'], UiPreferences::for($request)->lowData()),
        ]);
    }
}
