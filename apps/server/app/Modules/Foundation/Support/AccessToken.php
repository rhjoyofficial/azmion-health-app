<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Laravel\Sanctum\PersonalAccessToken;

/**
 * The app token model Sanctum uses (plan-WP-07 decision 28; registered in FoundationServiceProvider). It differs from
 * Sanctum's own in one thing: a token text is checked BEFORE the table is asked. Sanctum looks a token `<id>|<secret>`
 * up by the text before the bar as a bigint id, so `x|y` or a 24 digit id made PostgreSQL refuse the cast (22P02,
 * 22003): HTTP 500 and an error in the log for anyone, without signing in (verifier round 2, N4). Here such a text
 * is simply no token (null), which the guard and the refused-token answer turn into 401 `token_revoked`.
 */
final class AccessToken extends PersonalAccessToken
{
    /** The largest id a PostgreSQL bigint column holds. */
    private const string MAX_ID = '9223372036854775807';

    protected $table = 'personal_access_tokens';

    /**
     * @param  string  $token
     * @return static|null
     */
    public static function findToken($token)
    {
        return self::wellFormed($token) ? parent::findToken($token) : null;
    }

    /**
     * True when the text can be a token at all: `<id>|<secret>` with the id written as a plain positive whole number
     * (digits 0 to 9, no sign, no space, no leading zero) that fits a bigint, and a secret; or, without a bar, any
     * text that is not empty (looked up by its hash only, never as an id).
     */
    public static function wellFormed(mixed $token): bool
    {
        if (! is_string($token) || $token === '') {
            return false;
        }
        if (! str_contains($token, '|')) {
            return true;
        }

        [$id, $secret] = explode('|', $token, 2);

        return $secret !== ''
            && preg_match('/\A[1-9][0-9]{0,18}\z/', $id) === 1
            && (strlen($id) < strlen(self::MAX_ID) || strcmp($id, self::MAX_ID) <= 0);
    }
}
