<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Crypto\RecoveryCodeHash;

/**
 * Recovery codes of an authenticator user (plan-WP-07 decision 14): 8 codes of 10 Crockford base32 characters (no I,
 * L, O, U), shown once grouped 5-5 (`7K2QD-M9XRT`). Only their keyed hashes are kept (RecoveryCodeHash), as a JSON
 * list inside the encrypted `user_two_factor.recovery_codes_enc`. Typing is forgiving the Crockford way: case, spaces
 * and dashes do not matter, and I/L read as 1, O as 0. A used code is removed by the caller under the
 * `user_two_factor` row lock (no-op UPDATE first), so it works once.
 */
final class RecoveryCodes
{
    public const int COUNT = 8;

    public const int LENGTH = 10;

    public const string ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /**
     * New codes for a user.
     *
     * @return array{plain: list<string>, stored: string} the codes to show once, and the JSON to encrypt and keep
     */
    public static function generate(string $userId): array
    {
        $plain = [];
        $hashes = [];
        while (count($plain) < self::COUNT) {
            $code = '';
            for ($i = 0; $i < self::LENGTH; $i++) {
                $code .= self::ALPHABET[random_int(0, 31)];
            }
            $hash = RecoveryCodeHash::of($userId, $code);
            if (in_array($hash, $hashes, true)) {
                continue;
            }
            $hashes[] = $hash;
            $plain[] = substr($code, 0, 5).'-'.substr($code, 5);
        }

        return ['plain' => $plain, 'stored' => self::encode($hashes)];
    }

    /** The typed code in its canonical form, or null when it cannot be a recovery code. */
    public static function normalise(string $typed): ?string
    {
        $code = strtr(strtoupper((string) preg_replace('/[\s-]+/', '', $typed)), ['I' => '1', 'L' => '1', 'O' => '0']);

        return preg_match('/^['.self::ALPHABET.']{'.self::LENGTH.'}$/D', $code) === 1 ? $code : null;
    }

    /**
     * The stored list without the typed code, or null when the code is not in it (wrong, or already used).
     * Compared with hash_equals against every entry.
     */
    public static function consume(?string $stored, string $userId, string $typed): ?string
    {
        $code = self::normalise($typed);
        $hashes = self::decode($stored);
        if ($code === null || $hashes === []) {
            return null;
        }

        $hash = RecoveryCodeHash::of($userId, $code);
        foreach ($hashes as $index => $candidate) {
            if (hash_equals($candidate, $hash)) {
                unset($hashes[$index]);

                return self::encode(array_values($hashes));
            }
        }

        return null;
    }

    /** How many unused codes are left. */
    public static function remaining(?string $stored): int
    {
        return count(self::decode($stored));
    }

    /** @return list<string> */
    private static function decode(?string $stored): array
    {
        if ($stored === null || $stored === '') {
            return [];
        }
        $list = json_decode($stored, true);

        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @param list<string> $hashes */
    private static function encode(array $hashes): string
    {
        return (string) json_encode($hashes);
    }
}
