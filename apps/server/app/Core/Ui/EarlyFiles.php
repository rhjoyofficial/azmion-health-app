<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Foundation\Vite as BuildFiles;
use Illuminate\Support\Facades\Vite;
use ReflectionMethod;
use Throwable;

/**
 * The words and fonts a page of the website is going to load, named in its head, so that a phone asks for them together with
 * the scripts (NFR-03): the words else come one round after the scripts, and each font that comes after the text
 * makes the phone lay the whole page out once more. Hints only: the page asks for the same files itself
 * (kit/i18n/messages.ts, css/fonts.css), so a file this class cannot name costs time and nothing else.
 */
final class EarlyFiles
{
    /** Where the pages and words of the other areas are found, a file of its own (resources/js/lib/other-areas.ts). */
    private const string OTHER_AREAS = 'resources/js/work-areas.ts';

    /** The one list of the word files; kit/i18n/surfaces.ts reads it too. */
    private const string WORDS = 'js/kit/i18n/site-words.json';

    /**
     * The font files EVERY website page of a language uses, so that no page loads more than without the hints. Bold Latin
     * letters stand on most pages in Bangla, not on all (the list of the doctors has none): they are not here.
     */
    private const array FONTS = [
        'bn' => [
            'hind-siliguri-bengali-400-normal', 'hind-siliguri-bengali-600-normal', 'hind-siliguri-bengali-700-normal',
            'hind-siliguri-latin-400-normal', 'hind-siliguri-latin-600-normal',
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

        // By their built names: the key of a font holds the folder of its package, with the version. The address then comes
        // from Vite, as that of the stylesheet does: another address would load the font twice.
        $found = array_map(function (string $font): string {
            foreach (self::manifest() as $key => $chunk) {
                $file = is_array($chunk) && is_string($chunk['file'] ?? null) ? $chunk['file'] : '';
                if (preg_match("#^assets/{$font}-[\\w-]{8}\\.woff2$#", $file) === 1) {
                    return self::address((string) $key);
                }
            }

            return '';
        }, self::FONTS[$locale] ?? []);

        return array_values(array_filter($found));
    }

    /** The address of the list of the other areas for a page that is not of the website; '' when it needs none. */
    public static function otherAreas(string $component): string
    {
        // The error page of every area needs the words of the website only (kit/i18n/surfaces.ts).
        return $component === 'error' || Vite::isRunningHot() ? '' : self::address(self::OTHER_AREAS);
    }

    /** The address of the pages and words of the area of this page (resources/js/areas); '' when the build does not name it. */
    public static function listOfArea(string $component): string
    {
        if ($component === 'error' || Vite::isRunningHot()) {
            return '';
        }
        // "patient/home", "shared/complaints/patient-one"; the two pages of an account in the frame of the website are a patient's.
        $area = match (true) {
            preg_match('#^(?:shared/[^/]+/)?(patient|console|admin)\b#', $component, $found) === 1 => $found[1],
            str_starts_with($component, 'website/') => 'patient',
            default => 'dev',
        };

        return self::address("resources/js/areas/{$area}.ts");
    }

    /** @return list<string> */
    private static function wordFiles(): array
    {
        $list = resource_path(self::WORDS);
        $names = is_file($list) ? json_decode((string) file_get_contents($list), true) : null;

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }

    private static function address(string $file): string
    {
        return isset(self::manifest()[$file]) ? Vite::asset($file) : '';
    }

    /**
     * The list of the build as Vite holds it since the scripts of this page were named: to read it again costs a millisecond,
     * and Vite has no public way to it.
     *
     * @return array<array-key, mixed>
     */
    private static function manifest(): array
    {
        try {
            $held = (new ReflectionMethod(BuildFiles::class, 'manifest'))->invoke(app(BuildFiles::class), 'build');
        } catch (Throwable) {
            return [];
        }

        return is_array($held) ? $held : [];
    }
}
