<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallDrop;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Breaks in a running call (plan-WP-16 decision 16; "Every end" rows 9 to 12 and 14): a side that is gone for `calls.reconnect_seconds`
 * interrupts the consult and starts the clock of the one open question; both back in the same room end that. Before the gate opens
 * there is nothing to break. judge() stands inside the transaction of the look, under its locks.
 */
final class Breaks
{
    public function __construct(
        private readonly Sides $sides,
        private readonly ConsultRows $rows,
        private readonly CallStates $states,
        private readonly CallNotices $notices,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
    ) {}

    /** @param  Collection<int, CallParticipant>  $people as this look wrote them */
    public function judge(Consult $consult, CallSession $session, Collection $people, CarbonImmutable $at): void
    {
        if ($session->gate_opened_at === null || ! in_array($consult->status, ConsultStatus::RUNS, true)) {
            return;
        }
        $doctorLeft = $this->goneSince($this->sides->doctor($people), $session);
        $patientLeft = $this->goneSince($this->sides->patient($people, $consult), $session);
        if ($doctorLeft === null && $patientLeft === null) {
            $this->bothBack($consult, $session, $at);

            return;
        }
        if ($consult->status !== ConsultStatus::InProgress->value) {
            return;
        }
        // Who went first broke the call. If nobody can say it, it was the doctor (row 11).
        $isDoctor = $doctorLeft !== null && ($patientLeft === null || $doctorLeft->lessThanOrEqualTo($patientLeft));
        $since = $isDoctor ? $doctorLeft : $patientLeft;
        if ($since === null || $since->diffInSeconds($at) < $this->settings->int('calls.reconnect_seconds')) {
            return;
        }
        $until = $since->addMinutes($this->settings->int('booking.doctor_drop_hold_minutes'));
        $drop = CallDrop::query()->create([
            'call_session_id' => $session->id, 'party' => $isDoctor ? 'doctor' : 'patient', 'dropped_at' => $since, 'hold_until' => $isDoctor ? $until : null,
        ]);
        $this->interrupt($consult, $session, $until);
        if ($isDoctor) {
            $this->notices->doctorGone($consult, $drop->id, $until);
        }
    }

    /** Our call server gives no answer for longer than a phone is allowed to be away: the two cannot hear each other (row 12). */
    public function serverStandsStill(string $consultId, CarbonImmutable $at): void
    {
        DB::transaction(function () use ($consultId, $at): void {
            $consult = $this->rows->lock($consultId);
            $session = $this->rows->openSession($consultId);
            if ($session?->gate_opened_at === null || $session->last_seen_at === null || $consult->status !== ConsultStatus::InProgress->value
                || $session->last_seen_at->diffInSeconds($at) <= $this->settings->int('calls.reconnect_seconds')) {
                return;
            }
            $this->interrupt($consult, $session, $at->addMinutes($this->settings->int('booking.doctor_drop_hold_minutes')));
        }, 3);
    }

    /**
     * Since when nobody of this side is there; null when somebody is.
     *
     * @param  Collection<int, CallParticipant>  $side
     */
    private function goneSince(Collection $side, CallSession $session): ?CarbonImmutable
    {
        if ($side->contains(static fn (CallParticipant $one): bool => $one->connected)) {
            return null;
        }

        return $side->map(static fn (CallParticipant $one): ?CarbonImmutable => $one->left_at)->filter()->max() ?? $session->gate_opened_at;
    }

    private function bothBack(Consult $consult, CallSession $session, CarbonImmutable $at): void
    {
        CallDrop::query()->where('call_session_id', $session->id)->whereNull('reconnected_at')->whereNull('outcome')
            ->update(['reconnected_at' => $at, 'outcome' => 'reconnected', 'updated_at' => $this->clock->now()]);
        if ($consult->status === ConsultStatus::Interrupted->value && $session->decided_at === null) {
            $session->forceFill(['decide_until' => null])->save();
            $this->states->run($consult);
            ConsultMoved::after($consult);
        }
    }

    private function interrupt(Consult $consult, CallSession $session, CarbonImmutable $until): void
    {
        $session->forceFill(['decide_until' => $until])->save();
        $this->states->interrupt($consult);
        ConsultMoved::after($consult);
    }
}
