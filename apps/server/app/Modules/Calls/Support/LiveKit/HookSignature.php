<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use App\Core\Time\Clock;

/**
 * Does this notice come from our call server (plan-WP-16 decision 9)? Its token is signed with our key and names the SHA-256 of the
 * body as it came. The token of a patient is signed with the same key, so one without that claim is refused, whatever else it holds.
 */
final class HookSignature
{
    private const int MAX_AGE_SECONDS = 300;

    public function __construct(private readonly CallToken $tokens, private readonly Clock $clock) {}

    public function holds(#[\SensitiveParameter] string $token, string $body): bool
    {
        $claims = $this->tokens->read(preg_replace('/^Bearer /', '', $token) ?? '');
        $hash = $claims['sha256'] ?? null;
        if (! is_string($hash) || $hash === '' || isset($claims['video']['roomJoin'])) {
            return false;
        }
        $made = $claims['nbf'] ?? $claims['iat'] ?? null;

        return is_int($made) && $made >= $this->clock->now()->getTimestamp() - self::MAX_AGE_SECONDS
            && hash_equals(base64_encode(hash('sha256', $body, true)), $hash);
    }
}
