<?php

declare(strict_types=1);

namespace App\Modules\Vault\Support;

use Illuminate\Http\Request;
use Normalizer;

/**
 * The search word of a list: in the header `X-Dorodi-Search`, percent-encoded, never in the address, because it can name an
 * illness (plan-WP-18 decision 21). It is a value of its own and never becomes part of the request: ListQuery writes the
 * whole query into the address of the next page.
 */
final class SearchWord
{
    public const string HEADER = 'X-Dorodi-Search';

    public const int MIN = 2;

    public const int MAX = 60;

    /**
     * The word, or null when nobody searches.
     *
     * @throws VaultProblem `search_length` on the field `search`, without the word
     */
    public static function from(Request $request): ?string
    {
        $sent = (string) $request->headers->get(self::HEADER);
        $word = rawurldecode($sent);
        if (preg_match('/%(?![0-9A-Fa-f]{2})/', $sent) === 1 || ! mb_check_encoding($word, 'UTF-8') || preg_match('/\p{Cc}/u', $word) === 1) {
            throw self::refused();
        }
        $word = (string) preg_replace('/^[\s\p{Z}]+|[\s\p{Z}]+$/u', '', $word);
        if ($word === '') {
            return null;
        }
        // Titles are stored in this form, and one Bangla letter can be typed in two ways.
        $word = Normalizer::normalize($word, Normalizer::FORM_C) ?: $word;

        return mb_strlen($word) >= self::MIN && mb_strlen($word) <= self::MAX ? $word : throw self::refused();
    }

    /** The word as the pattern of an ILIKE that finds it anywhere; its own signs mean nothing. */
    public static function pattern(string $word): string
    {
        return '%'.addcslashes($word, '\\%_').'%';
    }

    private static function refused(): VaultProblem
    {
        return new VaultProblem('search_length', 422, 'search', ['min' => self::MIN, 'max' => self::MAX]);
    }
}
