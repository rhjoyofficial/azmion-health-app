<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Http\Requests\ConsultConsentRequest;
use Illuminate\Http\RedirectResponse;

/** The yes to the consult (plan-WP-12 decision 25). It goes back to the page of the booking. */
final class BookingStepController
{
    public function consent(ConsultConsentRequest $request, string $person, string $booking, GiveBookingConsent $give): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $give->handle(AccountPages::user($request), $personId, $booking, $request->integer('version'), $request->string('shown_locale')->toString());

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking], 303);
    }
}
