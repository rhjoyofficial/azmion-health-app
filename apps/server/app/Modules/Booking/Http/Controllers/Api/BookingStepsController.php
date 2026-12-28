<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Booking\GiveBookingConsent;
use App\Modules\Booking\Http\Requests\ConsultConsentRequest;
use App\Modules\Booking\Support\BookingAccess;
use Illuminate\Http\JsonResponse;

/** The twin of Web\BookingStepController for the app: the yes to the consult. */
final class BookingStepsController
{
    public function __construct(private readonly BookingAccess $access) {}

    public function consent(ConsultConsentRequest $request, string $booking, GiveBookingConsent $give): JsonResponse
    {
        $user = AccountPages::user($request);
        $recordId = $give->handle($user, $this->access->openAsSide($user, $booking)->person_id, $booking, $request->integer('version'), $request->string('shown_locale')->toString());

        return new JsonResponse(['data' => ['consent_record_id' => $recordId]], 201);
    }
}
