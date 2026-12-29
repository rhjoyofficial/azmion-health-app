<?php

declare(strict_types=1);

namespace App\Modules\Payments\Listeners;

use App\Core\Notify\NotificationLink;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Events\CheckoutPaid;
use App\Modules\Payments\Events\MoneyNeedsYou;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\MoneyNotices;

/** One notice per thing that happened to the money of a basket (plan-WP-13 decision 49). */
final class TellAboutMoney
{
    public function __construct(private readonly MoneyNotices $notices) {}

    public function paid(CheckoutPaid $event): void
    {
        $this->notices->payer($event->checkoutId, MoneyNotices::PAID, $event->checkoutId);
    }

    public function held(MoneyNeedsYou $event): void
    {
        $payment = Payment::query()->findOrFail($event->paymentId);
        $this->notices->payer($payment->checkout_id, $payment->hold_reason === HoldReason::Risk->value ? MoneyNotices::CHECKING : MoneyNotices::WRONG_SUM, $payment->id);
        $this->notices->finance('payments.held_payments.decide', MoneyNotices::FOR_FINANCE_HELD, new NotificationLink('payment', $payment->id));
    }

    /** What goes into the wallet is there at once: done() says so, and one notice is enough. */
    public function decided(RefundDecided $event): void
    {
        $refund = Refund::query()->findOrFail($event->refundId);
        if ($refund->to_send_taka > 0) {
            $this->notices->payer($refund->checkout_id, MoneyNotices::REFUND_ON_ITS_WAY, $refund->id);
        }
    }

    /** `cash_taka` is what went back the way it was paid. `to_send_taka` is 0 again on every row that is done. */
    public function done(RefundDone $event): void
    {
        $refund = Refund::query()->findOrFail($event->refundId);
        $this->notices->payer($refund->checkout_id, $refund->cash_taka > 0 ? MoneyNotices::REFUND_ARRIVED : MoneyNotices::REFUND_IN_WALLET, $refund->id);
    }
}
