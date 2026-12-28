<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** What goes back in one basket: one row in `refunds`. */
final readonly class RefundPart
{
    /**
     * @param  int  $fromPaymentTaka  the part that came by card or bKash; the rest came from the wallet
     * @param  int  $cashTaka  the part that the bank sends; the rest goes into the wallet of the payer
     */
    public function __construct(
        public string $checkoutId,
        public string $payerId,
        public ?string $paymentId,
        public int $amountTaka,
        public int $fromPaymentTaka,
        public int $cashTaka,
    ) {}

    public function walletTaka(): int
    {
        return $this->amountTaka - $this->cashTaka;
    }
}
