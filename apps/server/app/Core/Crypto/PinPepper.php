<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use RuntimeException;

/**
 * HMAC-SHA256(user id | PIN, PIN_PEPPER_KEY), the value Foundation's PinHasher puts under argon2id (plan-WP-07
 * decision 11). It lives in Core\Crypto because only Core\Crypto and Core\Audit compute HMACs (architecture rule):
 * each keyed hash has its own key, kept outside the database.
 */
final class PinPepper
{
    public static function of(string $userId, string $pin): string
    {
        $pepper = config('hashing.pin_pepper_key');
        if (! is_string($pepper) || strlen($pepper) < 32) {
            throw new RuntimeException('PIN_PEPPER_KEY is missing or shorter than 32 characters.');
        }

        return hash_hmac('sha256', $userId.'|'.$pin, $pepper);
    }
}
