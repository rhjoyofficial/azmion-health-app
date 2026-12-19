<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use RuntimeException;

/**
 * The stored form of one recovery code (plan-WP-07 decision 14): HMAC-SHA256 over (purpose, user id, normalised
 * code), keyed by BLIND_INDEX_KEY like the other look-up hashes, hex. The user id makes the same code of two people
 * hash differently; the key outside the database means a copy of `user_two_factor` cannot be searched through the
 * 32^10 codes. It lives in Core\Crypto because only Core\Crypto and Core\Audit compute HMACs (architecture rule).
 * Foundation's RecoveryCodes makes and checks the codes; this only hashes one.
 */
final class RecoveryCodeHash
{
    private const string PURPOSE = 'recovery_code';

    public static function of(string $userId, string $normalisedCode): string
    {
        $key = config('core.blind_index.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('BLIND_INDEX_KEY is missing or shorter than 32 characters.');
        }

        return hash_hmac('sha256', self::PURPOSE."\x1f".strtolower($userId)."\x1f".$normalisedCode, $key);
    }
}
