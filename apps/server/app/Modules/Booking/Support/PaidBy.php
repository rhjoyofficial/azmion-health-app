<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

/**
 * What paid for a booking, as ConfirmBooking is told it: the practice button, a price of 0, or a checkout of WP-13. The word
 * goes into the history row; no payment detail does.
 */
final readonly class PaidBy
{
    private function __construct(public string $word, public ?string $checkoutId = null) {}

    public static function practice(): self
    {
        return new self('practice');
    }

    public static function free(): self
    {
        return new self('free');
    }

    /** WP-13, after a payment was verified. */
    public static function checkout(string $checkoutId): self
    {
        return new self('paid', $checkoutId);
    }
}
