<?php

declare(strict_types=1);

namespace App\Modules\Web\Actions;

use App\Core\Directory\DoctorCard;
use App\Core\Directory\DoctorFilters;
use App\Core\Directory\PublicDoctorDirectory;
use App\Core\Settings\SettingsService;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Web\Settings\StoreAddress;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteBlocks;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SitePostCards;
use App\Modules\Web\Support\SiteUrl;
use Carbon\CarbonImmutable;

/**
 * Everything on the home page but its frame (SiteHomePageProps in types/site-pages.d.ts; WB-01, plan-WP-10 decision 18).
 * The order of the sections is the page's; each is fed from data and is null or empty when there is none. Four counts are
 * settings; 0 hides the section and asks nothing. At most seven queries here (the menu's three make ten), plus the
 * doctor contract's own.
 */
final class BuildHomePage
{
    /** A drawn line of three steps (WB-01); an editor's longer list goes on, on its own page. */
    private const int STEPS = 3;

    public function __construct(
        private readonly ReadLiveCms $reader,
        private readonly PublicDoctorDirectory $doctors,
        private readonly SettingsService $settings,
        private readonly SiteBlocks $blocks,
        private readonly SitePostCards $cards,
    ) {}

    /**
     * The props of the page, and what its head takes from the page `home`.
     *
     * @return array{content: array<string, mixed>, title: string|null, description: string|null, image: string|null}
     */
    public function handle(string $locale, bool $lowData): array
    {
        $home = $this->page('home', $locale);
        $photo = $home === null ? null : SiteBlocks::firstImage($home['blocks']);
        $posts = $this->posts($locale);
        // The photo of the hero and the pictures of the posts, together.
        $copies = $this->blocks->copiesOf([$photo['fileId'] ?? null, ...array_column($posts, 'image_file_id')]);
        $picture = $photo === null ? null : $this->blocks->picture($photo['fileId'], $lowData, $copies);

        return [
            'content' => [
                'hero' => $home === null ? null : [
                    'headline' => $home['title'],
                    'subline' => $home['summary'],
                    'picture' => $picture === null ? null : [...$picture, 'alt' => $photo['alt']],
                ],
                'actions' => ['findDoctor' => SiteUrl::path('site.doctors', $locale), 'seeDoctorNow' => SiteLinks::seeDoctorNow()],
                'howItWorks' => $this->howItWorks($locale),
                'services' => $this->services($locale),
                'doctors' => $this->doctors($locale),
                'perks' => $this->perks($locale),
                'questions' => $this->questions($locale),
                // HomeController puts the link of the menu here: one question to the videos for all their links (decision 24).
                'videosHref' => null,
                'apps' => [
                    'android' => StoreAddress::link('apps.android_store_url', $this->settings->string('apps.android_store_url')),
                    'ios' => StoreAddress::link('apps.ios_store_url', $this->settings->string('apps.ios_store_url')),
                ],
                'posts' => $posts === [] ? null : [
                    'items' => $this->cards->of($posts, $locale, $lowData, $copies),
                    'href' => SiteUrl::path('site.blog', $locale),
                ],
            ],
            'title' => $home === null ? null : Seo::first($home['seo']['title'], $home['title']),
            'description' => $home === null ? null : Seo::first($home['seo']['description'], $home['summary']),
            'image' => SiteBlocks::largest($photo['fileId'] ?? null, $copies),
        ];
    }

    /** @return array{steps: list<string>, href: string}|null */
    private function howItWorks(string $locale): ?array
    {
        $page = $this->page('how-it-works', $locale);
        $steps = $page === null ? [] : SiteBlocks::firstList($page['blocks'], self::STEPS);

        return $steps === [] ? null : ['steps' => $steps, 'href' => SiteUrl::path('site.page', $locale, ['slug' => 'how-it-works'])];
    }

    /** @return array{items: list<array{title: string, summary: string|null, href: string}>, href: string}|null */
    private function services(string $locale): ?array
    {
        $most = $this->settings->int('site.home_services');
        $services = $most < 1 ? [] : $this->reader->listLive('service', $locale, $most);
        $href = SiteUrl::path('site.services', $locale);

        return $services === [] ? null : [
            'items' => array_map(fn (array $service): array => [
                'title' => $service['title'], 'summary' => $service['summary'], 'href' => "{$href}#{$service['slug']}",
            ], $services),
            'href' => $href,
        ];
    }

    /** @return list<array{doctor: array<string, mixed>, href: string}> */
    private function doctors(string $locale): array
    {
        $most = $this->settings->int('site.home_doctors');
        if ($most < 1) {
            return [];
        }

        return array_map(fn (DoctorCard $card): array => [
            'doctor' => $card->toArray(),
            'href' => SiteUrl::path('site.doctors.show', $locale, ['doctor' => $card->id]),
        ], $this->doctors->list(new DoctorFilters, $locale, null, $most)->items);
    }

    /** @return array{title: string, summary: string|null, href: string}|null */
    private function perks(string $locale): ?array
    {
        $page = $this->page('perks', $locale);

        return $page === null ? null : [
            'title' => $page['title'], 'summary' => $page['summary'], 'href' => SiteUrl::path('site.page', $locale, ['slug' => 'perks']),
        ];
    }

    /** @return array{items: list<array{question: string, answer: list<array<string, mixed>>}>, href: string}|null */
    private function questions(string $locale): ?array
    {
        $most = $this->settings->int('site.home_questions');
        $topic = $most < 1 ? null : ($this->reader->listLive('faq', $locale, 1, holding: 'faq')[0] ?? null);

        return $topic === null ? null : [
            'items' => array_slice(SiteBlocks::questions($topic['blocks']), 0, $most),
            'href' => SiteUrl::path('site.faq', $locale),
        ];
    }

    /** @return list<array{slug: string, locale: string, title: string, summary: string|null, live_at: CarbonImmutable, image_file_id?: string|null}> */
    private function posts(string $locale): array
    {
        $most = $this->settings->int('site.home_posts');

        return $most < 1 ? [] : $this->reader->posts($locale, null, $most, withImage: true)['data'];
    }

    /**
     * A live text of kind `page` (the reader looks in all page kinds).
     *
     * @return array{title: string, summary: string|null, blocks: list<array<string, mixed>>, seo: array{title: string|null, description: string|null}}|null
     */
    private function page(string $slug, string $locale): ?array
    {
        $page = $this->reader->page($slug, $locale);

        return $page === null || $page['kind'] !== 'page' ? null : [
            'title' => $page['title'], 'summary' => $page['summary'], 'blocks' => $page['blocks'], 'seo' => $page['seo'],
        ];
    }
}
