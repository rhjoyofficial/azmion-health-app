<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Models\User;
use App\Modules\Booking\Enums\RefundReason;

/**
 * Who cancels a booking and with what (plan-WP-12 decisions 29 to 31). CancelBooking takes the share from the rule by this and
 * never from the browser: $shareShown is only compared, so nobody gets less than they were shown.
 */
final readonly class CancelBy
{
    private function __construct(
        public RefundReason $reason,
        public ?User $user = null,
        /** The share the page showed, in basis points; null for an unpaid booking. */
        public ?int $shareShown = null,
        /** `original_method` or `wallet`; only the patient's side is asked, and only when something comes back. */
        public ?string $refundTo = null,
        /** The office gives everything back whatever the rule says. */
        public bool $giveAll = false,
        /** The words of the staff member. */
        public ?string $words = null,
        /** The version of the booking the page held; null for the system, which reads it under the lock. */
        public ?string $version = null,
    ) {}

    /** The patient's side. The caller has asked BookingAccess::side(); the Action asks it again under the locks. */
    public static function side(User $user, ?int $shareShown, ?string $refundTo, string $version): self
    {
        return new self(RefundReason::PatientCancel, $user, $shareShown, $refundTo, version: $version);
    }

    /** The patient's side on the waiting page, which asks the server every few seconds and holds no version: the share it showed guards it. */
    public static function leave(User $user, ?int $shareShown, ?string $refundTo): self
    {
        return new self(RefundReason::PatientCancel, $user, $shareShown, $refundTo);
    }

    /** The office, with `booking.bookings.change`. $giveAll false: what the rule gives the patient now. */
    public static function office(User $user, bool $giveAll, ?int $shareShown, string $words, string $version): self
    {
        return new self(RefundReason::OfficeCancel, $user, $shareShown, giveAll: $giveAll, words: $words, version: $version);
    }

    /** Nobody answered until the start of a consult whose doctor cannot come: everything back (decision 31). */
    public static function doctorOut(): self
    {
        return new self(RefundReason::DoctorUnavailable, giveAll: true);
    }
}
