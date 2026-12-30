<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * CallServer over the plain JSON calls of LiveKit 1.14 (Twirp), without a library (plan-WP-16 decision 5). Every call has a short
 * end: a job of a running call may last 30 seconds in all, and a person who waits for a token sees the answer at once.
 */
final class LiveKitServer implements CallServer
{
    private const int CONNECT_SECONDS = 2;

    private const int ANSWER_SECONDS = 5;

    public function __construct(
        private readonly CallToken $tokens,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly string $url,
        private readonly string $metricsUrl,
    ) {}

    public function createRoom(string $room): void
    {
        // Both clocks from one setting (decision 18): `departure_timeout` is 20 seconds when nobody names it, and the room would be gone
        // before our look has seen who left.
        $empty = $this->settings->int('calls.room_empty_seconds');
        $this->ask('CreateRoom', [
            'name' => $room, 'empty_timeout' => $empty, 'departure_timeout' => $empty, 'max_participants' => $this->settings->int('calls.max_people'),
        ], ['roomCreate' => true]);
    }

    public function deleteRoom(string $room): void
    {
        $this->ask('DeleteRoom', ['room' => $room], ['roomCreate' => true], mayBeMissing: true);
    }

    public function look(string $room): ?RoomView
    {
        $found = $this->ask('ListRooms', ['names' => [$room]], ['roomList' => true]);
        // "No such room" and "nobody in it" look the same in the list of people, and they mean different things.
        if (self::rows($found['rooms'] ?? null) === []) {
            return null;
        }
        $answer = $this->ask('ListParticipants', ['room' => $room], ['roomAdmin' => true, 'room' => $room]);

        return new RoomView($room, array_values(array_filter(array_map($this->person(...), self::rows($answer['participants'] ?? null)))));
    }

    public function allow(string $room, string $identity, CallRights $rights): bool
    {
        return $this->ask('UpdateParticipant', ['room' => $room, 'identity' => $identity, 'permission' => [
            'can_publish' => $rights->maySend,
            'can_subscribe' => $rights->mayHear,
            'can_publish_sources' => array_map(strtoupper(...), $rights->sources()),
            'can_publish_data' => false,
            'can_update_metadata' => false,
            'hidden' => false,
        ]], ['roomAdmin' => true, 'room' => $room], mayBeMissing: true) !== null;
    }

    public function remove(string $room, string $identity): void
    {
        // Without this second a token younger than a minute would let the person in again (measured, decision 5).
        $this->ask('RemoveParticipant', ['room' => $room, 'identity' => $identity, 'revoke_token_ts' => (string) $this->clock->now()->getTimestamp()],
            ['roomAdmin' => true, 'room' => $room], mayBeMissing: true);
    }

    public function startedAt(): CarbonImmutable
    {
        try {
            $answer = Http::connectTimeout(self::CONNECT_SECONDS)->timeout(self::ANSWER_SECONDS)->get($this->metricsUrl);
        } catch (ConnectionException) {
            throw new CallServerAway('metrics: no answer');
        }
        if (! $answer->ok() || preg_match('/^process_start_time_seconds (\S+)$/m', $answer->body(), $found) !== 1 || ! is_numeric($found[1])) {
            throw new CallServerAway("metrics: {$answer->status()} without a start time");
        }

        return CarbonImmutable::createFromTimestampUTC((float) $found[1]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, bool|string>  $grant
     * @return array<array-key, mixed>|null null only when the server does not know the room or the person, and the caller allows that
     */
    private function ask(string $method, array $body, array $grant, bool $mayBeMissing = false): ?array
    {
        try {
            $answer = Http::connectTimeout(self::CONNECT_SECONDS)->timeout(self::ANSWER_SECONDS)->withToken($this->tokens->server($grant))
                ->acceptJson()->post("{$this->url}/twirp/livekit.RoomService/{$method}", $body);
        } catch (ConnectionException) {
            throw new CallServerAway("{$method}: no answer");
        }
        if ($mayBeMissing && $answer->status() === 404 && $answer->json('code') === 'not_found') {
            return null;
        }
        $said = $answer->json();
        if (! $answer->ok() || ! is_array($said)) {
            // The word of the server, never its sentence: that may hold the name of a room.
            $code = $answer->json('code');
            throw new CallServerAway("{$method}: {$answer->status()} ".(is_string($code) ? $code : ''));
        }

        return $said;
    }

    /** @param  array<array-key, mixed>  $row */
    private function person(array $row): ?PersonThere
    {
        // Somebody who is still knocking or has just gone holds no place.
        if (($row['state'] ?? 'JOINING') !== 'ACTIVE' || ! is_string($row['identity'] ?? null)) {
            return null;
        }
        $rights = is_array($row['permission'] ?? null) ? $row['permission'] : [];
        $sources = is_array($rights['can_publish_sources'] ?? null) ? $rights['can_publish_sources'] : [];
        $sends = [];
        foreach (self::rows($row['tracks'] ?? null) as $track) {
            if (($track['muted'] ?? false) !== true) {
                $sends[] = $track['source'] ?? null;
            }
        }
        // Milliseconds where the server has them; whole numbers of 64 bits come as text.
        $millis = is_numeric($row['joined_at_ms'] ?? null) ? (int) $row['joined_at_ms'] : 0;
        $seconds = is_numeric($row['joined_at'] ?? null) ? (int) $row['joined_at'] : 0;

        return new PersonThere(
            $row['identity'],
            $millis > 0 ? CarbonImmutable::createFromTimestampMsUTC($millis) : CarbonImmutable::createFromTimestampUTC($seconds),
            // No source named means every source: that is more than we ever give.
            new CallRights(($rights['can_publish'] ?? false) === true, ($rights['can_subscribe'] ?? false) === true, $sources === [] || in_array('CAMERA', $sources, true)),
            ($rights['hidden'] ?? false) === true,
            in_array('MICROPHONE', $sends, true),
            in_array('CAMERA', $sends, true),
        );
    }

    /** @return list<array<array-key, mixed>> */
    private static function rows(mixed $value): array
    {
        return is_array($value) ? array_values(array_filter($value, is_array(...))) : [];
    }
}
