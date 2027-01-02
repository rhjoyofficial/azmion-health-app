<?php

declare(strict_types=1);

namespace App\Modules\Booking\Support;

use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Models\Booking;
use App\Modules\DoctorPortal\Support\Intervention;
use App\Modules\Payments\Contracts\FeeLookup;
use App\Modules\Payments\Contracts\FeeQuote;

/**
 * The price row and our share of a pass, as they were at the moment of the pass (plan-WP-19 decision 16). The patient may say yes half an
 * hour later: whatever has changed in the fee table since then, the offer stands as it was made. The kind of the price stays that of the
 * booking: a follow-up pays the other doctor's follow-up price.
 */
final class PassPrice
{
    public function __construct(private readonly FeeLookup $fees) {}

    /** Null when the row of that moment cannot be found with that price. The fee itself stands on the intervention. */
    public function of(Booking $booking, Intervention $pass): ?FeeQuote
    {
        $quote = $this->fees->for((string) $pass->newDoctorId, (string) $booking->speciality_id, BookingKindRule::feeKind(BookingKind::from($booking->kind)), $booking->mode, $pass->createdAt);

        return $quote?->feeTaka === $pass->newFeeTaka ? $quote : null;
    }
}
