<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Console;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\DoctorOut\ActForDoctor;
use App\Modules\Booking\Http\Requests\CannotComeRequest;
use App\Modules\Booking\Http\Support\CannotComePage;
use App\Modules\Booking\Http\Support\DoctorOutAnswer;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Policies\BookingPolicy;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The doctor cannot come (DC-21): the doctor of the booking, or the supervisor of a shift that runs now. */
final class DoctorOutController
{
    public function show(Request $request, string $booking, BookingPolicy $policy, CannotComePage $page): Response
    {
        $user = AccountPages::user($request);
        $opened = Booking::query()->find(strtolower($booking));
        if ($opened === null || ! $policy->actForDoctor($user, $opened)->allowed()) {
            throw new NotFoundHttpException;
        }

        return Inertia::render('console/bookings/cannot-come', $page->props($user, $opened, 'console', $request->query('day'), $request->query('after')));
    }

    public function store(CannotComeRequest $request, string $booking, ActForDoctor $act): RedirectResponse
    {
        return DoctorOutAnswer::after($act->handle(AccountPages::user($request), strtolower($booking), $request->order()), 'console');
    }
}
