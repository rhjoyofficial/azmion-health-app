<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Modules\Payments\Models\Payment;

/**
 * Where a browser goes after the page of the bank. A booking that a health worker made with the patient may be paid on the phone of either of
 * the two, and the bank does not say on which: such a browser goes by way of a door that asks who is there (plan-WP-24 decision 26).
 */
final readonly class WayBack
{
    public function __construct(private Purposes $purposes) {}

    public function of(Payment $payment): string
    {
        $basket = $payment->checkout;

        return $this->purposes->of($basket->purpose_type)->facts($basket->purpose_id)->isHelped ? "/payments/{$payment->id}/back" : PayAddress::wait($payment->id);
    }
}
