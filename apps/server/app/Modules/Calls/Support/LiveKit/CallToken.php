<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use App\Core\Crypto\CallServerMac;
use App\Core\Time\Clock;
use RuntimeException;

/**
 * The tokens of the call server (plan-WP-16 decision 5): HS256, signed here. LiveKit grants a right that is left out, so every one is
 * named. `nbf` is the second the token was made: taking somebody out makes every token before that second worthless.
 *
 * A token holds no name: the identity is the id of the `call_participants` row.
 */
final class CallToken
{
    /**
     * No place is given for longer, whatever the setting says: the call server remembers who was taken out for `token_revocation.ttl`
     * (30 minutes), and a token that lived longer would let them in again. TokenLifeTest holds this, the setting and that file together.
     */
    public const int MAX_MINUTES = 20;

    /** A call of our own server to LiveKit takes a moment, never minutes. */
    private const int SERVER_SECONDS = 60;

    /** The clocks of two machines are never quite the same: how far a stamp of the other side may lie in the future. */
    private const int CLOCK_LEEWAY = 10;

    public function __construct(
        private readonly Clock $clock,
        private readonly string $key,
        #[\SensitiveParameter] private readonly string $secret,
    ) {
        if ($key === '' || $secret === '') {
            throw new RuntimeException('LIVEKIT_API_KEY and LIVEKIT_API_SECRET must be set: without them no call can be signed.');
        }
    }

    /** One place in one room for one person. */
    public function join(string $room, string $identity, CallRights $rights, int $minutes): string
    {
        return $this->sign([
            'sub' => $identity,
            'video' => [
                'room' => $room,
                'roomJoin' => true,
                'canPublish' => $rights->maySend,
                'canSubscribe' => $rights->mayHear,
                'canPublishSources' => $rights->sources(),
                'canPublishData' => false,
                'canUpdateOwnMetadata' => false,
                'canSubscribeMetrics' => false,
                'hidden' => false,
                'recorder' => false,
                'agent' => false,
                'roomCreate' => false,
                'roomList' => false,
                'roomAdmin' => false,
                'roomRecord' => false,
                'ingressAdmin' => false,
            ],
        ], max(1, min($minutes, self::MAX_MINUTES)) * 60);
    }

    /** @param  array<string, bool|string>  $grant  what our own server may ask for in this one call */
    public function server(array $grant): string
    {
        return $this->sign(['video' => $grant], self::SERVER_SECONDS);
    }

    /**
     * The claims of a token signed with our key, inside its time; null for everything else. Only HS256 is read, whatever the head says.
     *
     * @return array<array-key, mixed>|null
     */
    public function read(#[\SensitiveParameter] string $token): ?array
    {
        $parts = explode('.', $token);
        if (count($parts) !== 3 || ! hash_equals($this->signature("{$parts[0]}.{$parts[1]}"), $parts[2])) {
            return null;
        }
        $head = json_decode(self::decode($parts[0]), true);
        $claims = json_decode(self::decode($parts[1]), true);
        if (! is_array($head) || ($head['alg'] ?? null) !== 'HS256' || ! is_array($claims) || ($claims['iss'] ?? null) !== $this->key) {
            return null;
        }
        $now = $this->clock->now()->getTimestamp();
        $until = $claims['exp'] ?? null;
        $from = $claims['nbf'] ?? null;

        return is_int($until) && $until >= $now && ($from === null || (is_int($from) && $from <= $now + self::CLOCK_LEEWAY)) ? $claims : null;
    }

    /** @param  array<string, mixed>  $claims */
    private function sign(array $claims, int $seconds): string
    {
        $now = $this->clock->now()->getTimestamp();
        $body = self::encode((string) json_encode(['alg' => 'HS256', 'typ' => 'JWT'])).'.'
            .self::encode(json_encode(['iss' => $this->key, 'nbf' => $now, 'iat' => $now, 'exp' => $now + $seconds, ...$claims], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));

        return $body.'.'.$this->signature($body);
    }

    private function signature(string $body): string
    {
        return self::encode(CallServerMac::of($body, $this->secret));
    }

    private static function encode(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function decode(string $text): string
    {
        return (string) base64_decode(strtr($text, '-_', '+/'), true);
    }
}
