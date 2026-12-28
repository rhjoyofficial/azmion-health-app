<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;

/** What the waiting page says about one payment (`PaymentStateAnswer.ends`). "Paid" stands only on what the server has booked. */
final class PaymentEnd
{
    /** @return 'asking'|'paid'|'failed'|'held'|'unused'|'over' */
    public static function of(Payment $payment): string
    {
        return match (PaymentStatus::from($payment->status)) {
            PaymentStatus::Initiated, PaymentStatus::Pending => 'asking',
            PaymentStatus::OnHold => 'held',
            // Money that bought nothing: too late, a second one, or a booking that was cancelled before. It goes back.
            PaymentStatus::Paid, PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded => $payment->unused_reason === null ? 'paid' : 'unused',
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Cancelled, PaymentStatus::Expired, PaymentStatus::Closed => 'over',
        };
    }
}
