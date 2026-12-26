<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** `bookings.status` (plan-WP-12 decision 21). The allowed moves stand in Models\Booking::statusTransitions(). */
enum BookingStatus: string
{
    case PendingPayment = 'pending_payment';
    case Confirmed = 'confirmed';
    case InQueue = 'in_queue';
    case Assigned = 'assigned';
    case InCall = 'in_call';
    case Completed = 'completed';
    case Cancelled = 'cancelled';
    case Rescheduled = 'rescheduled';
    case NoShowPatient = 'no_show_patient';
    case NoShowDoctor = 'no_show_doctor';
    case Expired = 'expired';

    /** The booking keeps its time: the words of the UNIQUE index on slot_id and of bookings_slot_guard. */
    public const array LIVE = ['pending_payment', 'confirmed', 'in_queue', 'assigned', 'in_call', 'completed'];

    /** Paid or not, the consult is still to come or runs now: what counts for a clash of times. */
    public const array AHEAD = ['pending_payment', 'confirmed', 'in_queue', 'assigned', 'in_call'];

    /** Paid and not begun: what a move, a cancel and "the doctor cannot come" work on. */
    public const array PAID_AHEAD = ['confirmed', 'in_queue', 'assigned'];

    /** @return list<string> */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }

    public function isLive(): bool
    {
        return in_array($this->value, self::LIVE, true);
    }
}
