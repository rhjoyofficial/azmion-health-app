<?php

declare(strict_types=1);

namespace App\Modules\Booking\Enums;

/** What a payment did to its booking (plan-WP-12 decision 22). Every answer gives the consult or writes what is owed back. */
enum ConfirmAnswer: string
{
    /** The hold was still ours. */
    case Confirmed = 'confirmed';
    /** This booking has had its answer. Nothing changes, and a second, different payment goes back alone (WP-13). */
    case Already = 'already';
    /** The hold was gone, the time was still free, it is ours again. */
    case Retaken = 'retaken';
    /** The time is gone or has begun, or the person cannot be booked for: everything is owed back. */
    case TooLate = 'too_late';
    /** The patient had cancelled before anything was paid: everything is owed back. */
    case CancelledBefore = 'cancelled_before';

    /** Did this payment buy the consult? */
    public function bought(): bool
    {
        return $this === self::Confirmed || $this === self::Retaken;
    }

    /** Has the booking lost its time with this answer? Then everything goes back. */
    public function lost(): bool
    {
        return $this === self::TooLate || $this === self::CancelledBefore;
    }
}
