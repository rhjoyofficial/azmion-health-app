<?php

declare(strict_types=1);

namespace App\Modules\Payments\Contracts;

/** What a payment company is told to open a page: decision 50 of plan-WP-13 is the whole list. No booking, doctor or speciality. */
final readonly class PaymentOrder
{
    public function __construct(
        public string $paymentId,
        public string $tranId,
        public int $amountTaka,
        #[\SensitiveParameter] public string $payerName,
        #[\SensitiveParameter] public ?string $payerPhone,
    ) {}
}
