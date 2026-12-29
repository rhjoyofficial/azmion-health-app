<?php

declare(strict_types=1);

namespace App\Modules\Web\Support;

use App\Core\Ui\BrandTheme;

/**
 * The structured data of the website for Seo::$structuredData (plan-WP-10 decision 14): a small, honest set. The home page
 * says who runs the website, a post and a video what it is and when it was published, the FAQ page its questions. Never an author, a
 * last change, a rating, a doctor or a medical service: each would be a public claim. Seo sends it only while a search
 * engine may read the page.
 */
final class SeoJson
{
    private const array CONTEXT = ['@context' => 'https://schema.org'];

    /** The brand and the website, for the home page of one language. */
    public static function home(BrandTheme $brand, string $locale): string
    {
        $who = ['name' => $brand->name($locale), 'url' => SiteUrl::full('site.home', $locale)];

        return self::encode([
            [...self::CONTEXT, '@type' => 'Organization', ...$who, 'logo' => self::logo($brand)],
            [...self::CONTEXT, '@type' => 'WebSite', ...$who],
        ]);
    }

    /**
     * @param  string  $day  the Dhaka day of publishing, YYYY-MM-DD
     * @param  string  $path  the address of the post, from SiteUrl::path()
     * @param  string|null  $image  as given to Seo
     */
    public static function post(BrandTheme $brand, string $locale, string $headline, string $day, string $path, ?string $image): string
    {
        return self::encode([
            ...self::CONTEXT,
            '@type' => 'BlogPosting',
            'headline' => $headline,
            'datePublished' => $day,
            'image' => SiteUrl::file($image ?? Seo::DEFAULT_IMAGE),
            'url' => SiteUrl::absolute($path),
            'publisher' => ['@type' => 'Organization', 'name' => $brand->name($locale), 'logo' => self::logo($brand)],
        ]);
    }

    /**
     * What the page of a video shows, never the address of its file: that one dies after minutes.
     *
     * @param  string  $picture  the address of the cover, a path: a video without one is refused by every reader
     * @param  string  $day  the Dhaka day of publishing, YYYY-MM-DD
     */
    public static function video(string $title, string $description, string $picture, string $day, int $seconds): string
    {
        $length = implode('', array_map(
            fn (int $number, string $unit): string => $number > 0 ? $number.$unit : '',
            [intdiv($seconds, 3600), intdiv($seconds, 60) % 60, $seconds % 60],
            ['H', 'M', 'S'],
        ));

        return self::encode([
            ...self::CONTEXT,
            '@type' => 'VideoObject',
            'name' => $title,
            'description' => $description,
            'thumbnailUrl' => SiteUrl::file($picture),
            'uploadDate' => $day,
            'duration' => "PT{$length}",
        ]);
    }

    /**
     * The questions that have an answer, as plain words; null when there is none.
     *
     * @param  list<array{question: string, answer: list<array<string, mixed>>}>  $questions  from SiteBlocks::questions()
     */
    public static function faq(array $questions): ?string
    {
        $sent = [];
        foreach ($questions as $question) {
            $answer = trim(implode('', array_column($question['answer'], 'text')));
            if (trim($question['question']) !== '' && $answer !== '') {
                $sent[] = ['@type' => 'Question', 'name' => $question['question'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $answer]];
            }
        }

        return $sent === [] ? null : self::encode([...self::CONTEXT, '@type' => 'FAQPage', 'mainEntity' => $sent]);
    }

    /**
     * JSON the head can print as it is: no letter of a text can close the script block or an attribute.
     *
     * @param  array<array-key, mixed>  $data
     */
    public static function encode(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }

    /** The bundled mark is a path, an uploaded logo already a full address. */
    private static function logo(BrandTheme $brand): string
    {
        return str_starts_with($brand->logoUrl, '/') ? SiteUrl::file($brand->logoUrl) : $brand->logoUrl;
    }
}
