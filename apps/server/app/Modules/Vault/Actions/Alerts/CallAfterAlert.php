<?php

declare(strict_types=1);

namespace App\Modules\Vault\Actions\Alerts;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Booking\Actions\AfterAlert\BookAfterAlert;
use App\Modules\Booking\Actions\AfterAlert\EndAlertCall;
use App\Modules\Booking\Support\AlertCall;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\KindProof;
use App\Modules\Doctors\Support\ApprovedDoctor;
use App\Modules\Vault\Support\AlertDesk;
use App\Modules\Vault\Support\AlertOutcome;
use App\Modules\Vault\Support\AlertRow;
use App\Modules\Vault\Support\PersonRow;
use App\Modules\Vault\Support\VaultProblem;
use Illuminate\Support\Facades\DB;

/**
 * The doctor who has the alert calls the patient in the app (plan-WP-19 decision 21): one free consult for one alert. Pressed twice it is
 * the same consult. One that ended before the two heard each other makes room for a new one, and so does one of the doctor who had the
 * alert before.
 */
final class CallAfterAlert
{
    public function __construct(
        private readonly AlertDesk $desk,
        private readonly PersonRow $people,
        private readonly BookAfterAlert $book,
        private readonly EndAlertCall $end,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return string the consult: the call rings from there
     *
     * @throws VaultProblem acknowledge_first, alert_finished, alert_of_another_doctor, alert_call_held (409)
     * @throws BookingProblem own_doctor (409)
     */
    public function handle(User $user, string $alertId): string
    {
        return DB::transaction(function () use ($user, $alertId): string {
            // A new call needs a seat: the name on an alert opens it after the shift, to write what was done.
            $this->desk->seatOrFail($user);
            $personId = $this->desk->find($user, $alertId)->observation()->firstOrFail()->person_id;
            $this->people->lock($personId);
            AlertRow::lock($alertId);
            // Behind the lock: another doctor may have finished it or taken it over while this waited.
            $alert = $this->desk->find($user, $alertId);
            $seat = $this->desk->seatOrFail($user);
            if (! AlertOutcome::isOpen($alert)) {
                throw new VaultProblem('alert_finished', 409);
            }
            if ($alert->acknowledged_at === null) {
                throw new VaultProblem('acknowledge_first', 409);
            }
            if (! AlertDesk::isTheirs($alert, ApprovedDoctor::idOf($user))) {
                throw new VaultProblem('alert_of_another_doctor', 409);
            }
            $call = $alert->followup_booking_id === null ? null : AlertCall::of($alert->followup_booking_id);
            if ($call !== null && $call->doctorId === $seat->doctorId && ($call->isWaiting || $call->isHeld)) {
                return $call->consultId;
            }
            if ($call?->isHeld === true) {
                throw new VaultProblem('alert_call_held', 409);
            }
            if ($call?->isWaiting === true) {
                $this->end->handle($call->bookingId, $user);
            }
            $booking = $this->book->handle($user, $seat->doctorId, $seat->shiftId, $personId, KindProof::afterAlert($alert->id));
            $alert->update(['followup_booking_id' => $booking->id]);
            $this->audit->audit('vault.alert.called', $alert, ['followup_booking_id' => $call?->bookingId], ['followup_booking_id' => $booking->id]);

            return AlertCall::of($booking->id)->consultId;
        }, 3);
    }
}
