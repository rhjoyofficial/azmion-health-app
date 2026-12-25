<?php

declare(strict_types=1);

namespace App\Modules\Booking\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Booking\Actions\Danger\CheckDangerSigns;
use App\Modules\Booking\Http\Requests\DangerCheckRequest;
use App\Modules\Booking\Http\Resources\HelpAnswer;
use App\Modules\Booking\Http\Support\DangerQuestions;
use App\Modules\Booking\Support\BookingAccess;
use App\Modules\Booking\Support\BookingProblem;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;

/**
 * POST /danger-checks (plan-WP-12 decisions 7 and 11). A guest is judged and nothing is kept; signed in, the answer is stored for
 * the person it is about: TokenOrGuest on the route says which of the two it is. An old list is answered with the new one. HelpWithARefusal puts 999 into every refusal.
 */
final class DangerCheckController
{
    public function store(DangerCheckRequest $request, CheckDangerSigns $check, BookingAccess $access, DangerQuestions $questions, HelpAnswer $help): JsonResponse
    {
        $user = $request->user();
        $user = $user instanceof User ? $user : null;
        if ($user === null && $request->personId() !== null) {
            throw new AuthenticationException;
        }
        $personId = $user === null ? null : ($request->personId() ?? $access->ownPersonId($user));
        try {
            $verdict = $user === null || $personId === null
                ? $check->judge($request->version(), $request->signs())
                : $check->handle($user, $personId, $request->version(), $request->signs());
        } catch (BookingProblem $problem) {
            throw new BookingProblem($problem->problem, $problem->status, $problem->field, ['danger_list' => $questions->forApi($personId)]);
        }
        $place = $request->upazila() ?? ($user === null || $personId === null ? null : $access->homeArea($user, $personId));

        return new JsonResponse(['data' => [
            'result' => $verdict->isEmergency ? 'emergency' : 'clear',
            'check_id' => $verdict->isEmergency ? null : $verdict->checkId,
            'valid_until' => $verdict->validUntil?->toIso8601ZuluString(),
            'help' => $verdict->isEmergency ? $help->of($place) : null,
        ]]);
    }
}
