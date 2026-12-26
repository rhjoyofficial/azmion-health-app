<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Core\Http\ETag;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Booking\ListBookings;
use App\Modules\Booking\Actions\Booking\MoveBooking;
use App\Modules\Booking\Actions\Booking\ShowBooking;
use App\Modules\Booking\Http\Requests\CancelBookingRequest;
use App\Modules\Booking\Http\Requests\MoveBookingRequest;
use App\Modules\Booking\Http\Resources\BookingAnswer;
use App\Modules\Booking\Http\Resources\HeldBooking;
use App\Modules\Booking\Http\Support\MoveOffers;
use App\Modules\Booking\Models\Booking;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use App\Modules\Doctors\Contracts\SlotOffer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The bookings of the app: list, one, move and cancel, with the Actions and the rules of the website. */
final class BookingsController
{
    public function index(Request $request, ListBookings $list, BookingAccess $access, BookingAnswer $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        $personId = self::filter($request, 'person_id') ?? $access->ownPersonId($user);
        $access->reader($user, $personId);
        $tab = self::filter($request, 'tab') ?? ListBookings::UPCOMING;
        if ($tab !== ListBookings::UPCOMING && $tab !== ListBookings::PAST) {
            throw InvalidListQuery::field('filter.tab', 'The tab is upcoming or past.');
        }
        // Both filters are read above; here they only stand on the list of what may be asked.
        $known = ListQuery::from($request)->filters(['person_id' => static fn (): null => null, 'tab' => static fn (): null => null]);
        $page = $list->handle($user, $personId, $tab, $known);
        $answers = $answer->of($page->data, $access->isSide($user, $personId));

        return $page->through(fn (Booking $booking): array => $answers[$booking->id])->toResponse($request);
    }

    /** The token says whose rule is asked: that of the patient's side and a reader, or that of the doctor of the booking. */
    public function show(Request $request, string $booking, ShowBooking $show, BookingAccess $access, BookingAnswer $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        if ($user->tokenCan('app:doctor')) {
            return new JsonResponse(['data' => $answer->forDoctor($show->asDoctor($user, $booking))]);
        }
        $opened = $show->handle($user, $booking);
        $side = $access->isSide($user, $opened->person_id);

        // Only the side writes, so only the side gets the version.
        return new JsonResponse(['data' => $answer->of([$opened], $side)[$opened->id]], 200, $side ? ['ETag' => ETag::forModel($opened)] : []);
    }

    /** A time that is gone is answered with the times of the same doctor and day that are still free. */
    public function reschedule(MoveBookingRequest $request, string $booking, BookingAccess $access, MoveBooking $move, MoveOffers $offers, HeldBooking $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        $opened = $access->openAsSide($user, $booking);
        try {
            return $answer->answer($move->handle($user, $opened->person_id, $opened->id, $request->slotId(), $request->version()));
        } catch (BookingProblem $problem) {
            throw $problem->problem !== 'slot_taken' ? $problem : new BookingProblem('slot_taken', field: 'slot', facts: ['free_slots' => array_map(
                static fn (SlotOffer $offer): array => ['id' => $offer->slotId, 'starts_at' => $offer->startsAt->toIso8601ZuluString(), 'ends_at' => $offer->endsAt->toIso8601ZuluString(), 'modes' => $offer->modes],
                $offers->onDayOf($opened, $request->slotId()),
            )]);
        }
    }

    public function cancel(CancelBookingRequest $request, string $booking, BookingAccess $access, CancelBooking $cancel, HeldBooking $answer): JsonResponse
    {
        $user = AccountPages::user($request);

        return $answer->answer($cancel->handle($access->openAsSide($user, $booking)->id, $request->by($user)));
    }

    /** One value of ?filter[...]. A list or an empty one is left to ListQuery, which refuses it. */
    private static function filter(Request $request, string $name): ?string
    {
        $filters = $request->query('filter');
        $value = is_array($filters) ? ($filters[$name] ?? null) : null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
