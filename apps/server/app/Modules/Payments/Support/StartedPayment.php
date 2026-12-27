<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

/** What a tap on "pay" led to: the page of the payment company, or a basket that is paid already (nothing was left for the bank). */
final readonly class StartedPayment
{
    /** @param string|null $address null: paid */
    public function __construct(public string $checkoutId, public ?string $paymentId = null, #[\SensitiveParameter] public ?string $address = null) {}

    public function isPaid(): bool
    {
        return $this->address === null;
    }
}
