<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** A paid order at a partner that ended, as the money sees it: what it cost, whose money it was, and what is owed back of it. */
final readonly class SaleDebt
{
    /**
     * @param  string  $checkoutId  the basket that bought it
     * @param  int  $partnerTaka  the partner's part of the price, fixed with the payment
     * @param  int  $refundBp  what goes back, of the price
     * @param  string  $reason  a word of `refunds.reason_code`
     */
    public function __construct(
        public string $orderId,
        public string $checkoutId,
        public string $partnerId,
        public int $priceTaka,
        public int $partnerTaka,
        public int $refundBp,
        public string $reason,
    ) {}
}
