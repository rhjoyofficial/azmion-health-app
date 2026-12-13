<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The only place a PIN is hashed or checked (plan-WP-07 decision 11): argon2id over
 * HMAC-SHA256(user id | PIN, PIN_PEPPER_KEY). The user id in the HMAC makes two people with the same PIN get
 * unrelated values; the pepper lives outside the database, so a copy of `users.pin_hash` cannot be searched
 * through the 1,000,000 six-digit PINs. The argon2 cost is config/hashing.php `argon` (lowered in phpunit.xml).
 */
final class PinHasher
{
    public function make(string $userId, string $pin): string
    {
        return Hash::driver('argon2id')->make($this->peppered($userId, $pin));
    }

    /** False for a missing hash, a wrong PIN, another user's hash, or a hash that is not argon2id. */
    public function check(string $userId, string $pin, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            return false;
        }

        try {
            return Hash::driver('argon2id')->check($this->peppered($userId, $pin), $hash);
        } catch (RuntimeException) {
            // Laravel refuses to verify a hash of another algorithm ("does not use the Argon2id algorithm").
            return false;
        }
    }

    private function peppered(string $userId, string $pin): string
    {
        $pepper = config('hashing.pin_pepper_key');
        if (! is_string($pepper) || strlen($pepper) < 32) {
            throw new RuntimeException('PIN_PEPPER_KEY is missing or shorter than 32 characters.');
        }

        return hash_hmac('sha256', $userId.'|'.$pin, $pepper);
    }
}
