<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Foundation\ViteException;
use Illuminate\Support\Facades\Vite;

/**
 * The word files a page of the website is going to load, named in its head, so that a phone asks for them together with the
 * scripts and not one round later, when the scripts have run (NFR-03). A hint only: the page asks for the same files itself
 * (kit/i18n/messages.ts), so a file this class cannot name costs that round and nothing else.
 */
final class EarlyWords
{
    /** The one list of these files; kit/i18n/surfaces.ts reads it too. */
    private const string LIST = 'js/kit/i18n/site-words.json';

    /** @return list<string> the addresses in the build, only of the language of the page */
    public static function forSite(string $locale): array
    {
        // The dev server has no built files.
        if (Vite::isRunningHot()) {
            return [];
        }

        return array_values(array_filter(array_map(
            fn (string $name): string => self::address("lang/json/{$name}/{$locale}.json"),
            self::names(),
        )));
    }

    /** @return list<string> */
    private static function names(): array
    {
        $list = resource_path(self::LIST);
        $names = is_file($list) ? json_decode((string) file_get_contents($list), true) : null;

        return is_array($names) ? array_values(array_filter($names, is_string(...))) : [];
    }

    private static function address(string $file): string
    {
        try {
            return Vite::asset($file);
        } catch (ViteException) {
            return '';
        }
    }
}
