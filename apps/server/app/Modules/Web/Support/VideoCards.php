<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Modules\Education\Support\CoverPicture;
use App\Modules\Education\Support\ShowableVideo;

/**
 * Public health videos as the website shows them (types/site-videos.d.ts): for the list, "More videos" and the cards of the
 * home page. A picture is an address of the video, never the id of a file.
 *
 * @phpstan-import-type Card from ShowableVideo
 * @phpstan-import-type Picture from CoverPicture
 */
final class VideoCards
{
    public function __construct(private readonly CoverPicture $pictures) {}

    /**
     * @param  list<Card>  $videos
     * @return list<array{title: string, href: string, seconds: int, publishedOn: string, publisher: array{name: string, bmdcNumber: string|null}, topic: string|null, picture: Picture|null}>
     */
    public function of(array $videos, string $locale, bool $lowData): array
    {
        return array_map(fn (array $video): array => [
            'title' => $video['title'],
            'href' => SiteUrl::path('site.videos.show', $locale, ['video' => $video['id']]),
            'seconds' => $video['seconds'],
            'publishedOn' => $video['publishedOn'],
            'publisher' => $video['publisher'],
            'topic' => $video['topic']['name'] ?? null,
            'picture' => $this->picture($video['id'], $video['cover'], $lowData),
        ], $videos);
    }

    /**
     * @param  list<array{width: int, bytes: int}>  $cover  small to large
     * @return Picture|null
     */
    public function picture(string $videoId, array $cover, bool $lowData): ?array
    {
        return $this->pictures->of($cover, $lowData, fn (int $width): string => self::address($videoId, $width));
    }

    /**
     * The address of the largest copy, for a link preview.
     *
     * @param  list<array{width: int, bytes: int}>  $cover  small to large
     */
    public static function largest(string $videoId, array $cover): ?string
    {
        return $cover === [] ? null : self::address($videoId, $cover[count($cover) - 1]['width']);
    }

    private static function address(string $videoId, int $width): string
    {
        return (string) SiteUrl::other('public.video.cover', ['video' => $videoId, 'width' => $width]);
    }
}
