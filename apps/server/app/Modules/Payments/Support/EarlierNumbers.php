<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Contracts\BankRefund;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\RefundOrder;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Refund;

/**
 * A refund that is tried again has a number at the bank for every try (plan-WP-13 decisions 24 and 25). An earlier one may be paid after
 * all, long after two people read "not arrived" in the panel. Asked before the next one is sent, and when the newest came to nothing. No row
 * is held while the bank is asked.
 */
final readonly class EarlierNumbers
{
    public function __construct(private GatewayBinding $gateways) {}

    /** `done`: one of them has reached the patient, with its number at the bank. `processing`: one is on its way. Null: none, as far as the bank says. */
    public function ask(Refund $refund): ?BankRefund
    {
        $payment = $refund->payment;
        if ($refund->retry_of_id === null || $payment === null) {
            return null;
        }
        $onItsWay = null;
        foreach ($this->before($refund) as $earlier) {
            $order = new RefundOrder((string) $earlier->gateway_refund_no, (string) $payment->gateway_bank_tran_id, $earlier->cash_taka, $earlier->gateway_refund_ref);
            try {
                $answer = $this->gateways->for($payment->gateway)->refundState($order);
            } catch (GatewayFailed) {
                continue; // Cancelled, or no answer: this one says nothing about the money.
            }
            if ($answer->state === 'done') {
                return new BankRefund('done', $answer->bankRef ?? $earlier->gateway_refund_ref ?? $earlier->gateway_refund_no);
            }
            $onItsWay ??= $answer->state === 'processing' ? $answer : null;
        }

        return $onItsWay;
    }

    /** @return list<Refund> the tries before this one that were sent, newest first */
    private function before(Refund $refund): array
    {
        $rows = Refund::query()->where('checkout_id', $refund->checkout_id)->get()->keyBy('id');
        $sent = [];
        for ($one = $rows->get((string) $refund->retry_of_id); $one !== null; $one = $rows->get((string) $one->retry_of_id)) {
            if ($one->gateway_refund_no !== null) {
                $sent[] = $one;
            }
        }

        return $sent;
    }
}
