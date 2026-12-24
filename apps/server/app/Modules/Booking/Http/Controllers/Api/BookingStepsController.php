<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Actions\Booking\PayByPractice;
use App\Modules\Booking\Http\Requests\ConsultConsentRequest;
use App\Modules\Booking\Http\Requests\PracticePayRequest;
use App\Modules\Booking\Http\Resources\HeldBooking;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Http\JsonResponse;

/** The twins of Web\BookingStepController for the app: the yes to the consult, and the practice payment. */
final class BookingStepsController
{
    public function __construct(private readonly BookingAccess $access) {}

    public function consent(ConsultConsentRequest $request, string $booking, GiveBookingConsent $give): JsonResponse
    {
        $user = AccountPages::user($request);
        $recordId = $give->handle($user, $this->access->openAsSide($user, $booking)->person_id, $booking, $request->integer('version'), $request->string('shown_locale')->toString());

        return new JsonResponse(['data' => ['consent_record_id' => $recordId]], 201);
    }

    public function pay(PracticePayRequest $request, string $booking, PayByPractice $pay, HeldBooking $held): JsonResponse
    {
        $user = AccountPages::user($request);
        $row = $this->access->openAsPayer($user, $booking);
        $answer = $pay->handle($user, $row->person_id, $booking, $request->paid());

        $row->refresh();

        return $held->answer($row, data: ['answer' => $answer->value, 'booking' => $held->of($row)]);
    }
}
