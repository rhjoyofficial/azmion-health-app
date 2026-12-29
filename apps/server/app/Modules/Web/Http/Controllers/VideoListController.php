<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Http\InvalidListQuery;
use App\Core\Settings\SettingsService;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Web\Http\Requests\VideoListRequest;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SiteLinks;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteUrl;
use App\Modules\Web\Support\VideoCards;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;
use Inertia\Response;

/** GET /{locale}/videos (site.videos): the public health videos of one language, newest first (plan-WP-10 decision 24). */
final class VideoListController
{
    public function __construct(
        private readonly ReadPublicVideos $videos,
        private readonly VideoCards $cards,
        private readonly SettingsService $settings,
        private readonly SiteProps $props,
    ) {}

    public function __invoke(VideoListRequest $request, string $locale): Response|RedirectResponse
    {
        $preferences = UiPreferences::for($request);
        [$topic, $search] = [$request->topic(), $request->search()];
        $size = $this->settings->int('site.videos_per_page');
        try {
            $list = $this->videos->list($locale, $topic, $search, $request->cursor(), $preferences->lowData() ? min($size, $preferences->lowDataPageSize()) : $size);
        } catch (InvalidListQuery) {
            // Its own answer keeps a message in a session and goes back to the Referer; the website has neither.
            return $request->toFirstPage();
        }

        // A list without a video in it is empty only when no search made it so; a search is asked about once more.
        $empty = $list['videos'] === [] && $request->topics() === [] && ($search === null || ! $this->videos->any($locale));
        $other = $locale === 'bn' ? 'en' : 'bn';
        $otherHref = in_array($other, $preferences->locales(), true) && $this->videos->any($other) ? SiteUrl::path('site.videos', $other) : null;
        $own = $request->isOwnAddress();
        $note = $this->settings->json('videos.disclaimer_text');

        return Inertia::render('website/videos', [
            ...$this->props->page($request, new Seo(
                title: Seo::first($this->topicName($request, $topic), Words::get('nav.patient.videos')),
                description: Words::get('site_videos.intro'),
                canonical: SiteUrl::path('site.videos', $locale, $topic === null ? [] : ['topic' => $topic]),
                alternates: ! $own || $topic !== null || $empty || $otherHref === null ? [] : [$locale => SiteUrl::path('site.videos', $locale), $other => $otherHref],
                mayBeIndexed: $own && ! $empty,
            ), $otherHref === null ? [] : [$other => $otherHref]),
            'videos' => $this->cards->of($list['videos'], $locale, $preferences->lowData()),
            'topics' => $request->topics(),
            'filters' => ['q' => $search, 'topic' => $topic],
            'listHref' => SiteUrl::path('site.videos', $locale),
            'olderCursor' => $list['older'],
            'laterPage' => $request->cursor() !== null,
            'otherLanguageHref' => $otherHref,
            'blogHref' => SiteUrl::path('site.blog', $locale),
            'signedInHref' => SiteUrl::other(SiteLinks::VIDEOS_ROUTE),
            'healthNote' => is_string($note[$locale] ?? null) ? $note[$locale] : '',
            'empty' => $empty,
        ]);
    }

    private function topicName(VideoListRequest $request, ?string $topic): ?string
    {
        return $topic === null ? null : (array_column($request->topics(), 'name', 'key')[$topic] ?? null);
    }
}
