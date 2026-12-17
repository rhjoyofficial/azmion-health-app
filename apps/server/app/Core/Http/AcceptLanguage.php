<?php

declare(strict_types=1);

namespace App\Core\Http;

use Symfony\Component\HttpFoundation\AcceptHeader;

/**
 * Picks the language of an API answer from the `Accept-Language` header (spec/05 1.3, plan-WP-07 decision 42;
 * verifier round 2, N6), among the languages on offer only.
 *
 * - The caller's order of preference decides: the q-values, then the order written. `en-US,en;q=0.9` is English.
 * - Only the language part of a tag counts: `bn-BD`, `bn_BD` and `BN` are Bangla. `eng` or `english` is no language
 *   we offer.
 * - `q=0` means "not this one": such a language is never picked while another is on offer.
 * - `*` means "any other": the server then answers in its default.
 * - No header, nothing we offer, a header that is not a language list, or one longer than MAX_LENGTH: the default.
 *
 * The header is split by Symfony's AcceptHeader (it never throws on a malformed value). Symfony's own
 * Request::getPreferredLanguage() is not used: it treats `q=0` as a wish and ignores `*`.
 */
final class AcceptLanguage
{
    /** Longer than any real client sends (a browser with 20 languages stays under 300); a longer header is not read. */
    public const int MAX_LENGTH = 1000;

    /**
     * @param  list<string>  $offered  the enabled languages, for example ['bn', 'en']
     * @param  string  $default  the language of an answer the caller expressed no usable wish for
     */
    public static function pick(?string $header, array $offered, string $default): string
    {
        if ($header === null || $header === '' || strlen($header) > self::MAX_LENGTH) {
            return $default;
        }

        $ranges = AcceptHeader::fromString($header)->all(); // the highest q first, then as written

        $refused = [];
        foreach ($ranges as $range) {
            if ($range->getQuality() <= 0) {
                $refused[] = self::language($range->getValue());
            }
        }
        // What the server may choose by itself: its default first, never a language the caller ruled out.
        $open = array_values(array_diff([$default, ...$offered], $refused));
        $ownChoice = $open[0] ?? $default;

        foreach ($ranges as $range) {
            $language = self::language($range->getValue());
            if ($range->getQuality() <= 0 || $language === null) {
                continue;
            }
            if ($language === '*') {
                return $ownChoice;
            }
            if (in_array($language, $offered, true)) {
                return $language;
            }
        }

        return $ownChoice;
    }

    /** The language part of a range in lower case (`en-US` is `en`), `*` as it is, null for anything else. */
    private static function language(string $range): ?string
    {
        if ($range === '*') {
            return '*';
        }

        return preg_match('/^([a-z]{2,8})(?:[-_][a-z0-9]{1,8})*$/i', $range, $match) === 1 ? strtolower($match[1]) : null;
    }
}
