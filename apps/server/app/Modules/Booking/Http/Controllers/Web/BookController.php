<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Http\Support\BookingWay;
use App\Modules\Booking\Http\Support\BookPages;
use App\Modules\Booking\Http\Support\ChosenPerson;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * From "is my area served" to a free time (plan-WP-12 decisions 7 to 13). Every page asks BookingAccess::side(): the middleware
 * also lets in somebody the bookings are only shared with, and they book nothing. The pages only show; BookConsult asks everything
 * again.
 */
final class BookController
{
    /** The button on the public page of a doctor names no person: on to the one who was picked last, else to the own first page. */
    public function doctor(Request $request, ChosenPerson $chosen, string $doctor): RedirectResponse
    {
        return redirect(BookingWay::start($chosen->idFor($request, AccountPages::user($request)), strtolower($doctor)));
    }

    public function start(Request $request, BookPages $pages): Response
    {
        return AuthPages::render('patient/booking/start', $pages->start($request, AccountPages::user($request), BindPerson::person($request)->id));
    }

    public function doctors(Request $request, BookPages $pages): Response
    {
        return AuthPages::render('patient/booking/doctors', $pages->doctors($request, AccountPages::user($request), BindPerson::person($request)->id));
    }

    public function times(Request $request, string $person, string $doctor, BookPages $pages): Response
    {
        return AuthPages::render('patient/booking/times', $pages->times($request, AccountPages::user($request), BindPerson::person($request)->id, $doctor));
    }
}
