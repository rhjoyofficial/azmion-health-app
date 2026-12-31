<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Time\Clock;
use App\Modules\Calls\Support\LiveKit\CallRights;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\PersonThere;
use App\Modules\Calls\Support\LiveKit\RoomView;
use App\Modules\Calls\Support\LiveKit\TrackThere;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Assert;

/**
 * The call server for tests (plan-WP-16 step 1). It behaves as LiveKit 1.14.1 was measured to: a room exists or not, a place joins with
 * the rights of its token, a removal kills every token made before it, and a new start keeps rooms and people. It also checks our own
 * rule: no question to it from inside a transaction (each test already lies in one, so it counts from the level it was made at).
 *
 *   $livekit = FakeCallServer::bind();
 *   $livekit->join($room, $placeId);       a browser came in
 *   $livekit->away();                      from now on nobody answers
 */
final class FakeCallServer implements CallServer
{
    /** @var array<string, array<string, PersonThere>> room => identity => place */
    public array $rooms = [];

    /** @var list<array{string, string, string|null}> what was asked, in order: method, room, identity */
    public array $asked = [];

    /** @var array<string, CarbonImmutable> "room identity" => tokens before this second are dead */
    public array $revoked = [];

    private bool $away = false;

    /** A track gets a new id with every new connection, as LiveKit does it. */
    private int $tracks = 0;

    private CarbonImmutable $started;

    private readonly int $level;

    public function __construct(private readonly Clock $clock)
    {
        $this->started = $clock->now()->subHour();
        $this->level = DB::transactionLevel();
    }

    public static function bind(): self
    {
        $fake = new self(app(Clock::class));
        app()->instance(CallServer::class, $fake);

        return $fake;
    }

    public function createRoom(string $room): void
    {
        $this->note('createRoom', $room);
        $this->rooms[$room] ??= [];
    }

    public function deleteRoom(string $room): void
    {
        $this->note('deleteRoom', $room);
        unset($this->rooms[$room]);
    }

    public function look(string $room): ?RoomView
    {
        $this->note('look', $room);

        return isset($this->rooms[$room]) ? new RoomView($room, array_values($this->rooms[$room])) : null;
    }

    public function allow(string $room, string $identity, CallRights $rights): bool
    {
        $this->note('allow', $room, $identity);
        $there = $this->rooms[$room][$identity] ?? null;
        if ($there === null) {
            return false;
        }
        $this->rooms[$room][$identity] = new PersonThere($identity, $there->joinedAt, $rights, $there->hidden, $there->sendsSound, $there->sendsPicture, $there->tracks, $there->isRecorder);

        return true;
    }

    public function remove(string $room, string $identity): void
    {
        $this->note('remove', $room, $identity);
        unset($this->rooms[$room][$identity]);
        $this->revoked["{$room} {$identity}"] = $this->clock->now();
    }

    public function startedAt(): CarbonImmutable
    {
        $this->note('startedAt', '');

        return $this->started;
    }

    /** A browser came in: no rights unless named, nothing sent unless named. */
    public function join(string $room, string $identity, ?CallRights $rights = null, bool $sound = false, bool $picture = false, bool $hidden = false, ?CarbonImmutable $at = null): void
    {
        Assert::assertArrayHasKey($room, $this->rooms, 'a token opens no room: `room.auto_create` is off');
        $this->put($room, $identity, $at ?? $this->clock->now(), $rights ?? new CallRights(false, false, true), $hidden, $sound, $picture);
    }

    /** A place that is there sends, or stops sending. */
    public function sends(string $room, string $identity, bool $sound = true, bool $picture = true): void
    {
        $there = $this->rooms[$room][$identity];
        $this->put($room, $identity, $there->joinedAt, $there->rights, $there->hidden, $sound, $picture);
    }

    public function leave(string $room, string $identity): void
    {
        unset($this->rooms[$room][$identity]);
    }

    public function away(bool $away = true): void
    {
        $this->away = $away;
    }

    /** The recorder took a place: hidden, hears, says what it is. */
    public function record(string $room, string $jobId): void
    {
        $this->rooms[$room][$jobId] = new PersonThere($jobId, $this->clock->now(), new CallRights(false, true, true), hidden: true, isRecorder: true);
    }

    /** A new start: rooms and people stay on its list, also those whose browser has died with it. */
    public function startAnew(): void
    {
        $this->started = $this->clock->now();
    }

    /** @return list<string> the identities a method was asked about, in order; the rooms for a method without one */
    public function askedFor(string $method): array
    {
        return array_values(array_map(static fn (array $ask): string => $ask[2] ?? $ask[1], array_filter($this->asked, static fn (array $ask): bool => $ask[0] === $method)));
    }

    private function put(string $room, string $identity, CarbonImmutable $at, CallRights $rights, bool $hidden, bool $sound, bool $picture): void
    {
        $tracks = $this->rooms[$room][$identity]->tracks ?? [];
        $isNew = ($this->rooms[$room][$identity]->joinedAt ?? null)?->equalTo($at) !== true;
        $sent = [];
        foreach (array_keys(array_filter(['audio' => $sound, 'video' => $picture])) as $kind) {
            $old = array_values(array_filter($tracks, static fn (TrackThere $track): bool => $track->kind === $kind))[0] ?? null;
            $sent[] = $old === null || $isNew ? new TrackThere('TR_'.$kind.'_'.++$this->tracks, $kind) : $old;
        }
        $this->rooms[$room][$identity] = new PersonThere($identity, $at, $rights, $hidden, $sound, $picture, $sent);
    }

    private function note(string $method, string $room, ?string $identity = null): void
    {
        Assert::assertSame($this->level, DB::transactionLevel(), "the call server was asked ({$method}) inside a transaction");
        $this->asked[] = [$method, $room, $identity];
        if ($this->away) {
            throw new CallServerAway("{$method}: no answer");
        }
    }
}
