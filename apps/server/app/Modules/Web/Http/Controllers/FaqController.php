<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Ui\Words;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SeoJson;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteBlocks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * GET /{locale}/faq (site.faq; WB-06, plan-WP-10 decision 21): each live `faq` entry that holds a question is a topic. All
 * questions stand on the page and the search runs in the browser, so nothing a visitor types comes here.
 */
final class FaqController
{
    public function __construct(private readonly ReadLiveCms $reader, private readonly SiteProps $props) {}

    public function __invoke(Request $request, string $locale): Response
    {
        $topics = array_map(fn (array $entry): array => [
            'title' => $entry['title'],
            'questions' => SiteBlocks::questions($entry['blocks']),
        ], $this->reader->listLive('faq', $locale, holding: 'faq'));

        return Inertia::render('website/faq', [
            ...$this->props->page($request, new Seo(
                title: Words::get('site.faq.heading'),
                description: Words::get('site.seo.faq_description'),
                canonical: SiteUrl::path('site.faq', $locale),
                alternates: SiteAlternates::of('site.faq'),
                structuredData: SeoJson::faq(array_merge(...array_column($topics, 'questions'))),
            )),
            'topics' => $topics,
        ]);
    }
}
