<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Time\DhakaTime;
use Carbon\CarbonImmutable;

/**
 * Posts of a list as the website shows them (SitePostCard in types/site-pages.d.ts), for the blog and the home page: the
 * Dhaka day of publishing and never the time, the first picture and never the text.
 */
final class SitePostCards
{
    public function __construct(private readonly SiteBlocks $blocks) {}

    /**
     * @param  list<array{slug: string, locale: string, title: string, summary: string|null, live_at: CarbonImmutable, image_file_id?: string|null}>  $posts  rows of ReadLiveCms::posts(withImage)
     * @param  array<string, array{width: int|null, height: int|null, bytes: int, copies: list<array{width: int, bytes: int}>}>|null  $copies  from SiteBlocks::copiesOf(); null: looked up here, for all posts in one query
     * @return list<array{title: string, summary: string|null, href: string, publishedOn: string, picture: array{url: string, copies: list<array{url: string, width: int}>}|null}>
     */
    public function of(array $posts, string $locale, bool $lowData, ?array $copies = null): array
    {
        $copies ??= $this->blocks->copiesOf(array_column($posts, 'image_file_id'));

        return array_map(fn (array $post): array => [
            'title' => $post['title'],
            'summary' => $post['summary'],
            'href' => SiteUrl::path('site.blog.post', $locale, ['slug' => $post['slug']]),
            'publishedOn' => DhakaTime::date($post['live_at']),
            'picture' => isset($post['image_file_id']) ? $this->blocks->picture($post['image_file_id'], $lowData, $copies) : null,
        ], $posts);
    }
}
