<?php

declare(strict_types=1);

namespace App\Modules\Booking\Contracts;

/**
 * How a booking gets paid (plan-WP-12 decision 23). WP-12 binds Defaults\PracticePayments, which is open only on a developer's
 * computer; WP-13 binds its checkout.
 *
 * Before a payment STARTS the door asks Support\YesBeforePaying::assertGiven(): whoever may say yes to the consult has said it, else
 * 409 consult_consent_due and the page shows the tick. Once money has come in nobody asks that any more: whoever learns that a booking
 * is paid calls ConfirmBooking and nothing else, and it never refuses.
 */
interface PaymentDoor
{
    /** Can a held time be paid at all? No means: no time is held and the page says "booking opens soon", for a price of 0 too. */
    public function isOpen(): bool;

    /** What the patient does next to pay this booking. */
    public function next(string $bookingId): PaymentStep;
}
