<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Calls\Support\ConsultFacts;
use App\Modules\DoctorPortal\Support\Interventions;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The yes to the consult of this booking: finds the consult through its booking and its person, Accounts does the rest. */
final class GiveBookingConsent
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly ConsultFacts $consults,
        private readonly GiveConsultConsent $give,
        private readonly Interventions $interventions,
    ) {}

    /** @return string the id of the row of evidence */
    public function handle(User $giver, string $personId, string $bookingId, int $version, string $shownLocale): string
    {
        $this->access->side($giver, $personId);
        $booking = $this->access->find($giver, $personId, $bookingId);
        $consult = $this->consults->of($booking->id) ?? throw new NotFoundHttpException;
        // Another doctor is offered: a yes now would be to nobody certain. It goes with the answer to the offer.
        if ($this->interventions->pendingOf($booking->id) !== null) {
            throw new BookingProblem('offer_waits');
        }

        return $this->give->handle($giver, $personId, $consult['id'], $version, $shownLocale);
    }
}
