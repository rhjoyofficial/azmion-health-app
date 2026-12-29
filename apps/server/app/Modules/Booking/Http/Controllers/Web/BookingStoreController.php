<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Http\Requests\BookRequest;
use Illuminate\Http\RedirectResponse;

/** Holds the time and goes on to the steps of the booking. A refusal goes back to the page with its words (BookingProblem). */
final class BookingStoreController
{
    public function __invoke(BookRequest $request, BookConsult $book): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $booking = $book->handle(AccountPages::user($request), $personId, $request->order());

        return redirect()->route('app.people.bookings.show', ['person' => $personId, 'booking' => $booking->id], 303);
    }
}
