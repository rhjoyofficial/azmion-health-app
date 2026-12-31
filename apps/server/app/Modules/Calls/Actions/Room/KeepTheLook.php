<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Time\Clock;
use App\Modules\Calls\Enums\GateReason;
use App\Modules\Calls\Models\CallLookGap;
use App\Modules\Calls\Models\CallLookState;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Support\CallClock;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\PracticeLock;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * What was not seen (plan-WP-16 decisions 10 and 11). Each good look compares itself with the good look before: more than 60 seconds
 * between them is a hole, whoever stood still, the call server or our own job. A shut door is written down too, from the look that finds
 * it shut to the look that finds it open. Nobody is judged absent inside either of them.
 *
 * A hole also moves the clock of every open question and of every talk about a consent by its length: the doctor could not answer, or not call again, in that time.
 */
final class KeepTheLook
{
    public function __construct(private readonly CallServer $server, private readonly PracticeLock $door, private readonly Clock $clock) {}

    /** False: the call server gave no answer. */
    public function handle(string $node): bool
    {
        $this->keepTheDoor();
        $at = $this->clock->now();
        try {
            $started = $this->server->startedAt();
        } catch (CallServerAway) {
            return false;
        }
        DB::transaction(fn () => $this->good($node, $at, $started), 3);

        return true;
    }

    private function good(string $node, CarbonImmutable $at, CarbonImmutable $started): void
    {
        DB::table('call_look_state')->insertOrIgnore(['node' => $node, 'created_at' => $at, 'updated_at' => $at]);
        $state = CallLookState::query()->whereKey($node)->lockForUpdate()->firstOrFail();
        $before = $state->last_good_at;
        if ($before !== null && $at->lessThanOrEqualTo($before)) {
            return;
        }
        $state->forceFill(['last_good_at' => $at, 'livekit_started_at' => $started])->save();
        if ($before !== null && $before->diffInSeconds($at) > CallClock::HOLE_SECONDS) {
            CallLookGap::query()->create(['reason' => 'silent', 'started_at' => $before, 'ended_at' => $at]);
            $this->giveBack($node, $before, $at);
        }
    }

    /** Only the part of the hole that lies inside a running clock: one that began in the hole gets the rest of it. */
    private function giveBack(string $node, CarbonImmutable $from, CarbonImmutable $to): void
    {
        $open = CallSession::query()->where('node', $node)->whereNotNull('decide_until')->whereNull('decided_at')->where('decide_until', '>', $from)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($open as $session) {
            $session->forceFill(['decide_until' => $session->decide_until?->addSeconds((int) round($from->diffInSeconds($to)))])->save();
        }
        $talks = CallSession::query()->where('node', $node)->whereNull('ended_at')->where('gate_reason', GateReason::ConsentTalk->value)->where('consent_until', '>', $from)
            ->orderBy('id')->lockForUpdate()->get();
        foreach ($talks as $session) {
            $session->forceFill(['consent_until' => $session->consent_until?->addSeconds((int) round($from->diffInSeconds($to)))])->save();
        }
    }

    private function keepTheDoor(): void
    {
        $now = $this->clock->now();
        $open = CallLookGap::query()->where('reason', 'door_shut')->whereNull('ended_at');
        if ($this->door->isOpen()) {
            $open->update(['ended_at' => $now, 'updated_at' => $now]);
        } elseif (! $open->exists()) {
            DB::table('call_look_gaps')->insertOrIgnore(['reason' => 'door_shut', 'started_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        }
    }
}
