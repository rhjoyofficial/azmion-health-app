<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Support;

use App\Modules\Accounts\Actions\Family\CreateFamilyGroup;
use Normalizer;

/**
 * The names a family gets when nobody types one (plan-WP-08 decision 11): "{first name}'s family", and the plain "Family
 * group" of a family nobody is in any more, so that an erased person's first name does not stay on it (decision 33, R20).
 */
final class FamilyNames
{
    private const array LOCALES = ['bn', 'en'];

    /** What a word is made of: letters, their marks (vowel signs, hasanta), digits and the two joiners. */
    private const string LETTER = '[\p{L}\p{M}\p{N}\x{200C}\x{200D}]';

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

    /**
     * As whole words only: "Ali" is not in "Alim". In Bangla a vowel sign, a hasanta and a joiner belong to the word.
     *
     * @param  list<string>  $names  namesOf()
     */
    public static function mentions(string $text, array $names): bool
    {
        foreach ($names as $name) {
            if (self::contains($text, preg_quote(self::composed($name), '/'))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The text is or holds a family name nobody typed, whoever's first name stands in it.
     *
     * @param  string|null  $but  the display name of a person whose own made-up family name does not count
     */
    public static function holdsMadeUp(string $text, ?string $but = null): bool
    {
        if ($but !== null) {
            foreach (self::LOCALES as $locale) {
                $text = (string) preg_replace(self::whole(preg_quote(self::composed(self::madeUp($but, $locale)), '/')), '', self::composed($text));
            }
        }
        foreach (self::LOCALES as $locale) {
            [$before, $after] = explode('{name}', self::word('accounts.family.default_name', $locale)) + ['', ''];
            if (self::contains($text, preg_quote(self::composed($before), '/').'[^\s"]+'.preg_quote(self::composed($after), '/'))) {
                return true;
            }
        }

        return false;
    }

    private static function contains(string $text, string $pattern): bool
    {
        // A text that cannot be read may name the person: then it counts as naming them.
        return preg_match(self::whole($pattern), self::composed($text)) !== 0;
    }

    private static function whole(string $pattern): string
    {
        return '/(?<!'.self::LETTER.')'.$pattern.'(?!'.self::LETTER.')/u';
    }

    /** One spelling for letters that can be written in two ways (the Bangla letters with a dot below). */
    private static function composed(string $text): string
    {
        return Normalizer::normalize($text, Normalizer::FORM_C) ?: $text;
    }

    private static function word(string $key, ?string $locale): string
    {
        $text = __($key, [], $locale);

        return is_string($text) ? $text : $key;
    }
}
