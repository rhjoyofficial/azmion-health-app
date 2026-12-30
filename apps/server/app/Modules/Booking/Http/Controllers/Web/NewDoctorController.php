<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\DoctorOut\AgreeToNewTime;
use App\Modules\Booking\Actions\DoctorOut\AnswerPass;
use App\Modules\Booking\Http\Requests\AcceptDoctorRequest;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Http\Support\DoctorOutPart;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response as Page;
use Symfony\Component\HttpFoundation\Response;

/** The doctor could not come: another doctor or another time, and the answer of the patient's side (plan-WP-19 decisions 17 and 18). */
final class NewDoctorController
{
    public function show(Request $request, string $person, string $booking, BookingAccess $access, DoctorOutPart $part, BookingParts $parts): Page|RedirectResponse
    {
        $viewer = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $access->side($viewer, $personId);
        $props = $part->page($viewer, $access->find($viewer, $personId, $booking));

        // Answered, over, or chosen anew, also behind the button "back": the booking says how it stands.
        if ($props === null) {
            // Why an answer was refused is for the page the person sees, not for this step.
            $refused = $request->session()->get('errors')?->first('form');
            if (is_string($refused) && $refused !== '') {
                Inertia::flash('toast', ['type' => 'info', 'message' => $refused]);
            }

            return self::toBooking($personId, $booking);
        }

        return AuthPages::render('patient/booking/new-doctor', [...$props, 'barName' => $parts->nameInBar(BindPerson::basis($request), $personId)]);
    }

    public function accept(AcceptDoctorRequest $request, string $person, string $booking, AnswerPass $answer): Response
    {
        [$user, $personId] = [AccountPages::user($request), BindPerson::person($request)->id];
        if (! $request->paysNow()) {
            $answer->payLater($user, $personId, $booking, $request->offerId(), $request->shownConsent());

            return self::done($personId, $booking, 'accepted');
        }
        $started = $answer->payNow($user, $personId, $booking, $request->offerId(), $request->shownConsent(), $request->boolean('use_wallet'), $request->integer('total'), $request->boolean('instead'));

        return $started->address !== null ? Inertia::location($started->address) : self::done($personId, $booking, 'accepted');
    }

    public function decline(Request $request, string $person, string $booking, AnswerPass $answer): RedirectResponse
    {
        $offerId = $request->validate(['offer_id' => ['bail', 'required', 'string', 'uuid']])['offer_id'];
        $personId = BindPerson::person($request)->id;
        $answer->decline(AccountPages::user($request), $personId, $booking, $offerId);

        return self::done($personId, $booking, 'declined');
    }

    public function agree(Request $request, string $person, string $booking, AgreeToNewTime $agree): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $agree->handle(AccountPages::user($request), $personId, $booking);

        return self::done($personId, $booking, 'agreed');
    }

    private static function done(string $personId, string $bookingId, string $toast): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("booking_new_doctor.toast.{$toast}")]);

        return self::toBooking($personId, $bookingId);
    }

    private static function toBooking(string $personId, string $bookingId): RedirectResponse
    {
        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $bookingId], 303);
    }
}
