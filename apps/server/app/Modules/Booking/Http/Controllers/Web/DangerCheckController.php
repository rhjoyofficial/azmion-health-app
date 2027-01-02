<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Actions\Danger\LeaveEmergency;
use App\Modules\Booking\Http\Requests\DangerCheckRequest;
use App\Modules\Booking\Http\Support\BookingParts;
use App\Modules\Booking\Http\Support\BookingWay;
use App\Modules\Booking\Http\Support\BookPages;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The danger check and the emergency page of the website (plan-WP-12 decisions 7 to 11). */
final class DangerCheckController
{
    /** Holds the id of the check that was just answered with a tick, for the one visit after it. */
    private const string JUST_ANSWERED = 'booking.just_answered';

    /** One danger sign leads to the emergency page and nowhere else; "none of these" goes on to the doctors. */
    public function store(DangerCheckRequest $request, CheckDangerSigns $check, BookingParts $parts, BookingWay $way): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $verdict = $check->handle(AccountPages::user($request), $personId, $request->version(), $request->signs());
        if (! $verdict->isEmergency) {
            // `to` is only a way on: a wrong one never refuses the answer of somebody in danger.
            $to = $request->input('to') === BookingWay::TO_INSTANT ? BookingWay::TO_INSTANT : null;

            return redirect($way->next($personId, $way->doctorId($request->input('doctor')), $to), 303);
        }
        // The back key must not show "you have answered the questions, go on" from before the yes: the browser asks the server anew.
        Inertia::clearHistory();
        $answer = redirect($parts->emergencyUrl($personId), 303);

        return $verdict->checkId === null ? $answer : $answer->with(self::JUST_ANSWERED, $verdict->checkId);
    }

    public function emergency(Request $request, BookPages $pages): Response
    {
        $checkId = $request->session()->get(self::JUST_ANSWERED);

        return AuthPages::render('patient/booking/emergency',
            $pages->emergency($request, AccountPages::user($request), BindPerson::person($request)->id, is_string($checkId) ? $checkId : null));
    }

    /** "I am safe": home, and never on into a booking. */
    public function left(Request $request, LeaveEmergency $leave, string $person, string $check): RedirectResponse
    {
        $request->validate(['to' => ['bail', 'required', 'string', 'in:left']]);
        $leave->handle(AccountPages::user($request), strtolower($person), strtolower($check));

        return redirect('/app', 303);
    }
}
