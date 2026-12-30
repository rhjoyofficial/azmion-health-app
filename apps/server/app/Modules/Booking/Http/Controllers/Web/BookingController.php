<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Booking\Actions\Booking\ListBookings;
use App\Modules\Booking\Actions\Booking\ShowBooking;
use App\Modules\Booking\Http\Support\MyBookingPages;
use App\Modules\Booking\Http\Support\ReferralPages;
use App\Modules\Booking\Http\Support\StepsPage;
use App\Modules\Foundation\Http\AuthPages;
use Illuminate\Http\Request;
use Inertia\Response;

/** The bookings of one person: the list, and one of them. While it waits for its payment the patient's side gets the steps instead. */
final class BookingController
{
    public function index(Request $request, ListBookings $list, MyBookingPages $pages, ReferralPages $referrals): Response
    {
        $personId = BindPerson::person($request)->id;
        $tab = $request->query('tab') === ListBookings::PAST ? ListBookings::PAST : ListBookings::UPCOMING;
        $page = $list->handle(AccountPages::user($request), $personId, $tab, ListQuery::from($request));

        $basis = BindPerson::basis($request);

        return AuthPages::render('patient/booking/list', [...$pages->list($basis, $personId, $tab, $page), 'referrals' => $referrals->count($basis, $personId)]);
    }

    public function show(Request $request, string $person, string $booking, ShowBooking $show, MyBookingPages $pages, StepsPage $steps): Response
    {
        $viewer = AccountPages::user($request);
        $basis = BindPerson::basis($request);
        $opened = $show->handle($viewer, $booking, BindPerson::person($request)->id);

        return $opened->status === 'pending_payment' && $basis !== PersonBasis::Shared
            ? AuthPages::render('patient/booking/steps', $steps->props($viewer, $opened))
            : AuthPages::render('patient/booking/show', $pages->show($viewer, $basis, $opened, $request->query('day')));
    }
}
