<?php

declare(strict_types=1);

namespace App\Modules\Calls\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Calls\Actions\Room\EndCall;
use App\Modules\Calls\Enums\EndReason;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Models\Consult;

/**
 * A doctor who acts for the patient holds no call with them (plan-WP-12 decision 50). The booking refuses it, but the care of the patient
 * may be given to their doctor after the payment, so the call asks until it has begun: at every place, at "Start" and at the
 * gate. Then the consult is called off as one that never began, and everything the patient paid goes back.
 *
 * A call that has begun once is never asked again. Both sides read one sentence without a reason; the office finds it in the audit log.
 */
final class OwnDoctor
{
    public function __construct(
        private readonly DoctorOfOwnSide $ownSide,
        private readonly CallBooking $bookings,
        private readonly EndCall $end,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Inside the transaction that holds the patient (ConsultRows::lockForPresence): whoever accepts the care in this moment has written the
     * same row. It commits what it wrote, so the caller ends the transaction and calls refuse() or close() after it.
     */
    public function callsOff(Consult $consult): bool
    {
        if ($consult->started_at !== null || $consult->doctor_id === null || ! $this->ownSide->is($consult->doctor_id, $consult->person_id)) {
            return false;
        }
        $before = ['status' => $consult->status];
        if ($this->bookings->callOff($consult->booking_id, RefundReason::CallNotStarted->value)) {
            $consult->refresh();
            $this->audit->audit('call.called_off', $consult, $before, ['status' => $consult->status], 'own_doctor');
            ConsultMoved::after($consult);
        }

        return true;
    }

    /** Closes the room somebody may wait in: all there is to do for a look, which answers nobody. */
    public function close(string $consultId): void
    {
        $this->end->bySystem($consultId, EndReason::BeforeGate);
    }

    /** The same for whoever asked, and says no. */
    public function refuse(string $consultId): never
    {
        $this->close($consultId);

        throw new CallProblem('cannot_take_place');
    }
}
