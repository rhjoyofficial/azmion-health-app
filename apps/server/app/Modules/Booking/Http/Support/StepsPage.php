<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Support;

use App\Models\User;
use App\Modules\Booking\Models\Booking;
use LogicException;

/**
 * The props of `patient/booking/steps`. BookingController::show() of group B renders the page for the patient's side while the
 * booking waits for its payment.
 *
 * NOT BUILT YET: the lead fixed the signature, so that group B writes against it; group C fills it in.
 */
final class StepsPage
{
    /** @return array<string, mixed> BookingStepsPage of types/booking-pages.d.ts */
    public function props(User $viewer, Booking $booking): array
    {
        throw new LogicException("group C of WP-12a builds the steps of {$booking->id} for {$viewer->id}");
    }
}
