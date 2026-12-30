<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\GateReason;
use App\Modules\Calls\Events\ConsultCallStarted;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallStates;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\OwnDoctor;
use App\Modules\Calls\Support\PracticeLock;
use App\Modules\Calls\Support\RightsNow;
use App\Modules\Calls\Support\Sides;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The gate: from here on the two hear and see each other (plan-WP-16 decision 8). It opens when the doctor has pressed "Start", the
 * doctor and the patient's side are both in the room, a child has its adult there, the consent is there and still counts (ConsentHolds),
 * and the recorder writes every voice, or there is a reason why not (WhyOpen). One condition short and nothing happens; the next look
 * tries again.
 *
 * Without a consent that is to be given by voice (decision 24) it opens for the talk about it alone: the consult still waits, nothing is
 * recorded, the booking has not begun, and a clock runs. begin() turns that talk into the consult.
 */
final class OpenGate
{
    public function __construct(
        private readonly PracticeLock $door,
        private readonly CallBooking $bookings,
        private readonly ConsentHolds $consent,
        private readonly OwnDoctor $ownDoctor,
        private readonly ConsultRows $rows,
        private readonly CallStates $states,
        private readonly Sides $sides,
        private readonly MayEnter $mayEnter,
        private readonly ConsentTalk $talk,
        private readonly CallServer $server,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /**
     * True when it opened just now.
     *
     * @param  GateReason|null  $reason  why the two may hear each other now; null: something of the recording is still missing (WhyOpen)
     */
    public function handle(string $consultId, ?GateReason $reason): bool
    {
        // Most looks end here, without a lock.
        if (! $this->couldOpen($consultId) || ! $this->door->isOpen()) {
            return false;
        }
        // An array: it opened. False: a doctor who acts for the patient. Null: not yet.
        $opened = DB::transaction(function () use ($consultId, $reason): array|false|null {
            $consult = $this->rows->lockWithBooking($consultId);
            $session = $this->rows->openSession($consultId);
            if ($session === null || $session->started_at === null || ($session->gate_opened_at !== null && ! ConsentTalk::runs($session))
                || ! in_array($consult->status, ConsultStatus::OPEN, true)) {
                return null;
            }
            // The care of the patient may have been given to their doctor since "Start". Nobody is waited for then.
            if ($this->ownDoctor->callsOff($consult)) {
                return false;
            }
            if ($this->consent->passIsOffered($consult->booking_id)) {
                return null;
            }
            $there = $this->rows->participants($session->id)->where('connected', true);
            if ($this->sides->doctor($there)->isEmpty() || $this->sides->patient($there, $consult)->isEmpty()
                || ($this->mayEnter->needsAdult($consult) && ! $this->sides->hasAdult($there))) {
                return null;
            }
            $isOpen = $this->consent->holds($consult->booking_id, $consult->consent_record_id)
                ? $reason !== null && $this->begin($session, $consult, $reason) : $this->beginTalk($session, $consult);

            return $isOpen ? [$session, $consult, $there] : null;
        }, 3);
        if ($opened === false) {
            $this->ownDoctor->close($consultId);
        }
        if (! is_array($opened)) {
            return false;
        }
        $this->letHear(...$opened);

        return true;
    }

    /**
     * The consult begins. The caller holds the locks of ConsultRows::lockWithBooking() and of the session.
     *
     * @return bool false: the booking ended a moment ago (a no-show, a cancel), and then there is no call (race C6)
     */
    public function begin(CallSession $session, Consult $consult, GateReason $reason): bool
    {
        if (! $this->bookings->begin($consult->booking_id)) {
            return false;
        }
        $session->forceFill([
            'gate_opened_at' => $this->clock->now(), 'gate_reason' => $reason->value, 'decide_until' => null,
            // The talk about the consent was no consult: its seconds do not count towards "enough".
            ...(ConsentTalk::runs($session) ? ['together_seconds' => 0] : []),
        ])->save();
        $isFirst = $consult->started_at === null;
        $this->states->run($consult);
        ConsultMoved::after($consult);
        if ($isFirst) {
            DB::afterCommit(static fn () => ConsultCallStarted::dispatch($consult->id));
        }

        return true;
    }

    /** Only once in a room, and only where a yes by voice can be proven. */
    private function beginTalk(CallSession $session, Consult $consult): bool
    {
        if ($session->gate_opened_at !== null || $consult->status !== ConsultStatus::Waiting->value || ! $this->talk->isPossible($consult)) {
            return false;
        }
        $now = $this->clock->now();
        $session->forceFill([
            'gate_opened_at' => $now, 'gate_reason' => GateReason::ConsentTalk->value,
            'consent_until' => $now->addMinutes($this->settings->int('calls.consent_talk_minutes')),
        ])->save();
        ConsultMoved::after($consult);

        return true;
    }

    private function couldOpen(string $consultId): bool
    {
        return CallSession::query()->where('consult_id', $consultId)->whereNull('ended_at')->whereNotNull('started_at')
            ->where(static fn ($one) => $one->whereNull('gate_opened_at')->orWhere('gate_reason', GateReason::ConsentTalk->value))->exists();
    }

    /** @param  Collection<int, CallParticipant>  $there */
    private function letHear(CallSession $session, Consult $consult, Collection $there): void
    {
        $rights = RightsNow::of($session, $consult, true);
        try {
            foreach ($there as $one) {
                $this->server->allow($session->livekit_room, $one->livekit_identity, $rights);
            }
        } catch (CallServerAway) {
            // The gate stands open in our rows: the next look and every new token give these rights.
        }
    }
}
