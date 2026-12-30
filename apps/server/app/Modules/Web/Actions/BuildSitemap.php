<?php

declare(strict_types=1);

namespace App\Modules\Web\Actions;

use App\Core\Directory\PublicDoctorDirectory;
use App\Modules\Admin\Actions\ReadLiveCms;
use App\Modules\Education\Actions\ReadPublicVideos;
use App\Modules\Web\Support\SiteUrl;
use Generator;

/**
 * The text of /sitemap.xml (plan-WP-10 decision 13): every public page of the website in every enabled language, each with
 * the same page in the other languages, and for a CMS text the Dhaka day it went live (T3), never when it was last changed.
 *
 * The CMS and the doctors are read in pieces and only addresses are kept, so the reads do not grow with the texts. One file
 * may hold 50,000 addresses; the website has under 7,000 at a hundred times its size. A video stands in one language and has
 * no twin; the list of the videos has one, and stands here only in a language that has a video.
 */
final class BuildSitemap
{
    /** The fixed pages, each with the CMS page it shows, which has no address of its own. */
    private const array FIXED = [
        'site.home' => 'home',
        'site.services' => 'services',
        'site.faq' => null,
        'site.contact' => null,
        'site.emergency' => null,
        'site.blog' => null,
        'site.legal' => null,
        'site.legal.consent' => null,
        'site.doctors' => null,
    ];

    /** Where a CMS text of each kind is read. */
    private const array ROUTES = ['page' => 'site.page', 'post' => 'site.blog.post', 'legal' => 'site.legal.page'];

    public function __construct(
        private readonly ReadLiveCms $reader,
        private readonly PublicDoctorDirectory $doctors,
        private readonly ReadPublicVideos $videos,
    ) {}

    /** @param  list<string>  $locales  the enabled languages */
    public function handle(array $locales): string
    {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n";
        foreach ($this->addresses($locales) as $twins) {
            $xml .= self::entries($twins);
        }

        return $xml."</urlset>\n";
    }

    /**
     * One page after the other: each language in which it is live, with its full address and the day it went live there.
     *
     * @param  list<string>  $locales
     * @return Generator<int, array<string, array{href: string, day: string|null}>>
     */
    private function addresses(array $locales): Generator
    {
        $live = $this->live($locales);

        foreach (self::FIXED as $route => $slug) {
            $days = $slug === null ? [] : ($live['page'][$slug] ?? []);
            unset($live['page'][$slug ?? '']);
            yield self::twins($route, [], [...array_fill_keys($locales, null), ...$days]);
        }
        foreach (self::ROUTES as $kind => $route) {
            foreach ($live[$kind] ?? [] as $slug => $days) {
                // PHP makes a number of an array key that is all digits.
                yield self::twins($route, ['slug' => (string) $slug], $days);
            }
        }
        foreach ($this->doctors->publicIds() as $id) {
            yield self::twins('site.doctors.show', ['doctor' => $id], array_fill_keys($locales, null));
        }

        $videos = [];
        foreach ($locales as $locale) {
            $videos[$locale] = $this->videos->sitemapEntries($locale);
        }
        $videos = array_filter($videos);
        yield self::twins('site.videos', [], array_fill_keys(array_keys($videos), null));
        foreach ($videos as $locale => $entries) {
            foreach ($entries as $entry) {
                yield self::twins('site.videos.show', ['video' => $entry['id']], [$locale => $entry['publishedOn']]);
            }
        }
    }

    /**
     * @param  list<string>  $locales
     * @return array<string, array<array-key, array<string, string>>> kind => slug => language => day
     */
    private function live(array $locales): array
    {
        $live = [];
        foreach ($locales as $locale) {
            foreach ($this->reader->sitemapEntries($locale) as $entry) {
                $live[$entry['kind']][$entry['slug']][$locale] = $entry['published_on'];
            }
        }

        return $live;
    }

    /**
     * @param  array<string, string>  $parameters
     * @param  array<string, string|null>  $days  language => day
     * @return array<string, array{href: string, day: string|null}>
     */
    private static function twins(string $route, array $parameters, array $days): array
    {
        $twins = [];
        foreach ($days as $locale => $day) {
            $twins[$locale] = ['href' => SiteUrl::full($route, $locale, $parameters), 'day' => $day];
        }

        return $twins;
    }

    /** @param  array<string, array{href: string, day: string|null}>  $twins */
    private static function entries(array $twins): string
    {
        $links = '';
        foreach (count($twins) > 1 ? $twins : [] as $locale => $twin) {
            $links .= '<xhtml:link rel="alternate" hreflang="'.self::escape($locale).'" href="'.self::escape($twin['href']).'"/>';
        }

        $xml = '';
        foreach ($twins as $twin) {
            $day = $twin['day'] === null ? '' : '<lastmod>'.self::escape($twin['day']).'</lastmod>';
            $xml .= '<url><loc>'.self::escape($twin['href'])."</loc>{$day}{$links}</url>\n";
        }

        return $xml;
    }

    private static function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }
}
