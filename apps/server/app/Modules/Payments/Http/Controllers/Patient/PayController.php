<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** "Pay" leads to the page of the bank, or to the booking when nothing was left to pay. "Stop" goes back to where it was pressed. */
final class PayController
{
    public function store(PayRequest $request, string $person, string $booking, Purposes $purposes, StartPayment $start): Response
    {
        $personId = BindPerson::person($request)->id;
        if ($purposes->of('booking')->facts($booking)->personId !== $personId) {
            throw new NotFoundHttpException;
        }
        $started = $start->handle(AccountPages::user($request), 'booking', $booking, $request->useWallet(), $request->totalTaka(), $request->instead(), $request->wish());
        if ($started->address !== null) {
            return Inertia::location($started->address);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('booking.paid.confirmed')]);

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking], 303);
    }

    public function stop(Request $request, string $checkout, StopPayment $stop): RedirectResponse
    {
        $stop->handle(AccountPages::user($request), $checkout);

        return redirect()->back(303);
    }
}
