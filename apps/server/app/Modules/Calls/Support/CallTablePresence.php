<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Booking\Contracts\CallPresence;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\CallBookingFacts;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Models\CallLookGap;
use App\Modules\Calls\Models\CallLookState;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Who was there (plan-WP-16 decision 11 and "Every end", rows 1 to 4), for the no-show rule of WP-12. Counted from the start of a booked
 * consult, or from the moment the doctor said yes to "a doctor now". "There" means seen in the room by a look at or after that moment:
 * who came early and left before was not there, who left during the grace was.
 *
 * `Unknown` as soon as anything speaks against a judgement: nobody looked for a minute, the door was shut, the last good look is old, or
 * a side tried to come in and was never seen, or the doctor is still held up in the call before (DoctorStillBusy). Then no money moves and nobody gets a mark; the office decides.
 */
final class CallTablePresence implements CallPresence
{
    public function __construct(
        private readonly CallBooking $bookings,
        private readonly Sides $sides,
        private readonly DoctorStillBusy $busy,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    public function of(string $bookingId): Presence
    {
        $consult = Consult::query()->where('booking_id', $bookingId)->first();
        if ($consult === null) {
            return Presence::Unknown;
        }
        if ($consult->started_at !== null || ! in_array($consult->status, [ConsultStatus::PendingPayment->value, ConsultStatus::Waiting->value], true)) {
            return Presence::Both;
        }
        $facts = $this->bookings->facts($bookingId);
        $now = $this->clock->now();
        if ($facts->from === null || $facts->from->greaterThan($now)) {
            return Presence::Unknown;
        }
        $sessions = CallSession::query()->where('consult_id', $consult->id)->orderBy('attempt_no')->get();
        if ($this->nobodyCanSay($facts->from, $now, $sessions)) {
            return Presence::Unknown;
        }

        $answer = $this->judge($consult, $facts, $facts->from, $now, $sessions);

        return $answer === Presence::DoctorMissing && $this->busy->holdsUp($consult, $facts) ? Presence::Unknown : $answer;
    }

    /** @param  Collection<int, CallSession>  $sessions */
    private function judge(Consult $consult, CallBookingFacts $facts, CarbonImmutable $from, CarbonImmutable $now, Collection $sessions): Presence
    {
        $people = CallParticipant::query()->whereIn('call_session_id', $sessions->pluck('id'))->orderBy('id')->get();
        $doctor = $this->sides->doctor($people);
        $patient = $this->sides->patient($people, $consult);
        $seen = static fn (Collection $side): Collection => $side->filter(static fn (CallParticipant $one): bool => $one->seen_at !== null && $one->seen_at->greaterThanOrEqualTo($from));
        $doctorThere = $seen($doctor);
        $patientThere = $seen($patient);
        if (($doctorThere->isEmpty() && $this->tried($doctor, $from)) || ($patientThere->isEmpty() && $this->tried($patient, $from))) {
            return Presence::Unknown;
        }
        if ($doctorThere->isEmpty()) {
            return Presence::DoctorMissing;
        }
        if ($patientThere->isEmpty()) {
            return Presence::PatientMissing;
        }

        return $this->whoWentFirst($facts, $now, $sessions, $doctorThere, $patientThere);
    }

    /**
     * Both were there and the gate never opened. The doctor went first, or ended it, and is not back: the doctor is missing (row 3). The
     * patient went first while the doctor was there: the office decides (row 2). Nobody can say who was first: "both", and the call is
     * called off after its time (row 4).
     *
     * @param  Collection<int, CallSession>  $sessions
     * @param  Collection<int, CallParticipant>  $doctor
     * @param  Collection<int, CallParticipant>  $patient
     */
    private function whoWentFirst(CallBookingFacts $facts, CarbonImmutable $now, Collection $sessions, Collection $doctor, Collection $patient): Presence
    {
        $doctorLeft = self::leftAt($doctor);
        $patientLeft = self::leftAt($patient);
        if ($doctorLeft === null) {
            return $patientLeft === null ? Presence::Both : Presence::Unknown;
        }
        $isEndOfDoctor = $sessions->last()?->end_reason === EndReason::BeforeGate->value;
        if (! $isEndOfDoctor && $patientLeft !== null && $patientLeft->lessThanOrEqualTo($doctorLeft)) {
            return $patientLeft->equalTo($doctorLeft) ? Presence::Both : Presence::Unknown;
        }

        return $doctorLeft->addMinutes($facts->doctorGraceMinutes)->lessThanOrEqualTo($now) ? Presence::DoctorMissing : Presence::Both;
    }

    /**
     * A hole inside the judged time, the door shut in it, or no fresh look.
     *
     * @param  Collection<int, CallSession>  $sessions
     */
    private function nobodyCanSay(CarbonImmutable $from, CarbonImmutable $now, Collection $sessions): bool
    {
        // The server of the open room; without a room the one a new room would lie on.
        $node = $sessions->last()->node ?? config()->string('services.livekit.node');
        $lastGood = CallLookState::query()->whereKey($node)->value('last_good_at');
        if (! $lastGood instanceof CarbonImmutable || $lastGood->lessThan($now->subSeconds(CallClock::HOLE_SECONDS))) {
            return true;
        }

        return CallLookGap::query()->where('started_at', '<', $now)
            ->where(fn (Builder $end) => $end->whereNull('ended_at')->orWhere('ended_at', '>', $from))
            ->where(fn (Builder $room) => $room->whereNull('call_session_id')->orWhereIn('call_session_id', $sessions->pluck('id')))->exists();
    }

    /**
     * Asked for a token or said "I could not" from ten minutes before the start on: whoever only left again was seen.
     *
     * @param  Collection<int, CallParticipant>  $side
     */
    private function tried(Collection $side, CarbonImmutable $from): bool
    {
        $since = $from->subMinutes($this->settings->int('calls.open_before_minutes'));

        return $side->contains(static fn (CallParticipant $one): bool => $one->seen_at === null
            && (($one->token_at !== null && $one->token_at->greaterThanOrEqualTo($since)) || ($one->tried_at !== null && $one->tried_at->greaterThanOrEqualTo($since)))
            || ($one->tried_at !== null && $one->tried_at->greaterThanOrEqualTo($from)));
    }

    /**
     * When the last of a side went; null while one of them is there.
     *
     * @param  Collection<int, CallParticipant>  $side
     */
    private static function leftAt(Collection $side): ?CarbonImmutable
    {
        return $side->contains(static fn (CallParticipant $one): bool => $one->connected) ? null
            : $side->map(static fn (CallParticipant $one): ?CarbonImmutable => $one->left_at ?? $one->seen_at)->filter()->max();
    }
}
