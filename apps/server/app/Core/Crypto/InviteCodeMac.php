<?php

declare(strict_types=1);

namespace App\Core\Crypto;

use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * HMAC-SHA256 of the 6-digit code an inviter passes on by voice (plan-WP-08 decision 14), the OtpMac pattern: keyed by
 * BLIND_INDEX_KEY with the purpose `invite_code` mixed in, over (invitation id, code). Raw 32 bytes, the
 * `account_invitations.invite_code_hash` bytea column. A copy of the table cannot be matched against the million codes
 * without the key, and the same code on two invitations gives two hashes. Only Core\Crypto computes HMACs.
 */
final class InviteCodeMac
{
    private const string PURPOSE = 'invite_code';

    /** Raw 32 bytes. */
    public static function of(string $invitationId, string $code): string
    {
        if (! Str::isUuid($invitationId) || preg_match('/\A\d{6}\z/', $code) !== 1) {
            throw new InvalidArgumentException('an invite code is six digits on an invitation id');
        }
        $key = config('core.blind_index.key');
        if (! is_string($key) || strlen($key) < 32) {
            throw new RuntimeException('BLIND_INDEX_KEY is missing or shorter than 32 characters.');
        }

        return hash_hmac('sha256', self::PURPOSE."\x1f".strtolower($invitationId)."\x1f".$code, $key, true);
    }

    /** True only for the right six digits; compared in constant time. */
    public static function matches(string $invitationId, string $code, ?string $stored): bool
    {
        if ($stored === null || preg_match('/\A\d{6}\z/', $code) !== 1) {
            return false;
        }

        return hash_equals($stored, self::of($invitationId, $code));
    }

    /** A new code: six digits from a secure source, leading zeros kept. */
    public static function newCode(): string
    {
        return str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    }
}
