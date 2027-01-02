<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Calls\Actions\Recording\FollowPieces;
use App\Modules\Calls\Actions\Recording\KeepRecording;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\Breaks;
use App\Modules\Calls\Support\CallClock;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\LiveKit\HookHint;
use App\Modules\Calls\Support\LiveKit\PersonThere;
use App\Modules\Calls\Support\LiveKit\RoomView;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\RightsNow;
use App\Modules\Calls\Support\Sides;
use App\Modules\Calls\Support\WhyOpen;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * One look into one room (plan-WP-16 decisions 5, 9, 10, 12, 16): ask the call server who is there, write it under the locks, then put
 * right what is wrong there. Every notice, every button and every 15 seconds lead here, so it may run twice, late or in any order and
 * the rows end the same: an older look than the last one changes nothing.
 *
 * The server is asked before the transaction and told after it, never inside.
 */
final class LookAtRoom
{
    public function __construct(
        private readonly CallServer $server,
        private readonly ConsultRows $rows,
        private readonly Sides $sides,
        private readonly Breaks $breaks,
        private readonly MayEnter $mayEnter,
        private readonly KeepRecording $recording,
        private readonly FollowPieces $pieces,
        private readonly WhyOpen $why,
        private readonly OpenGate $gate,
        private readonly EndCall $end,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** False when the call server did not answer: then nothing is known, and nothing is written but how long that lasts. */
    public function handle(string $sessionId, ?HookHint $hint = null): bool
    {
        $session = CallSession::query()->find($sessionId);
        if ($session === null || $session->closed_at !== null) {
            return true;
        }
        if ($session->ended_at !== null) {
            $isClosed = $this->end->close($session);
            $this->pieces->handle($session);

            return $isClosed;
        }
        $at = $this->clock->now();
        try {
            $started = $this->server->startedAt();
            $view = $this->server->look($session->livekit_room);
        } catch (CallServerAway) {
            $this->breaks->serverStandsStill($session->consult_id, $at);

            return false;
        }
        if ($view === null) {
            return $this->roomIsGone($session);
        }

        $isNew = DB::transaction(fn (): bool => $this->write($session, $view, $started, $at, $hint), 3);
        if ($isNew) {
            $this->putRight($sessionId, $view);
        }

        return true;
    }

    private function write(CallSession $seen, RoomView $view, CarbonImmutable $started, CarbonImmutable $at, ?HookHint $hint): bool
    {
        $consult = $this->rows->lockForPresence($seen->consult_id);
        $session = $this->rows->openSession($consult->id);
        $before = $session?->last_seen_at;
        if ($session === null || $session->id !== $seen->id || ($before !== null && $at->lessThanOrEqualTo($before))) {
            return false;
        }
        $people = $this->rows->participants($session->id);
        foreach ($people as $one) {
            // After a new start of the call server its list still names people whose browser died with it (measured).
            $there = $view->find($one->livekit_identity);
            $this->place($one, $there !== null && $there->joinedAt->greaterThanOrEqualTo($started) ? $there : null, $at, $hint);
        }
        $this->count($session, $consult, $people, $view, $before, $at);
        $session->forceFill(['last_seen_at' => $at])->save();
        foreach ($people as $one) {
            $one->save();
        }
        $this->breaks->judge($consult, $session, $people, $at);

        return true;
    }

    private function place(CallParticipant $one, ?PersonThere $there, CarbonImmutable $at, ?HookHint $hint): void
    {
        if ($there !== null) {
            $isBack = $one->left_at !== null;
            $one->forceFill([
                // Taken out a moment ago and still on the list: putRight() asks for it again.
                'connected' => $one->removed_at === null, 'seen_at' => $at, 'joined_at' => $one->joined_at ?? $there->joinedAt,
                'left_at' => null, 'drop_count' => $one->drop_count + ($isBack ? 1 : 0),
            ]);

            return;
        }
        if ($one->connected) {
            $hinted = $hint?->identity === $one->livekit_identity ? $hint->leftAt : null;
            $fits = $hinted !== null && $hinted->lessThanOrEqualTo($at) && ($one->seen_at === null || $hinted->greaterThanOrEqualTo($one->seen_at));
            // Without a time that fits, the last moment we know they were there: the call server itself noticed it late.
            $one->forceFill(['connected' => false, 'left_at' => $fits ? $hinted : ($one->seen_at ?? $at)]);
        }
    }

    /**
     * The seconds since the look before this one: together (decision 17) and with both pictures (decision 12). Both must be there now,
     * and only what lies behind the opening of the gate and behind the later of the two joinings counts. A hole counts for nobody.
     *
     * @param  Collection<int, CallParticipant>  $people
     */
    private function count(CallSession $session, Consult $consult, Collection $people, RoomView $view, ?CarbonImmutable $before, CarbonImmutable $at): void
    {
        $there = $people->where('connected', true);
        $doctor = $this->sides->doctor($there)->first();
        $patient = $this->sides->patient($there, $consult);
        if ($session->gate_opened_at === null || $before === null || $doctor === null || $patient->isEmpty() || $before->diffInSeconds($at) > CallClock::HOLE_SECONDS) {
            return;
        }
        $joined = static fn (CallParticipant $one): CarbonImmutable => $view->find($one->livekit_identity)->joinedAt ?? $at;
        $from = max($before, $session->gate_opened_at, $joined($doctor), $patient->map($joined)->min());
        $seconds = $from->lessThan($at) ? (int) round($from->diffInSeconds($at)) : 0;
        $session->together_seconds += $seconds;

        $sends = static fn (CallParticipant $one): bool => $view->find($one->livekit_identity)?->sendsPicture === true;
        $withPicture = $patient->filter($sends);
        if ($sends($doctor) && $withPicture->isNotEmpty()) {
            foreach ([$doctor, ...$withPicture] as $one) {
                $one->video_seconds += $seconds;
            }
        }
    }

    /** Strangers and whoever lost the right go out, wrong rights are set again, and the gate opens when it can. */
    private function putRight(string $sessionId, RoomView $view): void
    {
        $session = CallSession::query()->findOrFail($sessionId);
        $consult = Consult::query()->findOrFail($session->consult_id);
        if (! in_array($consult->status, ConsultStatus::OPEN, true)) {
            // Cancelled or missed by the rules of the booking: nobody has a reason to sit in its room.
            $this->end->bySystem($consult->id, EndReason::Timeout, $session->id);

            return;
        }
        $people = CallParticipant::query()->where('call_session_id', $sessionId)->orderBy('id')->get();
        try {
            $this->removeStrangers($session, $people, $view);
            $people = $this->removeWhoLostTheRight($session, $consult, $people, $view);
            $this->giveRights($session, $consult, $people, $view);
        } catch (CallServerAway) {
            // The next look does it again.
            return;
        }
        $now = $this->recording->handle($session->refresh(), $consult->refresh(), $view);
        $this->pieces->seal($session->id);
        if ($this->gate->handle($consult->id, $this->why->now($session->refresh(), $consult, $now))) {
            return;
        }
        if (ConsentTalk::runs($session) && $session->consent_until?->lessThanOrEqualTo($this->clock->now()) === true) {
            // Nobody has confirmed in time: that is a no (row 5).
            $this->end->bySystem($consult->id, EndReason::ConsentRefused, $session->id);

            return;
        }
        $started = $session->gate_opened_at ?? $session->created_at;
        if ($started->diffInMinutes($this->clock->now()) >= $this->settings->int('calls.max_minutes')) {
            $this->end->bySystem($consult->id, EndReason::TimeLimit);
        }
    }

    /** @param  Collection<int, CallParticipant>  $people */
    private function removeStrangers(CallSession $session, Collection $people, RoomView $view): void
    {
        foreach ($people->where('removed_reason', CallParticipant::OTHER_DOCTOR) as $one) {
            // Also when they are not in: a token that was given a moment before the patient left them opens nothing any more.
            $this->server->remove($session->livekit_room, $one->livekit_identity);
        }
        foreach ($view->people as $there) {
            $one = $people->firstWhere('livekit_identity', $there->identity);
            if ($one !== null && ! $there->hidden && ($one->removed_at === null || $one->removed_reason === CallParticipant::OTHER_DOCTOR)) {
                continue;
            }
            if ($one === null && $there->isRecorder && $this->recording->isOurs($session, $there->identity)) {
                continue;
            }
            $this->server->remove($session->livekit_room, $there->identity);
            if ($one === null || $there->hidden) {
                // Somebody with the key of the call server: nobody else can come in without a row or stay unseen.
                Log::critical('a place in a call that we did not give was removed', ['call_session_id' => $session->id, 'hidden' => $there->hidden]);
            }
        }
    }

    /**
     * @param  Collection<int, CallParticipant>  $people
     * @return Collection<int, CallParticipant> those who stay
     */
    private function removeWhoLostTheRight(CallSession $session, Consult $consult, Collection $people, RoomView $view): Collection
    {
        return $people->filter(function (CallParticipant $one) use ($session, $consult, $view): bool {
            if ($one->removed_at !== null || $view->find($one->livekit_identity) === null) {
                return $one->removed_at === null;
            }
            $user = User::query()->find($one->user_id);
            if ($user !== null && $this->mayEnter->role($user, $consult) !== null) {
                return true;
            }
            CallParticipant::query()->whereKey($one->id)->whereNull('removed_at')->update([
                'removed_at' => $this->clock->now(), 'removed_reason' => 'right_lost', 'connected' => false, 'left_at' => $this->clock->now(),
            ]);
            $this->server->remove($session->livekit_room, $one->livekit_identity);

            return false;
        })->values();
    }

    /** @param  Collection<int, CallParticipant>  $people */
    private function giveRights(CallSession $session, Consult $consult, Collection $people, RoomView $view): void
    {
        $there = $people->where('connected', true);
        $rights = RightsNow::of($session, $consult, $this->sides->doctor($there)->isNotEmpty() && $this->sides->patient($there, $consult)->isNotEmpty());
        foreach ($there as $one) {
            if ($view->find($one->livekit_identity)?->has($rights) === false) {
                $this->server->allow($session->livekit_room, $one->livekit_identity, $rights);
            }
        }
    }

    /**
     * The server answers and does not know the room. Nobody was in it at the last look: it closed by itself, because it was empty. Somebody
     * was: the server lost its memory, and both get a new room at once ("A new start of LiveKit is not an end").
     */
    private function roomIsGone(CallSession $session): bool
    {
        if ($session->last_seen_at === null) {
            // Never seen: it was not made yet, or the answer of the server got lost.
            try {
                $this->server->createRoom($session->livekit_room);
            } catch (CallServerAway) {
                return false;
            }

            return true;
        }
        $wereThere = CallParticipant::query()->where('call_session_id', $session->id)->where('connected', true)
            ->whereIn('role', [CallRole::Doctor->value, CallRole::Patient->value, CallRole::Guardian->value, CallRole::Caregiver->value])->exists();
        $this->end->bySystem($session->consult_id, $wereThere ? EndReason::ServiceDown : EndReason::Timeout, $session->id);

        return true;
    }
}
