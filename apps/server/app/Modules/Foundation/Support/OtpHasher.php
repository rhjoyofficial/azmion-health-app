<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Support;

use App\Core\Crypto\OtpMac;

/**
 * One-time codes (plan-WP-07 decision 5): 6 digits from random_int, stored only as the keyed hash of (row id, code),
 * compared in constant time. The code row id is part of the hash, so the row id is chosen before the hash is made.
 */
final class OtpHasher
{
    public function generate(): string
    {
        return str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
    }

    public function hash(string $codeId, string $code): string
    {
        return OtpMac::of($codeId, $code);
    }

    public function check(string $codeId, string $code, string $stored): bool
    {
        return hash_equals($stored, $this->hash($codeId, $code));
    }
}
