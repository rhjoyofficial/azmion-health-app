<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Queue;

use App\Models\User;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\QueueEntry;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\NotTheirDoctor;
use App\Modules\Booking\Support\QueuePlace;
use App\Modules\Booking\Support\WaitEstimate;
use App\Modules\Doctors\Enums\ShiftKind;
use App\Modules\Doctors\Support\DutySeats;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Where a patient of "a doctor now" stands, asked every few seconds by the waiting page (plan-WP-12 decisions 35 and 38). Writes nothing. */
final class ReadQueue
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly WaitEstimate $wait,
        private readonly DutySeats $seats,
        private readonly NotTheirDoctor $notTheirs,
    ) {}

    /** @throws NotFoundHttpException not the patient's side, hidden from this viewer, or no instant consult */
    public function handle(User $viewer, string $personId, string $bookingId): QueuePlace
    {
        $this->access->side($viewer, $personId);
        $booking = $this->access->find($viewer, $personId, $bookingId);
        if ($booking->kind !== BookingKind::Instant->value) {
            throw new NotFoundHttpException;
        }
        $entry = QueueEntry::query()->where('booking_id', $booking->id)->first();
        $status = BookingStatus::from($booking->status);
        if ($status === BookingStatus::PendingPayment) {
            return new QueuePlace($booking, null, QueuePlace::UNPAID);
        }
        if ($entry === null || ! in_array($status, [BookingStatus::InQueue, BookingStatus::Assigned, BookingStatus::InCall], true)) {
            return new QueuePlace($booking, $entry, QueuePlace::ENDED);
        }
        if ($status !== BookingStatus::InQueue) {
            return new QueuePlace($booking, $entry, QueuePlace::ASSIGNED);
        }
        $ahead = $this->wait->aheadOf($entry);
        // A doctor who may not or will not take this patient shortens nobody's wait.
        $present = array_values(array_diff($this->seats->present(ShiftKind::InstantGp), $entry->declined_doctor_ids));
        $doctors = count(array_diff($present, $this->notTheirs->of($booking, $present)));

        return new QueuePlace($booking, $entry, QueuePlace::WAITING, $ahead, $doctors === 0 ? null : $this->wait->minutes($ahead, $doctors));
    }
}
