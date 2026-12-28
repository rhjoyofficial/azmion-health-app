<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

/** The next step of a payment: a page to go to (`redirect`, with its address). */
final readonly class PaymentStep
{
    private function __construct(public string $kind, public ?string $url = null) {}

    public static function redirect(string $url): self
    {
        return new self('redirect', $url);
    }
}
