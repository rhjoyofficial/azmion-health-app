<?php

declare(strict_types=1);

namespace App\Core\Crypto;

/**
 * The signature of a token for the call server (plan-WP-16 decision 5): HMAC-SHA256 with the secret we share with it, as a JWT with
 * HS256 wants it. It lives in Core\Crypto because only Core\Crypto and Core\Audit compute HMACs (architecture rule); CallToken calls it.
 */
final class CallServerMac
{
    /** Raw bytes, 32 of them. */
    public static function of(string $body, #[\SensitiveParameter] string $secret): string
    {
        return hash_hmac('sha256', $body, $secret, true);
    }
}
