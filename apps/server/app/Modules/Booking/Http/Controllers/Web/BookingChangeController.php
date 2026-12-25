<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Web;

use App\Core\Http\ETag;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Http\Requests\CancelBookingRequest;
use App\Modules\Booking\Http\Requests\MoveBookingRequest;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Http\RedirectResponse;

/** Moves and cancels a booking (plan-WP-12 decisions 28 to 30) and goes back to its page. A refusal goes back with its words. */
final class BookingChangeController
{
    public function move(MoveBookingRequest $request, string $person, string $booking, MoveBooking $move): RedirectResponse
    {
        return $this->backTo($move->handle(AccountPages::user($request), BindPerson::person($request)->id, $booking, $request->slotId(), $request->version()));
    }

    public function cancel(CancelBookingRequest $request, string $person, string $booking, BookingAccess $access, CancelBooking $cancel): RedirectResponse
    {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $access->side($user, $personId);

        $opened = $access->find($user, $personId, $booking);

        return $this->backTo($cancel->handle($opened->id, $request->by($user, $request->knowsNoVersion() ? ETag::forModel($opened) : null)));
    }

    private function backTo(Booking $booking): RedirectResponse
    {
        return redirect()->route('app.people.bookings.show', ['person' => $booking->person_id, 'booking' => $booking->id], 303);
    }
}
