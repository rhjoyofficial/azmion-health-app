<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\Decision;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallRing;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\CallStates;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\FinishConsult;
use App\Modules\Calls\Support\LiveKit\CallServer;
use App\Modules\Calls\Support\LiveKit\CallServerAway;
use App\Modules\Calls\Support\MayEnter;
use Illuminate\Support\Facades\DB;

/**
 * Ends the open try to call (plan-WP-16 decision 18 and "Every end"). What follows depends on the state of the consult:
 *
 *   waiting       the room closes and nothing else: the no-show rule and the office judge the rest (rows 1 to 4). While the two talk
 *                 about the consent, every end is a no: called off, everything back (row 5)
 *   in progress   long enough together: held, paid work (row 7). Else the consult is interrupted and the clock of the one open question
 *                 runs (rows 8, 11, 13)
 *   interrupted   the room closes; the question and its clock stay as they are (row 16)
 *
 * The room is deleted at the call server after the commit, and looked for again until it is gone.
 */
final class EndCall
{
    /** After these ends nobody asks: the call counts as held when it was long enough. */
    private const array REGULAR = [EndReason::Normal, EndReason::TimeLimit];

    public function __construct(
        private readonly MayEnter $mayEnter,
        private readonly ConsultRows $rows,
        private readonly CallStates $states,
        private readonly CallBooking $bookings,
        private readonly FinishConsult $finish,
        private readonly OpenSession $sessions,
        private readonly CallServer $server,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** The doctor pressed "End". It is always allowed (RT-24); pressed twice it is one end. */
    public function byDoctor(string $consultId, User $doctor): void
    {
        $this->end($consultId, EndReason::Normal, $doctor);
    }

    /**
     * "The patient said no" (row 5). Pressed after the consult has begun it ends nothing.
     *
     * @throws CallProblem no_consent_talk (409)
     */
    public function refusedByVoice(string $consultId, User $doctor): void
    {
        $this->end($consultId, EndReason::ConsentRefused, $doctor, null, static function (Consult $consult, ?CallSession $session): void {
            if ($session === null || ! ConsentTalk::runs($session)) {
                throw new CallProblem('no_consent_talk');
            }
        });
    }

    /**
     * The consent is taken back while the call runs (row 13).
     *
     * @param  callable(Consult, CallSession|null): void  $write  asks for the right and writes the evidence, under the locks of this end
     */
    public function takenBack(string $consultId, callable $write): void
    {
        $this->end($consultId, EndReason::ConsentWithdrawn, null, null, $write);
    }

    /** $sessionId: only when this one is still the open try. */
    public function bySystem(string $consultId, EndReason $reason, ?string $sessionId = null): void
    {
        $this->end($consultId, $reason, null, $sessionId);
    }

    /** Deletes the room of an ended try and looks that it is gone; false: try again. */
    public function close(CallSession $session): bool
    {
        try {
            $this->server->deleteRoom($session->livekit_room);
            if ($this->server->look($session->livekit_room) !== null) {
                return false;
            }
        } catch (CallServerAway) {
            return false;
        }
        CallSession::query()->whereKey($session->id)->whereNull('closed_at')->update(['closed_at' => $this->clock->now()]);

        return true;
    }

    /** @param  (callable(Consult, CallSession|null): void)|null  $first */
    private function end(string $consultId, EndReason $reason, ?User $doctor, ?string $sessionId = null, ?callable $first = null): void
    {
        $ended = DB::transaction(function () use ($consultId, $reason, $doctor, $sessionId, $first): ?CallSession {
            $consult = $this->rows->lockWithBooking($consultId);
            if ($doctor !== null) {
                // On the locked row: the open try may be that of the next doctor.
                self::assertDoctor($this->mayEnter->assert($doctor, $consult));
            }
            $session = $this->rows->openSession($consultId);
            if ($first !== null) {
                $first($consult, $session);
            }
            if ($session === null || ($sessionId !== null && $session->id !== $sessionId)) {
                // Nothing runs. "Interrupted" without a room is an open question, and "End" does not answer it.
                return null;
            }
            $before = ['status' => $consult->status];
            if ($reason === EndReason::ConsentRefused && ! ConsentTalk::runs($session)) {
                // Confirmed a moment ago: the clock came too late (race C5).
                return null;
            }
            if (ConsentTalk::runs($session) && $consult->status === ConsultStatus::Waiting->value && $reason !== EndReason::ServiceDown) {
                $this->refuse($consult, $session, $before);

                return $session;
            }
            $this->shut($session, $consult->status === ConsultStatus::Waiting->value && $reason === EndReason::Normal ? EndReason::BeforeGate : $reason);
            $this->follow($consult, $session, $reason, $doctor);
            if ($reason === EndReason::ServiceDown) {
                // The server forgot the room and works again: the two go on in a new one. Before "Start" the next token opens it.
                $this->goOn($consult, $session);
            }
            $this->audit->audit('call.ended', $session, $before, ['status' => $consult->status, 'end_reason' => $session->end_reason, 'together_seconds' => $session->together_seconds]);
            ConsultMoved::after($consult);

            return $session;
        }, 3);
        if ($ended !== null) {
            $this->close($ended);
        }
    }

    /** @param  array<string, mixed>  $before */
    private function refuse(Consult $consult, CallSession $session, array $before): void
    {
        $this->shut($session, EndReason::ConsentRefused);
        // False: the booking has ended meanwhile by a rule of its own, and that end stands.
        $isOff = $this->bookings->callOff($consult->booking_id, 'consent_refused');
        $session->forceFill(['decision' => Decision::Cancelled->value, 'decided_at' => $this->clock->now(), 'decided_by_system' => true])->save();
        $this->audit->audit('call.ended', $session, $before, ['status' => $isOff ? ConsultStatus::Cancelled->value : $consult->status, 'end_reason' => $session->end_reason]);
        ConsultMoved::after($consult);
    }

    private function goOn(Consult $consult, CallSession $session): void
    {
        if ($session->started_at !== null && in_array($consult->status, ConsultStatus::OPEN, true)) {
            $this->sessions->again($consult, null);
        }
    }

    private function shut(CallSession $session, EndReason $reason): void
    {
        $now = $this->clock->now();
        $session->forceFill(['ended_at' => $now, 'end_reason' => $reason->value])->save();
        CallRing::query()->where('call_session_id', $session->id)->whereNull('ended_at')->update(['ended_at' => $now, 'updated_at' => $now]);
        CallParticipant::query()->where('call_session_id', $session->id)->where('connected', true)
            ->update(['connected' => false, 'left_at' => $now, 'removed_at' => $now, 'removed_reason' => 'call_over', 'updated_at' => $now]);
    }

    private function follow(Consult $consult, CallSession $session, EndReason $reason, ?User $doctor): void
    {
        if ($consult->status !== ConsultStatus::InProgress->value) {
            return;
        }
        $isLongEnough = $this->states->togetherSeconds($consult) >= $this->settings->int('calls.enough_minutes') * 60;
        if ($isLongEnough && in_array($reason, self::REGULAR, true)) {
            $this->finish->decide($consult, $session, Decision::Enough, $doctor);

            return;
        }
        $session->forceFill(['decide_until' => $session->decide_until ?? $this->clock->now()->addMinutes($this->settings->int('booking.doctor_drop_hold_minutes'))])->save();
        $this->states->interrupt($consult);
    }

    /** For the page before "End": would this end ask the question? */
    public function wouldAsk(Consult $consult): bool
    {
        return $consult->status === ConsultStatus::InProgress->value
            && $this->states->togetherSeconds($consult) < $this->settings->int('calls.enough_minutes') * 60;
    }

    /** @throws CallProblem the caller is not the doctor in this consult */
    public static function assertDoctor(CallRole $role): void
    {
        if ($role !== CallRole::Doctor) {
            throw new CallProblem('only_doctor', 403);
        }
    }
}
