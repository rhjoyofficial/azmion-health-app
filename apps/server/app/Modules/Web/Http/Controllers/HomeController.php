<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Ui\BrandTheme;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use App\Modules\Web\Actions\BuildHomePage;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SeoJson;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale} (site.home; WB-01, plan-WP-10 decision 18). BuildHomePage gathers the sections. */
final class HomeController
{
    public function __construct(private readonly BuildHomePage $build, private readonly SiteProps $props) {}

    public function __invoke(Request $request, string $locale): Response
    {
        $home = $this->build->handle($locale, UiPreferences::for($request)->lowData());
        $page = $this->props->page($request, new Seo(
            title: Seo::first($home['title'], Words::get('site.home.heading')),
            description: Seo::first($home['description']),
            canonical: SiteUrl::path('site.home', $locale),
            alternates: SiteAlternates::of('site.home'),
            image: $home['image'],
            structuredData: SeoJson::home(BrandTheme::for($request), $locale),
        ));

        return Inertia::render('website/home', [
            ...$page,
            ...$home['content'],
            'videosHref' => array_column($page['site']['menu'], 'href', 'labelKey')[SiteLinks::VIDEOS_WORD] ?? null,
        ]);
    }
}
