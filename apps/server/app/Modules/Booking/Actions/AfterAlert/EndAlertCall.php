<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\AfterAlert;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Enums\BookingStatus;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\CallBooking;
use App\Modules\Calls\Actions\MoveConsult;
use LogicException;

/**
 * The call after a dangerous value that never came about is over (plan-WP-19 decision 21). The patient hears nothing of it: they booked
 * nothing, and what counts for them is what the doctor writes about the alert.
 */
final class EndAlertCall
{
    /** Why it ended, in the history of the booking. */
    public const string NOT_HELD = 'alert_call_not_held';

    public function __construct(
        private readonly CallBooking $bookings,
        private readonly MoveConsult $moveConsult,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /** Inside a transaction. A call in which the two have heard each other stays as it is. */
    public function handle(string $bookingId, User $doctor): void
    {
        $this->bookings->lock($bookingId);
        $booking = Booking::query()->findOrFail($bookingId);
        if ($booking->kind !== BookingKind::AlertFollowup->value) {
            throw new LogicException("booking {$bookingId} does not follow an alert");
        }
        if ($booking->status !== BookingStatus::Confirmed->value) {
            return;
        }
        $after = ['cancelled_at' => $this->clock->now(), 'cancelled_by' => $doctor->id];
        $booking->forceFill($after)->transitionTo(BookingStatus::Cancelled, self::NOT_HELD, $doctor);
        $this->moveConsult->handle($bookingId, 'cancelled');
        $this->audit->audit('booking.cancelled', $booking, ['status' => BookingStatus::Confirmed->value], ['status' => $booking->status, ...$after]);
    }
}
