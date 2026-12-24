<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\BookConsult;
use App\Modules\Booking\Http\Requests\BookRequest;
use App\Modules\Booking\Http\Resources\HeldBooking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Doctors\Contracts\SlotOffer;
use App\Modules\Doctors\Support\FreeSlots;
use Illuminate\Http\JsonResponse;

/** POST /bookings of the app. A time that is gone is answered with the times of the same doctor and day that are still free. */
final class BookingStoreController
{
    public function __invoke(BookRequest $request, BookConsult $book, BookingAccess $access, HeldBooking $answer, FreeSlots $free): JsonResponse
    {
        $user = AccountPages::user($request);
        $order = $request->order();
        try {
            $booking = $book->handle($user, $request->personId() ?? $access->ownPersonId($user), $order);
        } catch (BookingProblem $problem) {
            throw $problem->problem !== 'slot_taken' ? $problem : new BookingProblem('slot_taken', field: 'slot', facts: ['free_slots' => array_map(
                static fn (SlotOffer $offer): array => ['id' => $offer->slotId, 'starts_at' => $offer->startsAt->toIso8601ZuluString(), 'ends_at' => $offer->endsAt->toIso8601ZuluString(), 'modes' => $offer->modes],
                $free->onDayOf($order->slotId, $order->mode),
            )]);
        }

        return $answer->answer($booking, 201);
    }
}
