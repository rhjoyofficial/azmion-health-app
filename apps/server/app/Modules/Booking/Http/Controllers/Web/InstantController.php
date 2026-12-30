<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Directory\DoctorNow;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Queue\JoinQueue;
use App\Modules\Booking\Actions\Queue\ReadQueue;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Http\Requests\JoinQueueRequest;
use App\Modules\Booking\Http\Requests\LeaveQueueRequest;
use App\Modules\Booking\Http\Support\BookingWay;
use App\Modules\Booking\Http\Support\ChosenPerson;
use App\Modules\Booking\Http\Support\InstantPages;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\QueuePlace;
use App\Modules\Booking\Support\RunningInstant;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** "A doctor now" for the patient (plan-WP-12 decisions 34 to 40): what it costs and how long it takes, joining, waiting and leaving. */
final class InstantController
{
    /** The menu and the website name no person: on to the one who was picked last. */
    public function menu(Request $request, ChosenPerson $chosen, DoctorNow $offer): RedirectResponse
    {
        $personId = $chosen->idFor($request, AccountPages::user($request));

        return redirect($offer->isOffered() ? BookingWay::instant($personId) : BookingWay::start($personId));
    }

    /** Not sold: the usual booking. Whoever stands in the line already keeps this page, it leads back to their place. */
    public function start(Request $request, BookingAccess $access, DoctorNow $offer, RunningInstant $running, InstantPages $pages): Response|RedirectResponse
    {
        $viewer = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $access->side($viewer, $personId);
        if (! $offer->isOffered() && $running->of($personId) === null) {
            return redirect(BookingWay::start($personId));
        }

        return AuthPages::render('patient/instant/start', $pages->start($viewer, $personId));
    }

    /** On to the payment, or straight into the line when there is nothing to pay. */
    public function store(JoinQueueRequest $request, JoinQueue $join): RedirectResponse
    {
        return self::to($join->handle(AccountPages::user($request), BindPerson::person($request)->id, $request->order()));
    }

    public function show(Request $request, string $person, string $booking, ReadQueue $read, InstantPages $pages): Response|RedirectResponse
    {
        $viewer = AccountPages::user($request);
        $place = $read->handle($viewer, BindPerson::person($request)->id, strtolower($booking));

        return $place->word === QueuePlace::UNPAID ? self::to($place->booking) : AuthPages::render('patient/instant/wait', $pages->wait($viewer, $place));
    }

    public function leave(LeaveQueueRequest $request, string $person, string $booking, BookingAccess $access, CancelBooking $cancel): RedirectResponse
    {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $access->side($user, $personId);
        $opened = $access->find($user, $personId, strtolower($booking));
        if ($opened->kind !== BookingKind::Instant->value) {
            throw new NotFoundHttpException;
        }
        $cancel->handle($opened->id, $request->by($user));

        // The page of the booking says what goes back.
        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $opened->id], 303);
    }

    private static function to(Booking $booking): RedirectResponse
    {
        return redirect(RunningInstant::address($booking), 303);
    }
}
