<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Booking\Support\DoctorOfOwnSide;
use App\Modules\Calls\Enums\CallRole;
use App\Modules\Calls\Events\ConsultMoved;
use App\Modules\Calls\Jobs\LookAtRoomJob;
use App\Modules\Calls\Models\CallParticipant;
use App\Modules\Calls\Models\CallSession;
use App\Modules\Calls\Models\Consult;
use App\Modules\Doctors\Support\ApprovedDoctor;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The one door through which a waiting consult gets its doctor, gets another one, or loses it again while the patient waits (plan-WP-12
 * decision 39). The booking is written before: the database lets a consult name only the doctor of its booking, and none once the call
 * has started.
 *
 * From this moment the one before sees nothing of what was written and sent beside the consult, and the next doctor sees it as soon as the
 * yes of the patient holds for them (BesideTheCall). `doctor_changed_at` lets the chat tell the patient so.
 */
final class GiveConsultDoctor
{
    public function __construct(private readonly DoctorOfOwnSide $ownSide, private readonly Clock $clock) {}

    /**
     * The caller holds the patient (PersonGuard::hold()), or a care that is accepted in this moment is not seen.
     *
     * @param  string|null  $doctorId  null: the patient is back in the line
     *
     * @throws BookingProblem own_doctor (409): this doctor acts for the patient. The words name no reason, whoever reads them
     */
    public function handle(string $bookingId, ?string $doctorId, ?string $shiftId, string $label): void
    {
        // The booking was written first and the consult follows it: a doctor stands here already when one takes over from another directly.
        $before = Consult::query()->where('booking_id', $bookingId)->first(['id', 'person_id', 'doctor_id', 'doctor_changed_at']);
        if ($before !== null && $doctorId !== null && $this->ownSide->is($doctorId, $before->person_id)) {
            throw new BookingProblem('own_doctor', sentence: Words::get('booking_errors.own_doctor_other'));
        }
        $isLater = $before?->doctor_id !== null || $before?->doctor_changed_at !== null;
        $changed = Consult::query()->where('booking_id', $bookingId)->where('status', 'waiting')
            ->update(['doctor_id' => $doctorId, 'duty_shift_id' => $shiftId, 'label' => $label, 'updated_at' => $this->clock->now()]);
        if ($changed !== 1) {
            throw new LogicException("the consult of booking {$bookingId} does not wait for a doctor");
        }
        $consult = Consult::query()->where('booking_id', $bookingId)->firstOrFail();
        $isSame = $this->takeOut($consult, $doctorId);
        if ($doctorId === null || ($isLater && ! $isSame)) {
            $consult->forceFill(['doctor_changed_at' => $this->clock->now()])->save();
        }
        // The page of the patient asks who their doctor is.
        ConsultMoved::after($consult);
    }

    /**
     * Whoever had the patient before counts for nothing any more: neither as "the doctor was there" nor with their "Start". Their login is
     * compared and not the old `doctor_id`: that follows the booking and names the new doctor already. The look that starts now puts them
     * out of the room and makes their tokens worthless; until the gate opens nobody hears anybody.
     *
     * @return bool whether the doctor of now was the only one in this consult so far
     */
    private function takeOut(Consult $consult, ?string $doctorId): bool
    {
        $now = $this->clock->now();
        $sessions = CallSession::query()->where('consult_id', $consult->id)->orderBy('id')->lockForUpdate()->get();
        [$stays, $goes] = CallParticipant::query()->whereIn('call_session_id', $sessions->pluck('id'))->where('role', CallRole::Doctor->value)->orderBy('id')->lockForUpdate()->get()
            ->partition(static fn (CallParticipant $one): bool => $doctorId !== null && ApprovedDoctor::idOf(User::query()->find($one->user_id)) === $doctorId);
        CallParticipant::query()->whereKey($goes->modelKeys())
            ->update(['connected' => false, 'removed_at' => $now, 'removed_reason' => CallParticipant::OTHER_DOCTOR, 'updated_at' => $now]);
        if ($stays->isEmpty()) {
            CallSession::query()->where('consult_id', $consult->id)->whereNull('ended_at')->update(['started_at' => null, 'updated_at' => $now]);
        }
        $room = $sessions->firstWhere('ended_at', null)?->livekit_room;
        if ($room !== null && $goes->isNotEmpty()) {
            DB::afterCommit(static fn () => LookAtRoomJob::dispatch($room));
        }

        return $stays->isNotEmpty() && $goes->isEmpty();
    }
}
