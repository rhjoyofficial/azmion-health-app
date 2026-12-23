<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;

/**
 * The names a family gets when nobody types one (plan-WP-08 decision 11): "{first name}'s family", and the plain "Family
 * group" of a family nobody is in any more, so that an erased person's first name does not stay on it (decision 33, R20).
 */
final class FamilyNames
{
    private const array LOCALES = ['bn', 'en'];

    /** @param  string|null  $locale  null: the language of the request */
    public static function madeUp(string $displayName, ?string $locale = null): string
    {
        $first = explode(' ', trim($displayName))[0];
        $words = self::word('accounts.family.default_name', $locale);
        $around = mb_strlen(str_replace('{name}', '', $words));

        return str_replace('{name}', mb_substr($first, 0, CreateFamilyGroup::NAME_MAX - $around), $words);
    }

    public static function plain(?string $locale = null): string
    {
        return self::word('accounts.family.title', $locale);
    }

    /**
     * Every text by which a family name or a notice names this person: the whole name, and the made-up family name in
     * each language.
     *
     * @return list<string>
     */
    public static function namesOf(string $displayName): array
    {
        $names = array_map(fn (string $locale): string => self::madeUp($displayName, $locale), self::LOCALES);

        return array_values(array_filter([trim($displayName), ...$names], fn (string $name): bool => $name !== ''));
    }

    /** @param  list<string>  $names  namesOf() */
    public static function mentions(string $text, array $names): bool
    {
        foreach ($names as $name) {
            if (str_contains($text, $name)) {
                return true;
            }
        }

        return false;
    }

    private static function word(string $key, ?string $locale): string
    {
        $text = __($key, [], $locale);

        return is_string($text) ? $text : $key;
    }
}
