<?php

declare(strict_types=1);

namespace App\Modules\Web\Http\Controllers;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Core\Ui\BrandTheme;
use App\Core\Ui\UiPreferences;
use App\Core\Ui\Words;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Web\Http\Requests\BlogListRequest;
use App\Modules\Web\Support\Seo;
use App\Modules\Web\Support\SeoJson;
use App\Modules\Web\Support\SiteAlternates;
use App\Modules\Web\Support\SiteBlocks;
use App\Modules\Web\Support\SitePostCards;
use App\Modules\Web\Support\SiteProps;
use App\Modules\Web\Support\SiteRedirect;
use App\Modules\Web\Support\SiteUrl;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use InvalidArgumentException;

/**
 * GET /{locale}/blog (site.blog) and /{locale}/blog/{slug} (site.blog.post): WB-07 and WB-08, plan-WP-10 decision 22.
 * Newest first, one topic at a time. The brand is the publisher: no name of an author, no last change.
 */
final class BlogController
{
    public function __construct(
        private readonly ReadLiveCms $reader,
        private readonly SiteBlocks $blocks,
        private readonly SitePostCards $cards,
        private readonly SiteProps $props,
        private readonly SettingsService $settings,
    ) {}

    public function index(BlogListRequest $request, string $locale): Response|RedirectResponse
    {
        $topics = $this->reader->liveTopics($locale);
        $topic = $request->topic();
        // One answer for unknown, switched off, no live post here and crooked: nobody learns of a topic made for a coming post.
        if ($request->asksTopic() && ! self::holds($topics, $topic)) {
            abort(404);
        }

        $preferences = UiPreferences::for($request);
        $size = $this->settings->int('site.posts_per_page');
        $size = $preferences->lowData() ? min($size, $preferences->lowDataPageSize()) : $size;
        try {
            $list = $this->reader->posts($locale, $request->asksCursor() ? $request->cursor() : null, $size, $topic, withImage: true);
        } catch (InvalidArgumentException) {
            return SiteRedirect::toList('site.blog', $locale, ['topic' => $topic]);
        }

        $twins = $this->twins($preferences, $locale, $topic);
        // A list with any other parameter is no page for a search engine, and the bare list is the address that counts.
        $own = $request->isOwnAddress();

        return Inertia::render('website/blog', [
            ...$this->props->page($request, new Seo(
                title: Seo::first(self::nameOf($topics, $topic), Words::get('site.blog.heading')),
                description: Words::get('site.seo.blog_description'),
                canonical: self::address($locale, $own ? $topic : null),
                alternates: $own ? $twins : SiteAlternates::of('site.blog'),
                mayBeIndexed: $own,
            ), [...SiteAlternates::of('site.blog'), ...$twins]),
            'posts' => $this->cards->of($list['data'], $locale, $preferences->lowData()),
            'topics' => self::links($topics, $locale),
            'currentTopic' => $topic,
            'allHref' => self::address($locale),
            'olderHref' => $list['next_cursor'] === null ? null : self::address($locale, $topic, $list['next_cursor']),
            'newestHref' => $request->asksCursor() ? self::address($locale, $topic) : null,
        ]);
    }

    public function show(Request $request, string $locale, string $slug): Response
    {
        $post = $this->reader->post($slug, $locale, withTopics: true) ?? abort(404);
        $lowData = UiPreferences::for($request)->lowData();
        $copies = $this->blocks->copies($post['blocks']);
        $note = $this->settings->json('site.health_note_text');
        $day = DhakaTime::date($post['live_at']);
        $address = SiteUrl::path('site.blog.post', $locale, ['slug' => $slug]);
        $image = SiteBlocks::largest(SiteBlocks::firstImage($post['blocks'])['fileId'] ?? null, $copies);

        return Inertia::render('website/post', [
            ...$this->props->page($request, new Seo(
                title: Seo::first($post['seo']['title'], $post['title']),
                description: Seo::first($post['seo']['description'], $post['summary']),
                canonical: $address,
                alternates: SiteAlternates::of('site.blog.post', ['slug' => $slug], $this->reader->alternates('post', $slug)),
                ogType: 'article',
                image: $image,
                structuredData: SeoJson::post(BrandTheme::for($request), $locale, $post['title'], $day, $address, $image),
            )),
            'title' => $post['title'],
            'publishedOn' => $day,
            'topics' => self::links($post['topics'] ?? [], $locale),
            'blocks' => $this->blocks->build($post['blocks'], $lowData, $copies),
            'healthNote' => is_string($note[$locale] ?? null) ? $note[$locale] : '',
        ]);
    }

    /**
     * The same list in the other language: with the topic while that language has a live post of it (one more read), else no
     * twin; the language link then opens the bare list there.
     *
     * @return array<string, string>
     */
    private function twins(UiPreferences $preferences, string $locale, ?string $topic): array
    {
        if ($topic === null) {
            return SiteAlternates::of('site.blog');
        }

        $live = array_filter(
            $preferences->locales(),
            fn (string $language): bool => $language === $locale || self::holds($this->reader->liveTopics($language), $topic),
        );

        return SiteAlternates::of('site.blog', ['topic' => $topic], array_values($live));
    }

    private static function address(string $locale, ?string $topic = null, ?string $cursor = null): string
    {
        return SiteUrl::path('site.blog', $locale, array_filter(['topic' => $topic, 'cursor' => $cursor], is_string(...)));
    }

    /**
     * @param  list<array{slug: string, name: string}>  $topics
     * @return list<array{slug: string, name: string, href: string}>
     */
    private static function links(array $topics, string $locale): array
    {
        return array_map(fn (array $topic): array => [
            'slug' => $topic['slug'], 'name' => $topic['name'], 'href' => self::address($locale, $topic['slug']),
        ], $topics);
    }

    /** @param  list<array{slug: string, name: string}>  $topics */
    private static function holds(array $topics, ?string $slug): bool
    {
        return in_array($slug, array_column($topics, 'slug'), true);
    }

    /** @param  list<array{slug: string, name: string}>  $topics */
    private static function nameOf(array $topics, ?string $slug): ?string
    {
        return $slug === null ? null : (array_column($topics, 'name', 'slug')[$slug] ?? null);
    }
}
