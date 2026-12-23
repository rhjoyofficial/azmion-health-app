<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Ui\UiPreferences;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteBlocks;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/{slug} (site.page): a live CMS entry of kind `page` (plan-WP-10 decision 17). An unknown word, a draft, a
 * text of tomorrow, an archived one, another kind and a page of the other language only are the one 404.
 */
final class CmsPageController
{
    /** The page the home page shows: one address for one text. (`services` never comes here: site.services answers first.) */
    private const string HOME = 'home';

    /** The page that carries the doctor sign-up of WP-11 (decision 29). */
    private const string FOR_DOCTORS = 'for-doctors';

    public function __construct(
        private readonly ReadLiveCms $reader,
        private readonly SiteBlocks $blocks,
        private readonly SiteProps $props,
    ) {}

    public function __invoke(Request $request, string $locale, string $slug): Response
    {
        $page = $slug === self::HOME ? null : $this->reader->page($slug, $locale);
        if ($page === null || $page['kind'] !== 'page') {
            abort(404);
        }
        $lowData = UiPreferences::for($request)->lowData();
        $copies = $this->blocks->copies($lowData, $page['blocks']);

        return Inertia::render('website/cms-page', [
            ...$this->props->page($request, new Seo(
                title: Seo::first($page['seo']['title'], $page['title']),
                description: Seo::first($page['seo']['description'], $page['summary']),
                canonical: SiteUrl::path('site.page', $locale, ['slug' => $slug]),
                alternates: SiteAlternates::of('site.page', ['slug' => $slug], $this->reader->alternates('page', $slug)),
                image: SiteBlocks::largest(SiteBlocks::firstImage($page['blocks'])['fileId'] ?? null, $copies),
            )),
            'title' => $page['title'],
            'summary' => $page['summary'],
            'blocks' => $this->blocks->build($page['blocks'], $lowData, $copies),
            'doctorSignUpHref' => $slug === self::FOR_DOCTORS ? SiteLinks::doctorSignUp() : null,
        ]);
    }
}
