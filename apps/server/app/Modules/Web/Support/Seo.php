<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use InvalidArgumentException;

/**
 * The head of one website page as its controller knows it (plan-WP-10 decisions 11, 12 and 14). SiteProps turns it into
 * the prop `seo`; views/site/head.blade.php prints that prop on the first load.
 *
 *   new Seo(
 *       title: Seo::first($page['seo']['title'], $page['title']),          // without the brand name, which the head adds
 *       description: Seo::first($page['seo']['description'], $page['summary'], __('site....')),
 *       canonical: SiteUrl::path('site.page', $locale, ['slug' => $slug]), // never with a filter or a cursor
 *       alternates: ['bn' => '/bn/about', 'en' => '/en/about'],            // each language in which this address is live
 *   )
 *
 * Nothing a visitor typed goes in here. On a doctor's page the title and description hold the name, the first
 * speciality and built-in words only: copies of a head stay with other companies after a doctor has left.
 */
final readonly class Seo
{
    public const string DEFAULT_IMAGE = '/brand/og-default.png';

    private const array TYPES = ['website', 'article', 'video.other'];

    /**
     * @param  array<string, string>  $alternates  language => path, this language with it; sent only when two enabled ones are live
     * @param  bool  $mayBeIndexed  the page's own answer: false for a list opened with a filter or a cursor
     * @param  string|null  $image  path of the largest copy of the first picture; never a doctor's photo
     * @param  string|null  $structuredData  the text SeoJson made
     *
     * @throws InvalidArgumentException when a value is not safe to print or the title is blank
     */
    public function __construct(
        public string $title,
        public string $description = '',
        public ?string $canonical = null,
        public array $alternates = [],
        public bool $mayBeIndexed = true,
        public string $ogType = 'website',
        public ?string $image = null,
        public ?string $structuredData = null,
    ) {
        if (trim($title) === '') {
            throw new InvalidArgumentException('Seo: a page has a title.');
        }
        if (! in_array($ogType, self::TYPES, true)) {
            throw new InvalidArgumentException('Seo: ogType is one of '.implode(', ', self::TYPES).'.');
        }
        if ($image !== null && preg_match('~\A/(?!/)[^\s\\\\]*\z~', $image) !== 1) {
            throw new InvalidArgumentException('Seo: the picture is a path of this website.');
        }
        // The head prints this one text unescaped, so it may not be able to close its script block.
        if ($structuredData !== null && (str_contains($structuredData, '<') || ! json_validate($structuredData))) {
            throw new InvalidArgumentException('Seo: structured data is JSON made by SeoJson, without "<".');
        }
    }

    /** The first text that is not blank, trimmed: the editor's own, else the page's, else built-in words. */
    public static function first(?string ...$texts): string
    {
        foreach ($texts as $text) {
            if ($text !== null && trim($text) !== '') {
                return trim($text);
            }
        }

        return '';
    }

    /**
     * SiteSeo of types/site-pages.d.ts, with full addresses.
     *
     * @param  list<string>  $locales  the enabled languages
     * @param  bool  $siteIsOpen  IndexingRule::allowed()
     * @return array{title: string, description: string, canonical: string|null, robots: string, alternates: list<array{locale: string, href: string}>, ogType: string, ogImage: string, structuredData: string|null}
     */
    public function toArray(array $locales, bool $siteIsOpen): array
    {
        $alternates = [];
        foreach ($locales as $locale) {
            if (isset($this->alternates[$locale])) {
                $alternates[] = ['locale' => $locale, 'href' => SiteUrl::absolute($this->alternates[$locale])];
            }
        }
        $indexed = $siteIsOpen && $this->mayBeIndexed;

        return [
            'title' => $this->title,
            'description' => self::first($this->description, $this->title),
            'canonical' => $this->canonical === null ? null : SiteUrl::absolute($this->canonical),
            'robots' => match (true) {
                $indexed => 'index, follow',
                $siteIsOpen => 'noindex, follow',
                default => 'noindex, nofollow',
            },
            'alternates' => count($alternates) > 1 ? $alternates : [],
            'ogType' => $this->ogType,
            'ogImage' => SiteUrl::file($this->image ?? self::DEFAULT_IMAGE),
            'structuredData' => $indexed ? $this->structuredData : null,
        ];
    }
}
