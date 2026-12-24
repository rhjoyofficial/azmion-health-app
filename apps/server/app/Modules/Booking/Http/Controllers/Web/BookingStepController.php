<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Actions\Booking\PayByPractice;
use App\Modules\Booking\Http\Requests\ConsultConsentRequest;
use App\Modules\Booking\Http\Requests\PracticePayRequest;
use Illuminate\Http\RedirectResponse;
use Inertia\Inertia;

/** The yes to the consult and the practice payment (plan-WP-12 decisions 23 and 25). Both go back to the page of the booking. */
final class BookingStepController
{
    public function consent(ConsultConsentRequest $request, string $person, string $booking, GiveBookingConsent $give): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $give->handle(AccountPages::user($request), $personId, $booking, $request->integer('version'), $request->string('shown_locale')->toString());

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking], 303);
    }

    public function pay(PracticePayRequest $request, string $person, string $booking, PayByPractice $pay): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $answer = $pay->handle(AccountPages::user($request), $personId, $booking, $request->paid());
        Inertia::flash('toast', ['type' => $answer->lost() ? 'error' : 'success', 'message' => Words::get("booking.paid.{$answer->value}")]);

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking], 303);
    }
}
