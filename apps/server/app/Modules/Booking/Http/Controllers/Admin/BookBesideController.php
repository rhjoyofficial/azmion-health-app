<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Admin;

use App\Core\Http\PublicUrl;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Actions\Danger\LeaveEmergency;
use App\Modules\Booking\Http\Requests\BookRequest;
use App\Modules\Booking\Http\Requests\DangerCheckRequest;
use App\Modules\Booking\Http\Support\BookingWay;
use App\Modules\Booking\Http\Support\BookPages;
use App\Modules\Booking\Http\Support\HelpPages;
use App\Modules\Booking\Support\HelpSessions;
use App\Modules\Booking\Support\OpenHelp;
use App\Modules\Booking\Support\TimeOrder;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * From the danger signs to a time, for the patient beside a health worker (plan-WP-24 decision 24, AD-65). The pages and the Actions are those
 * of the patient; each request proves the open session first (HelpSessions), and all of it is done for the login of the patient.
 */
final readonly class BookBesideController
{
    /** Holds the id of the check that was just answered with a tick, for the one visit after it. */
    private const string JUST_ANSWERED = 'hw.just_answered';

    public function __construct(private HelpSessions $sessions, private HelpPages $pages) {}

    public function home(Request $request, string $session): Response
    {
        return AuthPages::render('admin/hw/session', $this->pages->home($this->help($request, $session)));
    }

    public function start(Request $request, string $session, BookPages $pages): Response
    {
        $help = $this->help($request, $session);

        return AuthPages::render('admin/hw/book-start', $this->pages->twin($help, $pages->start($request, $help->login, $help->personId(), isHelped: true)));
    }

    public function doctors(Request $request, string $session, BookPages $pages): Response
    {
        $help = $this->help($request, $session);

        return AuthPages::render('admin/hw/book-doctors', $this->pages->twin($help, $pages->doctors($request, $help->login, $help->personId(), isHelped: true)));
    }

    public function times(Request $request, string $session, string $doctor, BookPages $pages): Response
    {
        $help = $this->help($request, $session);

        return AuthPages::render('admin/hw/book-times', $this->pages->twin($help, $pages->times($request, $help->login, $help->personId(), $doctor, isHelped: true)));
    }

    public function emergency(Request $request, string $session, BookPages $pages): Response
    {
        $help = $this->help($request, $session);
        $checkId = $request->session()->get(self::JUST_ANSWERED);

        return AuthPages::render('admin/hw/emergency', $this->pages->twin($help, $pages->emergency($request, $help->login, $help->personId(), is_string($checkId) ? $checkId : null, isHelped: true)));
    }

    /** The patient answers, the worker ticks what they say; the check stands under the login of the patient. */
    public function check(DangerCheckRequest $request, string $session, CheckDangerSigns $check, BookingWay $way): RedirectResponse
    {
        $help = $this->help($request, $session);
        $verdict = $check->handle($help->login, $help->personId(), $request->version(), $request->signs());
        if ($verdict->isEmergency) {
            $answer = self::to($help, 'emergency');

            return $verdict->checkId === null ? $answer : $answer->with(self::JUST_ANSWERED, $verdict->checkId);
        }
        $doctorId = $way->doctorId($request->input('doctor'));

        return self::to($help, $doctorId === null ? 'book/doctors' : "book/doctors/{$doctorId}");
    }

    public function left(Request $request, string $session, string $check, LeaveEmergency $leave): RedirectResponse
    {
        $help = $this->help($request, $session);
        $request->validate(['to' => ['bail', 'required', 'string', 'in:left']]);
        $leave->handle($help->login, $help->personId(), strtolower($check));

        return self::to($help);
    }

    public function store(BookRequest $request, string $session, BookConsult $book): RedirectResponse
    {
        $help = $this->help($request, $session);
        $order = $request->order();
        $booking = $book->handle($help->login, $help->personId(), new TimeOrder($order->slotId, $order->mode, $order->feeShownTaka, $order->dangerCheckId, assist: $help->assist));

        return self::to($help, "bookings/{$booking->id}");
    }

    private function help(Request $request, string $session): OpenHelp
    {
        return $this->sessions->open(AccountPages::user($request), $session);
    }

    private static function to(OpenHelp $help, string $path = ''): RedirectResponse
    {
        return redirect(PublicUrl::to($help->at($path)), 303);
    }
}
