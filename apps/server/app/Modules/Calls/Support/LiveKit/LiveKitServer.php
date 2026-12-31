<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support\LiveKit;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/** CallServer over LiveKit 1.14. */
final class LiveKitServer implements CallServer
{
    private readonly Twirp $calls;

    public function __construct(
        CallToken $tokens,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        string $url,
        private readonly string $metricsUrl,
    ) {
        $this->calls = new Twirp($tokens, $url);
    }

    public function createRoom(string $room): void
    {
        // Both clocks from one setting (decision 18): `departure_timeout` is 20 seconds when nobody names it, and the room would be gone
        // before our look has seen who left.
        $empty = $this->settings->int('calls.room_empty_seconds');
        $this->calls->ask('RoomService', 'CreateRoom', [
            'name' => $room, 'empty_timeout' => $empty, 'departure_timeout' => $empty, 'max_participants' => $this->settings->int('calls.max_people'),
        ], ['roomCreate' => true]);
    }

    public function deleteRoom(string $room): void
    {
        $this->calls->ask('RoomService', 'DeleteRoom', ['room' => $room], ['roomCreate' => true], ['not_found']);
    }

    public function look(string $room): ?RoomView
    {
        $found = $this->calls->ask('RoomService', 'ListRooms', ['names' => [$room]], ['roomList' => true]);
        // "No such room" and "nobody in it" look the same in the list of people, and they mean different things.
        if (Twirp::rows($found['rooms'] ?? null) === []) {
            return null;
        }
        $answer = $this->calls->ask('RoomService', 'ListParticipants', ['room' => $room], ['roomAdmin' => true, 'room' => $room]);

        return new RoomView($room, array_values(array_filter(array_map($this->person(...), Twirp::rows($answer['participants'] ?? null)))));
    }

    public function allow(string $room, string $identity, CallRights $rights): bool
    {
        return $this->calls->ask('RoomService', 'UpdateParticipant', ['room' => $room, 'identity' => $identity, 'permission' => [
            'can_publish' => $rights->maySend,
            'can_subscribe' => $rights->mayHear,
            'can_publish_sources' => array_map(strtoupper(...), $rights->sources()),
            'can_publish_data' => false,
            'can_update_metadata' => false,
            'hidden' => false,
        ]], ['roomAdmin' => true, 'room' => $room], ['not_found']) !== null;
    }

    public function remove(string $room, string $identity): void
    {
        // Without this second a token younger than a minute would let the person in again (measured, decision 5).
        $this->calls->ask('RoomService', 'RemoveParticipant', ['room' => $room, 'identity' => $identity, 'revoke_token_ts' => (string) $this->clock->now()->getTimestamp()],
            ['roomAdmin' => true, 'room' => $room], ['not_found']);
    }

    public function startedAt(): CarbonImmutable
    {
        try {
            $answer = Http::connectTimeout(Twirp::CONNECT_SECONDS)->timeout(Twirp::ANSWER_SECONDS)->get($this->metricsUrl);
        } catch (ConnectionException) {
            throw new CallServerAway('metrics: no answer');
        }
        if (! $answer->ok() || preg_match('/^process_start_time_seconds (\S+)$/m', $answer->body(), $found) !== 1 || ! is_numeric($found[1])) {
            throw new CallServerAway("metrics: {$answer->status()} without a start time");
        }

        return CarbonImmutable::createFromTimestampUTC((float) $found[1]);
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
        $sends = $tracks = [];
        foreach (Twirp::rows($row['tracks'] ?? null) as $track) {
            // Muted is sent all the same: the recorder waits with it for the first word.
            $isMuted = ($track['muted'] ?? false) === true;
            $kind = ['MICROPHONE' => 'audio', 'CAMERA' => 'video'][is_string($track['source'] ?? null) ? $track['source'] : ''] ?? null;
            if (! $isMuted) {
                $sends[] = $kind;
            }
            if ($kind !== null && is_string($track['sid'] ?? null)) {
                $tracks[] = new TrackThere($track['sid'], $kind, $isMuted);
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
            in_array('audio', $sends, true),
            in_array('video', $sends, true),
            $tracks,
            ($rights['recorder'] ?? false) === true,
        );
    }
}
