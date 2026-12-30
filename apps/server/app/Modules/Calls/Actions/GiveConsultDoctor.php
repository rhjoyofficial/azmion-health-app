<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use LogicException;

/**
 * The consult of an instant booking gets its doctor, or loses it again while the patient waits (plan-WP-12 decision 39). The booking is
 * written before: the database lets a consult name only the doctor of its booking, and none once the call has started.
 */
final class GiveConsultDoctor
{
    public function __construct(private readonly Clock $clock) {}

    /** @param  string|null  $doctorId  null: the patient is back in the line */
    public function handle(string $bookingId, ?string $doctorId, ?string $shiftId, string $label): void
    {
        $changed = Consult::query()->where('booking_id', $bookingId)->where('status', 'waiting')
            ->update(['doctor_id' => $doctorId, 'duty_shift_id' => $shiftId, 'label' => $label, 'updated_at' => $this->clock->now()]);
        if ($changed !== 1) {
            throw new LogicException("the consult of booking {$bookingId} does not wait for a doctor");
        }
        $consult = Consult::query()->where('booking_id', $bookingId)->firstOrFail();
        if ($doctorId === null) {
            $this->takeOut($consult);
        }
        // The page of the patient asks who their doctor is.
        ConsultMoved::after($consult);
    }

    /**
     * The doctor who leaves the patient counts for nothing any more: neither as "the doctor was there" nor with their "Start". The next look
     * puts them out of the room; until the gate opens nobody hears anybody.
     */
    private function takeOut(Consult $consult): void
    {
        $now = $this->clock->now();
        CallSession::query()->where('consult_id', $consult->id)->whereNull('ended_at')->whereNull('gate_opened_at')->update(['started_at' => null, 'updated_at' => $now]);
        CallParticipant::query()->whereIn('call_session_id', CallSession::query()->select('id')->where('consult_id', $consult->id))->where('role', CallRole::Doctor->value)
            ->update(['connected' => false, 'removed_at' => $now, 'removed_reason' => CallParticipant::OTHER_DOCTOR, 'updated_at' => $now]);
    }
}
