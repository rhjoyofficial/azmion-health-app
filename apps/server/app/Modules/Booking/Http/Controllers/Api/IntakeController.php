<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Core\Http\ProblemDetails;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Booking\Actions\Intake\SaveIntake;
use App\Modules\Booking\Http\Requests\ApiIntakeRequest;
use App\Modules\Booking\Http\Support\IntakeAnswer;
use App\Modules\Booking\Support\FormReader;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/** WP-12a group C: the form of the app. */
final class IntakeController
{
    public function show(Request $request, string $booking, FormReader $reader, IntakeAnswer $answer): JsonResponse
    {
        $viewer = AccountPages::user($request);
        $isDoctor = IntakeAnswer::isDoctor($request);

        return $answer->form($viewer, $reader->open($viewer, $booking, $isDoctor), $isDoctor);
    }

    public function update(ApiIntakeRequest $request, string $booking, FormReader $reader, SaveIntake $save, IntakeAnswer $answer): JsonResponse
    {
        $viewer = AccountPages::user($request);
        $open = $reader->open($viewer, $booking);
        try {
            $saved = $save->handle($viewer, $open->person_id, $open->id, $request->answers(), IntakeAnswer::version($request));
        } catch (ValidationException $e) {
            return ProblemDetails::validationFailed($request, $e->errors());
        }

        return $answer->form($viewer, $saved, false);
    }
}
