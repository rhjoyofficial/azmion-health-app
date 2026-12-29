<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\Decision;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallLookState;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallClock;
use App\Modules\Calls\Support\CallNotices;
use App\Modules\Calls\Support\CallStates;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\FinishConsult;
use App\Modules\Calls\Support\Sides;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * What follows when nobody answers (plan-WP-16 decision 17). It judges only after a good look: while our call server or our job stood
 * still, nobody could answer, and the hole is added to the clock first (KeepTheLook).
 *
 *   an open question whose clock ran out     together long enough: held (row 17); else, and always after the doctor was lost, after a
 *                                            stand-still, or when the consent was taken back: the office (row 19)
 *   a call that never began                  both were there, both went, nobody can say who first, 15 minutes: called off, all back (row 4)
 *   a gate that never opened in 120 minutes  the same
 */
final class DecideOverdue
{
    private const int AT_ONCE = 200;

    /** Minutes after the start when the longest grace a booking can carry is over (`noshow.*_grace_minutes`, at most 30); a doctor in the call before has more. */
    private const int GRACE_IS_OVER = 30;

    /** So long the notice is tried again; afterwards the list itself tells. */
    private const int TELL_FOR_HOURS = 3;

    public function __construct(
        private readonly ConsultRows $rows,
        private readonly CallStates $states,
        private readonly FinishConsult $finish,
        private readonly CallBooking $bookings,
        private readonly EndCall $end,
        private readonly Sides $sides,
        private readonly CallPresence $presence,
        private readonly CallNotices $notices,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function handle(): void
    {
        $now = $this->clock->now();
        $fresh = CallLookState::query()->where('last_good_at', '>=', $now->subSeconds(CallClock::HOLE_SECONDS))->pluck('node')->all();
        if ($fresh === []) {
            return;
        }
        $due = CallSession::query()->whereNotNull('decide_until')->where('decide_until', '<=', $now)->whereNull('decided_at')->whereIn('node', $fresh)
            ->orderBy('decide_until')->limit(self::AT_ONCE)->pluck('consult_id');
        $this->each($due->all(), $this->decide(...));

        $never = CallSession::query()->whereNull('gate_opened_at')->whereIn('node', $fresh)
            ->where('created_at', '<=', $now->subMinutes($this->settings->int('booking.doctor_drop_hold_minutes')))
            ->whereIn('consult_id', Consult::query()->select('id')->where('status', ConsultStatus::Waiting->value))
            ->orderBy('created_at')->limit(self::AT_ONCE)->pluck('consult_id');
        $this->each($never->unique()->values()->all(), $this->callOff(...));
        $nobodyWaits = $now->subMinutes(self::GRACE_IS_OVER + $this->settings->int('noshow.doctor_busy_extra_minutes'));
        $this->each($this->bookings->stillBeforeTheCall($now->subHours(self::TELL_FOR_HOURS), $nobodyWaits, self::AT_ONCE), $this->tellOffice(...));
    }

    /** Nobody can say who was there (row 1, `unknown`): no mark, no money; the office hears of it, once. */
    private function tellOffice(string $bookingId): void
    {
        $consult = Consult::query()->where('booking_id', $bookingId)->where('status', ConsultStatus::Waiting->value)->first();
        if ($consult !== null && $this->presence->of($bookingId) === Presence::Unknown) {
            $this->notices->office($consult);
        }
    }

    /**
     * @param  array<array-key, mixed>  $consults
     * @param  callable(string): void  $do
     */
    private function each(array $consults, callable $do): void
    {
        foreach ($consults as $id) {
            try {
                $do((string) $id);
            } catch (Throwable $e) {
                // One that fails does not keep the others.
                report($e);
            }
        }
    }

    private function decide(string $consultId): void
    {
        $open = DB::transaction(function () use ($consultId): ?CallSession {
            $consult = $this->rows->lockWithBooking($consultId);
            $session = $this->rows->newestSession($consultId);
            $now = $this->clock->now();
            // Answered, back in the call, or called again while we waited for the lock (races C9 and C11).
            if ($consult->status !== ConsultStatus::Interrupted->value || $session === null || $session->decided_at !== null
                || $session->decide_until === null || $session->decide_until->greaterThan($now)) {
                return null;
            }
            $isOpen = $session->ended_at === null;
            if ($isOpen) {
                $session->forceFill(['ended_at' => $now, 'end_reason' => EndReason::Timeout->value])->save();
                CallParticipant::query()->where('call_session_id', $session->id)->where('connected', true)
                    ->update(['connected' => false, 'left_at' => $now, 'removed_at' => $now, 'removed_reason' => 'call_over', 'updated_at' => $now]);
            }
            $isHeld = $this->states->togetherSeconds($consult) >= $this->settings->int('calls.enough_minutes') * 60 && ! $this->officeMustLook($consult);
            $this->finish->decide($consult, $session, $isHeld ? Decision::Enough : Decision::ToOffice, null);

            return $isOpen ? $session : null;
        }, 3);
        if ($open !== null) {
            $this->end->close($open);
        }
    }

    /** The doctor was lost and did not come back, the call server stood still and both stayed away, or the consent was taken back. */
    private function officeMustLook(Consult $consult): bool
    {
        $sessions = CallSession::query()->where('consult_id', $consult->id)->orderByDesc('attempt_no')->get(['id', 'end_reason', 'gate_opened_at']);
        // The last room in which they talked: a call-back nobody came into says nothing new.
        $talked = $sessions->first(static fn (CallSession $one): bool => $one->gate_opened_at !== null);
        if ($sessions->contains(static fn (CallSession $one): bool => $one->end_reason === EndReason::ConsentWithdrawn->value) || $talked === null) {
            return true;
        }
        $drop = CallDrop::query()->where('call_session_id', $talked->id)->whereNull('reconnected_at')->orderByDesc('dropped_at')->first();

        return $talked->end_reason === EndReason::ServiceDown->value
            // Interrupted without a drop and without the doctor's "End": the call server stood still (Breaks::serverStandsStill).
            || ($drop === null ? ! in_array($talked->end_reason, [EndReason::Normal->value, EndReason::TimeLimit->value], true) : $drop->party === 'doctor');
    }

    private function callOff(string $consultId): void
    {
        $open = DB::transaction(function () use ($consultId): ?CallSession {
            $consult = $this->rows->lockWithBooking($consultId);
            $session = $this->rows->newestSession($consultId);
            if ($consult->status !== ConsultStatus::Waiting->value || $session === null || $session->gate_opened_at !== null || ! $this->neverBegan($consult, $session)) {
                return null;
            }
            if (! $this->bookings->callOff($consult->booking_id, 'call_not_started')) {
                return null;
            }
            $session->forceFill([
                'ended_at' => $session->ended_at ?? $this->clock->now(), 'end_reason' => $session->end_reason ?? EndReason::Timeout->value,
                'decision' => Decision::Cancelled->value, 'decided_at' => $this->clock->now(), 'decided_by_system' => true,
            ])->save();

            return $session;
        }, 3);
        if ($open !== null) {
            $this->end->close($open);
        }
    }

    private function neverBegan(Consult $consult, CallSession $session): bool
    {
        $now = $this->clock->now();
        $from = $this->bookings->facts($consult->booking_id)->from;
        if ($from === null || $from->greaterThan($now)) {
            return false;
        }
        $people = $this->rows->participants($session->id);
        $doctor = $this->sides->doctor($people)->filter(static fn (CallParticipant $one): bool => $one->seen_at !== null);
        $patient = $this->sides->patient($people, $consult)->filter(static fn (CallParticipant $one): bool => $one->seen_at !== null);
        if ($doctor->isEmpty() || $patient->isEmpty()) {
            // One side was never there: that is a no-show or the office, never this.
            return false;
        }
        if (($session->ended_at === null || $session->end_reason === EndReason::TimeLimit->value) && $from->diffInMinutes($now) >= $this->settings->int('calls.max_minutes')) {
            return true;
        }
        $left = static fn ($side) => $side->contains(static fn (CallParticipant $one): bool => $one->connected) ? null
            : $side->map(static fn (CallParticipant $one) => $one->left_at ?? $one->seen_at)->max();
        [$doctorLeft, $patientLeft] = [$left($doctor), $left($patient)];

        return $doctorLeft !== null && $patientLeft !== null && $doctorLeft->equalTo($patientLeft) && $session->end_reason !== EndReason::BeforeGate->value
            && $doctorLeft->diffInMinutes($now) >= $this->settings->int('booking.doctor_drop_hold_minutes');
    }
}
