<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Accounts\Support\BookablePerson;
use App\Modules\Booking\Contracts\Presence;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Enums\NoShowParty;
use App\Modules\Booking\Enums\RefundReason;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Models\NoShowRecord;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Payments\Contracts\BookingDebt;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\RefundDoor;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * What a booking owes its patient, written and read (plan-WP-12 decision 29, plan-WP-13 decision 21). The debt is a share of the price
 * and is written once, by a cancel, by a payment that came too late, or through owe(); the Payments module settles it and stamps it here.
 */
final class BookingMoney implements BookingDebts, RefundDoor
{
    /** The reasons of WP-16 and WP-17. Every other debt is written where the booking ends. */
    private const array DOOR = [RefundReason::CallNotEnough, RefundReason::ConsentRefused, RefundReason::CallNotStarted];

    /** Nothing of the price moves any more to another doctor. */
    private const array OVER = [BookingStatus::Completed, BookingStatus::Cancelled, BookingStatus::NoShowPatient, BookingStatus::NoShowDoctor, BookingStatus::Expired];

    public function __construct(private readonly BookablePerson $bookable, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    public function owe(string $bookingId, int $basisPoints, string $reason): bool
    {
        $why = RefundReason::tryFrom($reason);
        if ($basisPoints < 1 || $basisPoints > RefundShare::ALL || ! in_array($why, self::DOOR, true)) {
            throw new InvalidArgumentException('this debt is not written through the door');
        }

        return DB::transaction(function () use ($bookingId, $basisPoints, $why): bool {
            $booking = $this->write($bookingId);
            if ($booking === null || $booking->refund_decided_at !== null || in_array($booking->status, ['pending_payment', 'expired'], true)) {
                return false;
            }
            $owed = ['refund_bp' => $basisPoints, 'refund_reason' => $why->value, 'refund_decided_at' => $this->clock->now()];
            $booking->forceFill($owed)->save();
            $this->audit->audit('booking.refund_owed', $booking, [], $owed);

            return true;
        });
    }

    public function waiting(int $limit, ?string $after = null): array
    {
        return array_values(Booking::query()->whereNotNull('refund_decided_at')->whereNull('refund_settled_at')
            ->when($after !== null, static fn ($query) => $query->where('id', '>', $after))->orderBy('id')->limit($limit)->pluck('id')->map(strval(...))->all());
    }

    public function isAnyWaiting(array $bookingIds): bool
    {
        return Booking::query()->whereKey($bookingIds)->where('refund_bp', '>', 0)->whereNotNull('refund_decided_at')->whereNull('refund_settled_at')->exists();
    }

    public function lock(string $bookingId): ?BookingDebt
    {
        $booking = $this->write($bookingId);
        $overruled = $booking === null ? null : $this->overruled($booking);

        return $booking === null ? null : new BookingDebt(
            bookingId: $booking->id,
            personId: $booking->person_id,
            feeTaka: $booking->fee_taka,
            refundBp: $booking->refund_bp,
            ruleBp: $this->ruleBp($booking, $overruled),
            reason: $booking->refund_reason,
            refundTo: $booking->refund_to,
            decidedBy: $overruled->overridden_by ?? $booking->cancelled_by,
            isSettled: $booking->refund_settled_at !== null,
            personIsBookable: $this->bookable->is($booking->person_id),
            isOver: in_array(BookingStatus::from($booking->status), self::OVER, true),
        );
    }

    public function cut(string $bookingId, int $paidBp, string $why): void
    {
        $booking = Booking::query()->findOrFail($bookingId);
        $this->audit->audit('booking.refund_cut', $booking, ['refund_bp' => $booking->refund_bp], ['refund_bp' => $paidBp], $why);
    }

    public function settled(string $bookingId): void
    {
        $booking = Booking::query()->findOrFail($bookingId);
        $booking->forceFill(['refund_settled_at' => $this->clock->now()])->save();
        $this->audit->audit('booking.refund_settled', $booking, [], ['refund_settled_at' => $booking->refund_settled_at]);
    }

    /** A row that is only locked does not stop the later one at REPEATABLE READ, so it is written without a change. */
    private function write(string $bookingId): ?Booking
    {
        DB::update('UPDATE bookings SET updated_at = updated_at WHERE id = ?', [$bookingId]);

        return Booking::query()->find($bookingId);
    }

    /** The no-show behind this debt, when a person overruled it: then the share is theirs and not the one of the rule. */
    private function overruled(Booking $booking): ?NoShowRecord
    {
        $party = match ($booking->refund_reason) {
            RefundReason::DoctorNoShow->value => NoShowParty::Doctor,
            RefundReason::PatientNoShow->value => NoShowParty::Patient,
            default => null,
        };

        return $party === null ? null : NoShowRecord::query()->where('booking_id', $booking->id)->where('party', $party->value)->whereNotNull('overridden_at')->first();
    }

    /**
     * What the rules alone would have given at the moment of the cancel. The office may give more; then a second person may have to agree.
     * Whether the doctor could come is read from the mark of that day, not asked again: a leave may have been taken back since.
     */
    private function ruleBp(Booking $booking, ?NoShowRecord $overruled): ?int
    {
        if ($overruled !== null) {
            return min($booking->refund_bp ?? 0, NoShowParty::from($overruled->party)->owed(RuleSnapshot::of($booking), isset($overruled->rule_snapshot[NoShowParty::FREE_AFTER_MOVE]))->bp);
        }
        if ($booking->refund_reason !== RefundReason::OfficeCancel->value || $booking->cancelled_at === null) {
            return $booking->refund_bp;
        }
        if ($booking->scheduled_start === null) {
            $entry = QueueEntry::query()->where('booking_id', $booking->id)->first();

            return min($booking->refund_bp ?? 0, RefundRule::leavesQueue($booking, $entry, $booking->cancelled_at, Presence::Unknown)->bp);
        }

        return min($booking->refund_bp ?? 0, RefundRule::patientCancels($booking, $booking->moves()->get(), $booking->cancelled_at, $booking->doctor_out_since !== null)->bp);
    }
}
