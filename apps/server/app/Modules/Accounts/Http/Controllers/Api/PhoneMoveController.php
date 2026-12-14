<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\RateLimits;
use App\Models\User;
use App\Modules\Accounts\Actions\ConfirmPhoneChange;
use App\Modules\Accounts\Actions\StartPhoneChange;
use App\Modules\Accounts\Http\Requests\PhoneMoveRequest;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/** POST /api/v1/me/phone-change (STEP) and /me/phone-change/{id}/confirm (decision 38): the app keeps the ticket. */
final class PhoneMoveController
{
    public function start(PhoneMoveRequest $request, StartPhoneChange $start): JsonResponse
    {
        $started = $start->handle(self::user($request), self::surface($request), (string) $request->input('phone'), app()->getLocale());

        return response()->json([
            'request_id' => $started['requestId'],
            'phone_change_ticket' => $started['ticket'],
            'old_phone_masked' => $started['oldMasked'],
            'new_phone_masked' => $started['newMasked'],
        ], 201)->header('Cache-Control', 'no-store');
    }

    public function confirm(PhoneMoveRequest $request, string $change, ConfirmPhoneChange $confirm): Response
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();
        $user = self::user($request);
        /** @var mixed $token */
        $token = $user->currentAccessToken();
        $device = $token instanceof PersonalAccessToken ? $token->getAttribute('device_session_id') : null;
        $confirm->handle($user, self::surface($request), $ticket, $change, (string) $request->input('old_code'), (string) $request->input('new_code'),
            is_string($device) ? $device : null);

        return response()->noContent();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    private static function surface(Request $request): Surface
    {
        /** @var mixed $token */
        $token = self::user($request)->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->can('app:doctor') ? Surface::DoctorApp : Surface::PatientApp;
    }
}
