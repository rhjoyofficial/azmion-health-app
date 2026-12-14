<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Api;

use App\Models\User;
use App\Modules\Foundation\Actions\ChangePin;
use App\Modules\Foundation\Actions\ConfirmTotp;
use App\Modules\Foundation\Actions\DisableTwoStep;
use App\Modules\Foundation\Actions\EnableTwoStep;
use App\Modules\Foundation\Actions\RegenerateRecoveryCodes;
use App\Modules\Foundation\Actions\RevokeDeviceSession;
use App\Modules\Foundation\Actions\StartTotpEnrolment;
use App\Modules\Foundation\Actions\StepUp;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Http\Requests\ChangePinRequest;
use App\Modules\Foundation\Http\Requests\EnableTwoStepRequest;
use App\Modules\Foundation\Http\Requests\SecondStepRequest;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\SecurityOverview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/** The app's own-account security rows of spec/05 M01 (`/me/two-factor*`, `/me/pin`, `/me/step-up`, `/me/devices*`). */
final class MeSecurityController
{
    public function twoFactor(Request $request, SecurityOverview $overview): JsonResponse
    {
        return self::json(['data' => $overview->twoStep(self::user($request))]);
    }

    public function enable(EnableTwoStepRequest $request, VerifyCode $verifyCode, EnableTwoStep $enable): Response
    {
        $user = self::user($request);
        $surface = self::surface($request);
        $check = $verifyCode->handle((string) $user->phone_enc, SignInFlow::signInPurpose($surface), $surface, (string) $request->input('code'));
        if (! $check->passed) {
            throw $check->problem();
        }
        $pin = $request->input('pin');
        $totp = $request->input('totp_code');
        $enable->handle($user, is_string($pin) ? $pin : null, is_string($totp) ? $totp : null);

        return response()->noContent();
    }

    /** Doctor app, step-up: without `code` starts an authenticator enrolment (secret + QR, once); with it confirms. */
    public function confirm(Request $request, StartTotpEnrolment $start, ConfirmTotp $confirm): JsonResponse
    {
        $request->validate(['code' => ['sometimes', 'nullable', 'string', 'regex:/^\d{6}$/']]);
        $code = $request->input('code');
        if (! is_string($code)) {
            return self::json(['data' => $start->handle(self::user($request))], 201);
        }

        return self::json(['data' => ['recovery_codes' => $confirm->handle(self::user($request), $code)]]);
    }

    public function disable(SecondStepRequest $request, DisableTwoStep $disable): Response
    {
        $disable->handle(self::user($request), $request->pin(), $request->code(), $request->recoveryCode());

        return response()->noContent();
    }

    public function recoveryCodes(Request $request, RegenerateRecoveryCodes $regenerate): JsonResponse
    {
        return self::json(['data' => ['recovery_codes' => $regenerate->handle(self::user($request))]]);
    }

    public function changePin(ChangePinRequest $request, ChangePin $change): Response
    {
        $change->handle(self::user($request), (string) $request->input('current_pin'), (string) $request->input('pin'), (string) $request->input('pin_confirmation'));

        return response()->noContent();
    }

    public function stepUp(SecondStepRequest $request, StepUp $stepUp): Response
    {
        $user = self::user($request);
        $stepUp->handle($user, self::deviceSessionId($request) ?? throw AuthProblem::deviceRevoked(), $request->pin(), $request->code(), $request->recoveryCode());

        return response()->noContent();
    }

    /** GET /me/devices (PAG): `?page=1&per_page=20` (at most 50). */
    public function devices(Request $request, SecurityOverview $overview): JsonResponse
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:1000'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50']]);
        $page = (int) $request->input('page', 1);
        $perPage = (int) $request->input('per_page', 20);
        $rows = $overview->devices(self::user($request), self::deviceSessionId($request), $perPage + 1, ($page - 1) * $perPage);

        return self::json([
            'data' => array_slice($rows, 0, $perPage),
            'meta' => ['page' => $page, 'per_page' => $perPage, 'has_more' => count($rows) > $perPage],
        ]);
    }

    public function revokeDevice(Request $request, string $device, RevokeDeviceSession $revoke): Response
    {
        $revoke->handle(self::user($request), $device);

        return response()->noContent();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    private static function deviceSessionId(Request $request): ?string
    {
        /** @var mixed $token */
        $token = self::user($request)->currentAccessToken();
        $id = $token instanceof PersonalAccessToken ? $token->getAttribute('device_session_id') : null;

        return is_string($id) ? $id : null;
    }

    private static function surface(Request $request): Surface
    {
        /** @var mixed $token */
        $token = self::user($request)->currentAccessToken();

        return $token instanceof PersonalAccessToken && $token->can('app:doctor') ? Surface::DoctorApp : Surface::PatientApp;
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
