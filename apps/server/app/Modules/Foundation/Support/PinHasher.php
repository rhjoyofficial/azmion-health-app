<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Crypto\PinPepper;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

/**
 * The only place a PIN is hashed or checked (plan-WP-07 decision 11): argon2id over
 * HMAC-SHA256(user id | PIN, PIN_PEPPER_KEY) (`Core\Crypto\PinPepper`). The user id in the HMAC makes two people with the same PIN get
 * unrelated values; the pepper lives outside the database, so a copy of `users.pin_hash` cannot be searched
 * through the 1,000,000 six-digit PINs. The argon2 cost is config/hashing.php `argon` (lowered in phpunit.xml).
 */
final class PinHasher
{
    public function make(string $userId, string $pin): string
    {
        return Hash::driver('argon2id')->make(PinPepper::of($userId, $pin));
    }

    /** False for a missing hash, a wrong PIN, another user's hash, or a hash that is not argon2id. */
    public function check(string $userId, string $pin, ?string $hash): bool
    {
        if ($hash === null || $hash === '') {
            return false;
        }

        // Outside the try: a missing pepper is a setup fault and must surface, not read as a wrong PIN.
        $peppered = PinPepper::of($userId, $pin);

        try {
            return Hash::driver('argon2id')->check($peppered, $hash);
        } catch (RuntimeException) {
            // Laravel refuses to verify a hash of another algorithm ("does not use the Argon2id algorithm").
            return false;
        }
    }
}
