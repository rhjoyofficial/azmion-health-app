<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * The plain JSON calls of LiveKit 1.14 (Twirp), without a library (plan-WP-16 decision 5): rooms and recordings go the same way. Every
 * call has a short end: a job of a running call may last 30 seconds in all, and a person who waits for a token sees the answer at once.
 */
final readonly class Twirp
{
    public const int CONNECT_SECONDS = 2;

    public const int ANSWER_SECONDS = 5;

    public function __construct(private CallToken $tokens, private string $url) {}

    /**
     * @param  'RoomService'|'Egress'  $service
     * @param  array<string, mixed>  $body
     * @param  array<string, bool|string>  $grant
     * @param  list<string>  $fine  words of refusal the caller expects; the answer is null then
     * @return array<array-key, mixed>|null
     *
     * @throws CallServerAway every other refusal, and no answer; its `word` is the word of the server
     */
    public function ask(string $service, string $method, array $body, array $grant, array $fine = []): ?array
    {
        try {
            $answer = Http::connectTimeout(self::CONNECT_SECONDS)->timeout(self::ANSWER_SECONDS)->withToken($this->tokens->server($grant))
                ->acceptJson()->post("{$this->url}/twirp/livekit.{$service}/{$method}", $body);
        } catch (ConnectionException) {
            throw new CallServerAway("{$method}: no answer");
        }
        $said = $answer->json();
        if ($answer->ok() && is_array($said)) {
            return $said;
        }
        // The word of the server, never its sentence: that may hold the name of a room.
        $word = is_array($said) && is_string($said['code'] ?? null) ? $said['code'] : '';
        if ($word !== '' && in_array($word, $fine, true)) {
            return null;
        }
        throw new CallServerAway("{$method}: {$answer->status()} {$word}", $word);
    }

    /** @return list<array<array-key, mixed>> */
    public static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }
}
