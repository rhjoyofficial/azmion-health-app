<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\CancelBooking;
use App\Modules\Booking\Actions\Queue\JoinQueue;
use App\Modules\Booking\Actions\Queue\ReadQueue;
use App\Modules\Booking\Enums\BookingKind;
use App\Modules\Booking\Http\Requests\JoinQueueRequest;
use App\Modules\Booking\Http\Requests\LeaveQueueRequest;
use App\Modules\Booking\Http\Resources\HeldBooking;
use App\Modules\Booking\Http\Resources\QueueAnswer;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** `/instant-queue/entries` of the app: "a doctor now" with the Actions of the website. */
final class InstantQueueController
{
    /** The consult is held until it is paid; with a price of 0 the patient stands in the line at once. */
    public function store(JoinQueueRequest $request, JoinQueue $join, BookingAccess $access, HeldBooking $answer): JsonResponse
    {
        $user = AccountPages::user($request);

        return $answer->answer($join->handle($user, $request->personId() ?? $access->ownPersonId($user), $request->order()), 201);
    }

    public function show(Request $request, string $booking, BookingAccess $access, ReadQueue $read, QueueAnswer $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        $opened = $access->openAsSide($user, strtolower($booking));

        return new JsonResponse(['data' => $answer->of($user, $read->handle($user, $opened->person_id, $opened->id))]);
    }

    public function destroy(LeaveQueueRequest $request, string $booking, BookingAccess $access, CancelBooking $cancel, HeldBooking $answer): JsonResponse
    {
        $user = AccountPages::user($request);
        $opened = $access->openAsSide($user, strtolower($booking));
        if ($opened->kind !== BookingKind::Instant->value) {
            throw new NotFoundHttpException;
        }

        return $answer->answer($cancel->handle($opened->id, $request->by($user)));
    }
}
