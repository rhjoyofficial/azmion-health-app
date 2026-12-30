<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;

/** What the waiting page says about one payment (`PaymentStateAnswer.ends`). "Paid" stands only on what the server has booked. */
final class PaymentEnd
{
    /** @return 'asking'|'paid'|'failed'|'held'|'wrong_sum'|'unused'|'over' */
    public static function of(Payment $payment): string
    {
        return match (PaymentStatus::from($payment->status)) {
            PaymentStatus::Initiated, PaymentStatus::Pending => 'asking',
            // Another sum or currency than ours can never buy it: it goes back, and the payer may pay anew at once.
            PaymentStatus::OnHold => $payment->hold_reason === HoldReason::Risk->value ? 'held' : 'wrong_sum',
            // Money that bought nothing: too late, a second one, or a booking that was cancelled before. It goes back.
            PaymentStatus::Paid, PaymentStatus::Refunded, PaymentStatus::PartiallyRefunded => $payment->unused_reason === null ? 'paid' : 'unused',
            PaymentStatus::Failed => 'failed',
            PaymentStatus::Cancelled, PaymentStatus::Expired, PaymentStatus::Closed => 'over',
        };
    }
}
