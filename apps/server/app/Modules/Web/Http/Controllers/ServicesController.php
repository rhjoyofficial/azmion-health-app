<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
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
 * GET /{locale}/services (site.services; WB-02, plan-WP-10 decision 20): the CMS page `services` as the introduction while
 * it is live, then every live service with its anchor. No price and no order: that is WP-22.
 */
final class ServicesController
{
    public function __construct(
        private readonly ReadLiveCms $reader,
        private readonly SiteBlocks $blocks,
        private readonly SiteProps $props,
    ) {}

    public function __invoke(Request $request, string $locale): Response
    {
        $page = $this->reader->page('services', $locale);
        // The reader looks in all page kinds; only the page of this name is the introduction.
        $intro = $page !== null && $page['kind'] === 'page' ? $page : null;
        $services = $this->reader->listLive('service', $locale);

        $lowData = UiPreferences::for($request)->lowData();
        $copies = $this->blocks->copies($lowData, $intro['blocks'] ?? [], ...array_column($services, 'blocks'));

        return Inertia::render('website/services', [
            ...$this->props->page($request, new Seo(
                title: Seo::first($intro['seo']['title'] ?? null, $intro['title'] ?? null, Words::get('site.services.heading')),
                description: Seo::first($intro['seo']['description'] ?? null, $intro['summary'] ?? null),
                canonical: SiteUrl::path('site.services', $locale),
                alternates: SiteAlternates::of('site.services'),
                image: SiteBlocks::largest(SiteBlocks::firstImage($intro['blocks'] ?? [])['fileId'] ?? null, $copies),
            )),
            'intro' => $intro === null ? null : [
                'title' => $intro['title'],
                'summary' => $intro['summary'],
                'blocks' => $this->blocks->build($intro['blocks'], $lowData, $copies),
            ],
            'services' => array_map(fn (array $service): array => [
                'slug' => $service['slug'],
                'title' => $service['title'],
                'summary' => $service['summary'],
                'blocks' => $this->blocks->build($service['blocks'], $lowData, $copies),
            ], $services),
        ]);
    }
}
