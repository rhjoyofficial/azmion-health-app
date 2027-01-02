<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions\Room;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Booking\Support\ConsentHolds;
use App\Modules\Calls\Actions\Rules\StricterMode;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Enums\ConsultStatus;
use App\Modules\Calls\Models\Consult;
use App\Modules\Calls\Support\CallProblem;
use App\Modules\Calls\Support\ConsentTalk;
use App\Modules\Calls\Support\ConsultRows;
use App\Modules\Calls\Support\MayEnter;
use App\Modules\Calls\Support\OwnDoctor;
use App\Modules\Calls\Support\PracticeLock;
use App\Modules\Calls\Support\RingPatient;
use Illuminate\Support\Facades\DB;

/**
 * "Start" of the doctor (plan-WP-16 decision 8). From now on the two may send as soon as both are in the room, and the gate opens when
 * nothing is missing. `call_sessions.started_at` is this moment; the room itself may be older. A patient who is not there yet is rung.
 */
final class StartCall
{
    public function __construct(
        private readonly PracticeLock $door,
        private readonly MayEnter $mayEnter,
        private readonly ConsentHolds $consent,
        private readonly ConsentTalk $talk,
        private readonly CallBooking $bookings,
        private readonly OwnDoctor $ownDoctor,
        private readonly ConsultRows $rows,
        private readonly OpenSession $sessions,
        private readonly LookAtRoom $look,
        private readonly RingPatient $ring,
        private readonly StricterMode $stricter,
        private readonly Clock $clock,
    ) {}

    /** @throws CallProblem cannot_take_place, consent_due, pass_offered, call_over, call_paused (409), practice_only, call_service_unavailable (503) */
    public function handle(User $doctor, string $consultId): void
    {
        $this->door->assertOpen();
        EndCall::assertDoctor($this->mayEnter->assert($doctor, Consult::query()->findOrFail($consultId)));

        $sessionId = DB::transaction(function () use ($doctor, $consultId): ?string {
            $consult = $this->rows->lockForPresence($consultId);
            // Asked again on the locked row: the patient may have gone to another doctor while we waited.
            EndCall::assertDoctor($this->mayEnter->assert($doctor, $consult));
            if (! in_array($consult->status, ConsultStatus::OPEN, true)) {
                throw CallProblem::over();
            }
            if ($this->ownDoctor->callsOff($consult)) {
                return null;
            }
            if ($this->consent->passIsOffered($consult->booking_id)) {
                throw new CallProblem('pass_offered');
            }
            if (! $this->consent->holds($consult->booking_id, $consult->consent_record_id) && ! $this->talk->isPossible($consult)
                && ! $this->bookings->facts($consult->booking_id)->isAfterAlert) {
                throw new CallProblem('consent_due');
            }
            if ($consult->started_at === null) {
                $this->stricter->apply($consult);
            }
            $session = $this->sessions->handle($consult, CallRole::Doctor);
            if ($session->started_at === null) {
                $session->forceFill(['started_at' => $this->clock->now()])->save();
            }

            return $session->id;
        }, 3);
        if ($sessionId === null) {
            $this->ownDoctor->refuse($consultId);
        }

        if (! $this->look->handle($sessionId)) {
            throw CallProblem::away();
        }
        $this->ring->ifMissing($consultId, $doctor);
    }
}
