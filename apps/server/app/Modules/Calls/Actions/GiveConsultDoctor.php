<?php

declare(strict_types=1);

namespace App\Modules\Calls\Actions;

use App\Core\Time\Clock;
use App\Models\User;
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
        $this->takeOut($consult, $doctorId);
        // The page of the patient asks who their doctor is.
        ConsultMoved::after($consult);
    }

    /**
     * Whoever had the patient before counts for nothing any more: neither as "the doctor was there" nor with their "Start". Their login is
     * compared and not the old `doctor_id`: that follows the booking and names the new doctor already. The look that starts now puts them
     * out of the room and makes their tokens worthless; until the gate opens nobody hears anybody.
     */
    private function takeOut(Consult $consult, ?string $doctorId): void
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
    }
}
