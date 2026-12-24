<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Vite;

/**
 * The words and fonts a page of the website is going to load, named in its head, so that a phone asks for them together with
 * the scripts (NFR-03): the words else come one round after the scripts, and each font that comes after the text
 * makes the phone lay the whole page out once more. Hints only: the page asks for the same files itself
 * (kit/i18n/messages.ts, css/fonts.css), so a file this class cannot name costs time and nothing else.
 */
final class EarlyFiles
{
    /** The one list of the word files; kit/i18n/surfaces.ts reads it too. */
    private const string WORDS = 'js/kit/i18n/site-words.json';

    /** The font files every website page of a language uses: three weights in Bangla (css/app.css), one file in English. */
    private const array FONTS = [
        'bn' => [
            'hind-siliguri-bengali-400-normal', 'hind-siliguri-bengali-600-normal', 'hind-siliguri-bengali-700-normal',
            'hind-siliguri-latin-400-normal', 'hind-siliguri-latin-600-normal', 'hind-siliguri-latin-700-normal',
        ],
        'en' => ['inter-latin-wght-normal'],
    ];

    /** @return list<string> the addresses of the word files in the build, only of the language of the page */
    public static function words(string $locale): array
    {
        // The dev server has no built files.
        if (Vite::isRunningHot()) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (string $name): string => self::address("lang/json/{$name}/{$locale}.json"),
            self::wordFiles(),
        )));
    }

    /** @return list<string> the addresses of the fonts; none in low data, which goes without them */
    public static function fonts(string $locale, bool $lowData): array
    {
        if ($lowData || Vite::isRunningHot()) {
            return [];
        }

        // By their built names: the key of a font holds the folder of its package, with the version.
        $built = implode("\n", array_column(self::manifest(), 'file'));
        $found = array_map(
            fn (string $font): string => preg_match("#^assets/{$font}-[\\w-]{8}\\.woff2$#m", $built, $match) === 1 ? "/build/{$match[0]}" : '',
            self::FONTS[$locale] ?? [],
        );

        return array_values(array_filter($found));
    }

    /** @return list<string> */
    private static function wordFiles(): array
    {
        $names = self::json(resource_path(self::WORDS));

        return array_values(array_filter($names, is_string(...)));
    }

    private static function address(string $file): string
    {
        try {
            return Vite::asset($file);
        } catch (ViteException) {
            return '';
        }
    }

    /** @return array<array-key, mixed> */
    private static function manifest(): array
    {
        return self::json(public_path('build/manifest.json'));
    }

    /** @return array<array-key, mixed> */
    private static function json(string $path): array
    {
        $content = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($content) ? $content : [];
    }
}
