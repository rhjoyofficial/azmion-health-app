<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Events\BookingMoved;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\BookingMove;
use App\Modules\Calls\Actions\GiveConsultDoctor;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Doctors\Support\SlotDesk;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Takes a confirmed booking to the time an intervention names: another time of the same doctor, or the same time of another one (plan-WP-19
 * decisions 16 and 18). The same writes in the same order as MoveBooking, the only one the database lets through: the booking lets go, the
 * old time is free, the booking takes the new time, the new time is booked. Number, payment, form and voice note stay.
 *
 * Inside the transaction of the caller, who holds both times and the booking, and for whom the new time is held. The intervention is
 * written before: the guard of its table takes only the doctor whom the booking has at that moment.
 */
final class MoveByDoctor
{
    public function __construct(
        private readonly SlotDesk $slots,
        private readonly PassPrice $prices,
        private readonly GiveConsultDoctor $giveDoctor,
        private readonly BookingNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** @param  User|null  $actor  who presses now: the doctor's side, or the patient who said yes; null: the bank has confirmed */
    public function handle(Booking $booking, Intervention $to, ?User $actor): void
    {
        $slotId = $to->newSlotId ?? throw new LogicException('a cancel moves nothing');
        $start = $to->newStart ?? throw new LogicException('a cancel moves nothing');
        $cause = $to->action === DoctorOutOrder::PASS ? DoctorsMove::PASSED : DoctorsMove::MOVED;
        $before = $booking->only(['slot_id', 'scheduled_start', 'doctor_id', 'fee_taka']);

        $booking->transitionTo(BookingStatus::Rescheduled, $cause, $actor);
        $this->slots->free((string) $booking->slot_id);
        $booking->forceFill([
            'slot_id' => $slotId, 'scheduled_start' => $start, 'doctor_out_since' => null, 'doctor_out_called_at' => null, 'doctor_out_called_by' => null,
            ...($cause === DoctorsMove::PASSED ? $this->ofTheNewDoctor($booking, $to) : []),
        ])->transitionTo(BookingStatus::Confirmed, $cause, $actor);
        $this->slots->take($slotId, $booking->id);
        if ($cause === DoctorsMove::PASSED) {
            // The first doctor loses the consult with everything that hangs on it, not only the name on the booking.
            $this->giveDoctor->handle($booking->id, (string) $booking->doctor_id, null, $booking->label);
        }

        // The one who acted for the doctor stands here, also when it was the patient's yes that let it happen: the patient chose no time.
        BookingMove::query()->create([
            'booking_id' => $booking->id, 'from_start' => $before['scheduled_start'], 'to_start' => $start, 'moved_by' => $to->actedBy, 'cause' => $cause, 'moved_at' => $this->clock->now(),
        ]);
        $this->audit->audit('booking.moved', $booking, $before, $booking->only(array_keys($before)), $cause);
        $this->tell($booking, $to, $cause);
        // The one place where others learn that the consult has another time or another doctor. WP-20 listens here: what the AI prepared for
        // the first doctor goes (its PrepareVisitJob).
        DB::afterCommit(static fn () => BookingMoved::dispatch($booking->id));
    }

    /**
     * The doctor, the price and our share. The kind of the price stays: a follow-up pays the other doctor's follow-up price. It is the price
     * of the moment in which it was offered, whatever has changed since.
     *
     * @return array<string, mixed>
     */
    private function ofTheNewDoctor(Booking $booking, Intervention $to): array
    {
        $doctorId = (string) $to->newDoctorId;
        $quote = $this->prices->of($booking, $to);

        return [
            'doctor_id' => $doctorId, 'fee_taka' => $to->newFeeTaka, 'label' => BookingLabel::for($booking->person_id, $doctorId),
            'fee_schedule_id' => $quote?->feeScheduleId, 'platform_fee_bp' => $quote->platformFeeBp ?? $booking->platform_fee_bp,
        ];
    }

    private function tell(Booking $booking, Intervention $to, string $cause): void
    {
        if ($cause === DoctorsMove::MOVED) {
            $this->notices->patient($booking, BookingNotices::OUT_MOVED);
            $this->notices->doctor($booking, BookingNotices::FOR_DOCTOR_MOVED_BY_US);

            return;
        }
        $this->notices->patient($booking, BookingNotices::OUT_PASSED);
        $this->notices->doctor($booking, BookingNotices::FOR_DOCTOR_NEW);
        $this->notices->formerDoctor($booking, $to->doctorId, BookingNotices::FOR_DOCTOR_GIVEN_AWAY);
    }
}
