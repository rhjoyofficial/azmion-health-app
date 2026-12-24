<?php

declare(strict_types=1);

namespace App\Modules\Vault\Http\Requests;

use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Http\Request;

/**
 * The part of a doctor's name somebody looks for (plan-WP-18 decision 40). It comes in a header, percent-encoded, because beside
 * the person's id in the address the name of a doctor says something about that person. It is never put into the request input:
 * what is there can reach the session and the logs.
 */
final class DoctorSearchWord
{
    private const string HEADER = 'X-Dorodi-Search';

    private const int SHORTEST = 2;

    private const int LONGEST = 60;

    /** @throws VaultProblem search_length, without the word */
    public static function of(Request $request): string
    {
        $sent = $request->header(self::HEADER);
        $sent = is_string($sent) ? $sent : '';
        $word = preg_match('/%(?![0-9A-Fa-f]{2})/', $sent) === 1 ? '' : rawurldecode($sent);
        $word = mb_check_encoding($word, 'UTF-8') && preg_match('/\p{Cc}/u', $word) === 0 ? trim((string) preg_replace('/\s+/u', ' ', $word)) : '';
        $length = mb_strlen($word);

        return $length >= self::SHORTEST && $length <= self::LONGEST ? $word
            : throw new VaultProblem('search_length', field: 'search', values: ['min' => self::SHORTEST, 'max' => self::LONGEST]);
    }
}
