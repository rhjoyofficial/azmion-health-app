<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Audit\AuditLogger;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Payment;

/** The one place that changes the state of a payment, so that no change is without its line in the log. The caller holds the basket and the row. */
final class PaymentState
{
    public function __construct(private readonly AuditLogger $audit) {}

    /**
     * @param  array<string, mixed>  $values  what changes with it. The address of the bank page goes with every change but the one that brings it
     */
    public function change(Payment $payment, PaymentStatus $status, array $values = []): void
    {
        $before = $payment->exists ? $payment->getOriginal('status') : null;
        $payment->forceFill(['page_address_enc' => null, ...$values, 'status' => $status->value])->save();
        $this->audit->audit('payment.'.$payment->status, $payment, ['status' => $before], ['status' => $payment->status, 'hold_reason' => $payment->hold_reason,
            'unused_reason' => $payment->unused_reason, 'amount_taka' => $payment->amount_taka, 'checkout_id' => $payment->checkout_id]);
    }
}
