<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Actions\Danger\LeaveEmergency;
use App\Modules\Booking\Http\Middleware\InOpenSession;
use App\Modules\Booking\Http\Requests\BookRequest;
use App\Modules\Booking\Http\Requests\DangerCheckRequest;
use App\Modules\Booking\Http\Support\BookingWay;
use App\Modules\Booking\Http\Support\BookPages;
use App\Modules\Booking\Http\Support\HelpPages;
use App\Modules\Booking\Support\OpenHelp;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * From the danger signs to a time, for the patient beside a health worker (plan-WP-24 decision 24, AD-65). The pages and the Actions are those
 * of the patient; each address stands behind InOpenSession, and all of it is done for the login of the patient.
 */
final readonly class BookBesideController
{
    /** Holds the id of the check that was just answered with a tick, for the one visit after it. */
    private const string JUST_ANSWERED = 'hw.just_answered';

    public function home(Request $request, string $session, HelpPages $twins): Response
    {
        return AuthPages::render('admin/hw/session', $twins->home(InOpenSession::help($request)));
    }

    public function start(Request $request, string $session, BookPages $pages, HelpPages $twins): Response
    {
        $help = InOpenSession::help($request);

        return AuthPages::render('admin/hw/book-start', $twins->twin($help, $pages->start($request, $help->login, $help->personId(), isHelped: true)));
    }

    public function doctors(Request $request, string $session, BookPages $pages, HelpPages $twins): Response
    {
        $help = InOpenSession::help($request);

        return AuthPages::render('admin/hw/book-doctors', $twins->twin($help, $pages->doctors($request, $help->login, $help->personId(), isHelped: true)));
    }

    public function times(Request $request, string $session, string $doctor, BookPages $pages, HelpPages $twins): Response
    {
        $help = InOpenSession::help($request);

        return AuthPages::render('admin/hw/book-times', $twins->twin($help, $pages->times($request, $help->login, $help->personId(), $doctor, isHelped: true)));
    }

    public function emergency(Request $request, string $session, BookPages $pages, HelpPages $twins): Response
    {
        $help = InOpenSession::help($request);
        $checkId = $request->session()->get(self::JUST_ANSWERED);

        return AuthPages::render('admin/hw/emergency', $twins->twin($help, $pages->emergency($request, $help->login, $help->personId(), is_string($checkId) ? $checkId : null, isHelped: true)));
    }

    /** The patient answers, the worker ticks what they say; the check stands under the login of the patient. */
    public function check(DangerCheckRequest $request, string $session, CheckDangerSigns $check, BookingWay $way): RedirectResponse
    {
        $help = InOpenSession::help($request);
        $verdict = $check->handle($help->login, $help->personId(), $request->version(), $request->signs());
        if ($verdict->isEmergency) {
            // The back key must not show the questions as answered: the browser asks the server anew.
            Inertia::clearHistory();
            $answer = self::to($help, 'emergency');

            return $verdict->checkId === null ? $answer : $answer->with(self::JUST_ANSWERED, $verdict->checkId);
        }
        $doctorId = $way->doctorId($request->input('doctor'));

        return self::to($help, $doctorId === null ? 'book/doctors' : "book/doctors/{$doctorId}");
    }

    public function left(Request $request, string $session, string $check, LeaveEmergency $leave): RedirectResponse
    {
        $help = InOpenSession::help($request);
        $request->validate(['to' => ['bail', 'required', 'string', 'in:left']]);
        $leave->handle($help->login, $help->personId(), strtolower($check));

        return self::to($help);
    }

    public function store(BookRequest $request, string $session, BookConsult $book): RedirectResponse
    {
        $help = InOpenSession::help($request);
        $order = $request->order();
        $booking = $book->handle($help->login, $help->personId(), new TimeOrder($order->slotId, $order->mode, $order->feeShownTaka, $order->dangerCheckId, assist: $help->assist));

        return self::to($help, "bookings/{$booking->id}");
    }

    private static function to(OpenHelp $help, string $path = ''): RedirectResponse
    {
        return redirect(PublicUrl::to($help->at($path)), 303);
    }
}
