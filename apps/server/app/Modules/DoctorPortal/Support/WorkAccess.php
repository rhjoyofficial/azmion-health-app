<?php

declare(strict_types=1);

namespace App\Modules\DoctorPortal\Support;

use App\Core\People\Contracts\SwitchedOffPeople;
use App\Models\User;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Support\ConsultState;
use App\Modules\Calls\Support\ConsultStates;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * May this doctor open the record of the patient by this consult, now (RL-01 a, plan-WP-19 decision 6)? From the booking until
 * `access.consult_window_days` after the closing, by the rule of the booking. Asked for every request: nothing is remembered, and a yes for
 * one consult is no yes for another. Every no is the 404 of a consult that does not exist.
 */
final readonly class WorkAccess
{
    public function __construct(private ConsultStates $consults, private BookingAccess $bookings, private SwitchedOffPeople $people) {}

    public function record(User $doctor, string $consultId): ConsultState
    {
        $consult = $this->consult($doctor, $consultId);

        return $this->opensRecord($consult) ? $consult : throw new NotFoundHttpException;
    }

    /** The own consult: enough for the workspace and its call. After a pass the record opens only with the consent given anew. */
    public function consult(User $doctor, string $consultId): ConsultState
    {
        $doctorId = ApprovedDoctor::idOf($doctor);
        $consult = $doctorId === null ? null : $this->consults->find($consultId);
        if ($consult === null || $consult->doctorId !== $doctorId || in_array($consult->status, ['pending_payment', 'cancelled'], true)
            || ! $this->bookings->isTheirs($doctorId, $consult->bookingId)) {
            throw new NotFoundHttpException;
        }

        return $consult;
    }

    /** Asked about a consult that consult() has just given. */
    public function opensRecord(ConsultState $consult): bool
    {
        return $consult->doctorId !== null && $this->bookings->doctorServesId($consult->doctorId, $consult->bookingId) && ! $this->people->isOff($consult->personId);
    }
}
