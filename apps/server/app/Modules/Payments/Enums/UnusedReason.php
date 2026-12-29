<?php

declare(strict_types=1);

namespace App\Modules\Payments\Enums;

/** payments.unused_reason: why paid money bought nothing (plan-WP-13 decision 13). */
enum UnusedReason: string
{
    case TooLate = 'too_late';
    case CancelledBefore = 'cancelled_before';
    case PaidTwice = 'paid_twice';
    case BasketChanged = 'basket_changed';
    case HeldRefused = 'held_refused';

    /** The word of the refund row that gives it back. */
    public function refundReason(): string
    {
        return match ($this) {
            self::TooLate, self::CancelledBefore => 'hold_expired_paid',
            self::PaidTwice => 'paid_twice',
            self::BasketChanged => 'basket_changed',
            self::HeldRefused => 'held_refused',
        };
    }
}
