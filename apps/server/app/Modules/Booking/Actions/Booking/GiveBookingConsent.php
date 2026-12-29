<?php

declare(strict_types=1);

namespace App\Modules\Booking\Actions\Booking;

use App\Models\User;
use App\Modules\Accounts\Actions\Consent\GiveConsultConsent;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Calls\Support\ConsultFacts;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The yes to the consult of this booking: finds the consult through its booking and its person, Accounts does the rest. */
final class GiveBookingConsent
{
    public function __construct(
        private readonly BookingAccess $access,
        private readonly ConsultFacts $consults,
        private readonly GiveConsultConsent $give,
    ) {}

    /** @return string the id of the row of evidence */
    public function handle(User $giver, string $personId, string $bookingId, int $version, string $shownLocale): string
    {
        $this->access->side($giver, $personId);
        $consult = $this->consults->of($this->access->find($giver, $personId, $bookingId)->id) ?? throw new NotFoundHttpException;

        return $this->give->handle($giver, $personId, $consult['id'], $version, $shownLocale);
    }
}
