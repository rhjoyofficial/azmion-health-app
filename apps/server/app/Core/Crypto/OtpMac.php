<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use RuntimeException;

/**
 * HMAC-SHA256 of a one-time code (plan-WP-07 decision 5): keyed by the blind index key BLIND_INDEX_KEY with the
 * purpose `otp` mixed in, over (code row id, code). A copy of `otp_codes` cannot be matched against the 1,000,000
 * possible codes without the key, and the same code on two rows gives two hashes. It lives in Core\Crypto because only
 * Core\Crypto and Core\Audit compute HMACs (architecture rule); Foundation's OtpHasher calls it.
 */
final class OtpMac
{
    private const string PURPOSE = 'otp';

    /** Lowercase hex, 64 characters (the `otp_codes.code_hash` text column). */
    public static function of(string $codeId, string $code): string
    {
        $key = config('core.blind_index.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('BLIND_INDEX_KEY is missing or shorter than 32 characters.');
        }

        return hash_hmac('sha256', self::PURPOSE."\x1f".$codeId."\x1f".$code, $key);
    }
}
