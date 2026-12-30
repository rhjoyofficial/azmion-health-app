<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use InvalidArgumentException;
use RuntimeException;

/**
 * Blind index for an encrypted value (spec/02 section 1 "Sensitive text"): the `*_hash bytea` column next to a
 * `*_enc` column, so the app can find a row by equality (phone, NID) without the database ever holding the
 * plain value. HMAC-SHA256 with its own key BLIND_INDEX_KEY: not the app key (which decrypts the `*_enc`
 * columns) and not the audit key, so one leaked key never opens the other two.
 *
 * The purpose is mixed into the MAC, so the phone hash of "8801711000000" never equals a NID hash of the same
 * digits, and a hash copied from one column cannot be matched in another.
 *
 * Callers pass an already normalised value (E.164 phone, digits-only NID). Normalising is the caller's job
 * (phone: WP-07 sign-in), because the same person must always produce the same hash.
 *
 * Key rotation means re-hashing every row from its decrypted `*_enc` value: an ops task, not done here.
 */
final class BlindIndex
{
    public const string PHONE = 'phone';

    public const string NID = 'nid';

    /** The address of a mail in `message_logs`. */
    public const string MAIL = 'mail';

    /** What a notice is about, in a key that says only "told already" (NoticeKeys, plan-WP-15 decision 3). */
    public const string NOTICE = 'notice';

    /** The proof beside a number of the alarm that a code was typed there (plan-WP-15 decision 34). */
    public const string ALARM_PHONE = 'alarm_phone';

    private const array PURPOSES = [self::PHONE, self::NID, self::NOTICE, self::MAIL, self::ALARM_PHONE];

    /** Raw 32-byte MAC, ready for a bytea column. */
    public static function of(string $purpose, string $value): string
    {
        if (! in_array($purpose, self::PURPOSES, true)) {
            throw new InvalidArgumentException("Unknown blind index purpose [{$purpose}].");
        }

        if ($value === '') {
            throw new InvalidArgumentException('A blind index needs a value; store NULL instead of hashing an empty one.');
        }

        return hash_hmac('sha256', $purpose."\x1f".$value, self::key(), true);
    }

    private static function key(): string
    {
        $key = config('core.blind_index.key');

        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('BLIND_INDEX_KEY is missing or shorter than 32 characters.');
        }

        return $key;
    }
}
