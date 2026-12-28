<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Api;

use App\Core\Http\RateLimits;
use App\Core\People\Contracts\WayBack;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\NewPinRequest;
use App\Modules\Foundation\Http\Requests\OtpRequestRequest;
use App\Modules\Foundation\Http\Requests\OtpVerifyRequest;
use App\Modules\Foundation\Http\Requests\SecondStepRequest;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInResult;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The app sign-in (spec/05 M01 / M02 rows, plan-WP-07 decisions 26, 28, R1, R8): stateless, bearer tokens only.
 * Every step answers `{next_step, ...}`; a token is answered ONLY on `signed_in`. While a gate is open the answer is
 * `{next_step: "gate", gate}` with the ticket and no token. The ticket is read by RateLimits::currentTicket (the
 * `ticket` input in its exact format), the same value the limiters counted.
 */
final class SignInController
{
    public function __construct(private readonly SignInFlow $flow) {}

    /** POST /auth/otp/request: the same answer whatever the phone (decision 7). */
    public function requestCode(OtpRequestRequest $request): JsonResponse
    {
        $surface = $request->input('app') === 'doctor' ? Surface::DoctorApp : Surface::PatientApp;
        $locale = $request->input('locale');
        $this->flow->requestCode($surface, (string) $request->input('phone'), is_string($locale) ? $locale : app()->getLocale(),
            (string) $request->input('purpose', ''), DeviceInfo::fromRequest($request, $surface));

        return response()->json(['sent' => true, 'code_valid_minutes' => app(SettingsService::class)->int('otp.valid_minutes'), 'many_ask' => AuthPages::manyAskForCodes()], 202)
            ->header('Cache-Control', 'no-store');
    }

    /** POST /auth/otp/verify (patient app): sign-in, sign-up, or the forgot-PIN code (purpose pin_reset). */
    public function verifyCode(OtpVerifyRequest $request): JsonResponse
    {
        if ($request->input('purpose') === 'pin_reset') {
            $result = $this->flow->verifyPinResetCode(Surface::PatientApp, (string) $request->input('phone'), (string) $request->input('code'));

            return self::json(['next_step' => 'pin_reset', 'ticket' => $result->ticket]);
        }

        return self::answer($this->flow->verifyCode(Surface::PatientApp, (string) $request->input('phone'), (string) $request->input('code'),
            DeviceInfo::fromRequest($request, Surface::PatientApp)));
    }

    /** POST /auth/staff/otp/verify (doctor app: DOC, DUT, SUP only). */
    public function verifyStaffCode(OtpVerifyRequest $request): JsonResponse
    {
        return self::answer($this->flow->verifyCode(Surface::DoctorApp, (string) $request->input('phone'), (string) $request->input('code'),
            DeviceInfo::fromRequest($request, Surface::DoctorApp)));
    }

    /** POST /auth/pin/verify (patient app second step). */
    public function verifyPin(SecondStepRequest $request): JsonResponse
    {
        return $this->secondStep($request, Surface::PatientApp);
    }

    /** POST /auth/two-factor/challenge (doctor app second step: PIN, or authenticator / recovery code, R6). */
    public function challenge(SecondStepRequest $request): JsonResponse
    {
        return $this->secondStep($request, Surface::DoctorApp);
    }

    /** POST /auth/pin/reset (patient app, R1): the pin_reset ticket and the new PIN twice. */
    public function resetPin(NewPinRequest $request): Response
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();
        $this->flow->resetPin(Surface::PatientApp, $ticket, (string) $request->input('pin'), (string) $request->input('pin_confirmation'));

        return response()->noContent();
    }

    /** POST /auth/gates/set-pin (doctor app, R7 window): the first PIN of a doctor account. */
    public function setPinGate(NewPinRequest $request): JsonResponse
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();

        return self::answer($this->flow->setPinGate(Surface::DoctorApp, $ticket, (string) $request->input('pin'),
            (string) $request->input('pin_confirmation'), DeviceInfo::fromRequest($request, Surface::DoctorApp)));
    }

    /** POST /auth/logout: this token is deleted and its device session ended (trust kept, R4). */
    public function logout(Request $request, SignOut $signOut): Response
    {
        $user = $request->user();
        /** @var mixed $token */
        $token = $user instanceof User ? $user->currentAccessToken() : null;
        if ($user instanceof User && $token instanceof PersonalAccessToken) {
            $signOut->app($user, $token);
        }

        return response()->noContent();
    }

    /** The one answer shape of every sign-in step (also RegisterController's). */
    public static function answer(SignInResult $result, int $status = 200): JsonResponse
    {
        if ($result->signedIn()) {
            return self::json(array_filter([
                'next_step' => 'signed_in',
                'token' => $result->apiToken,
                'token_expires_at' => $result->apiTokenExpiresAt,
                'trust_token' => $result->trustToken,
                'user' => ['id' => $result->user?->id, 'account_kind' => $result->user?->account_kind],
                'recovery_codes_left' => $result->recoveryCodesLeft,
                'recovery_codes' => $result->recoveryCodes,
            ], fn (mixed $v): bool => $v !== null), $status);
        }

        return match (true) {
            $result->step === SignInStep::SignUpConsent => self::json(['next_step' => 'sign_up', 'sign_up_ticket' => $result->ticket]),
            $result->step === SignInStep::SecondStep => self::json([
                'next_step' => 'second_step',
                'ticket' => $result->ticket,
                'method' => UserTwoFactor::query()->where('user_id', $result->user?->id)->value('method') ?? 'pin',
            ]),
            $result->step->isGate() => self::json(array_filter([
                'next_step' => 'gate',
                'gate' => match ($result->step) {
                    SignInStep::GateSwitchedOff => 'switched_off',
                    SignInStep::GateSetPin => 'set_pin',
                    SignInStep::GateEnrol => 'enrol',
                    SignInStep::GateConsent => 'consent',
                    default => 'pin_reset_required',
                },
                'ticket' => $result->step === SignInStep::GatePinReset ? null : $result->ticket,
                'recovery_codes_left' => $result->recoveryCodesLeft,
                ...self::wayBack($result),
            ], fn (mixed $v): bool => $v !== null)),
            default => throw CodeProblem::ticketInvalid(),
        };
    }

    /**
     * The gate of a switched-off account names the last day to come back and whether the required tick is due
     * (plan-WP-08 decision 51). Nobody stands at this gate without the PIN.
     *
     * @return array{erase_after?: string, consent_needed?: bool}
     */
    private static function wayBack(SignInResult $result): array
    {
        $facts = $result->step === SignInStep::GateSwitchedOff && $result->user !== null ? app(WayBack::class)->of($result->user->id) : null;

        return $facts === null ? [] : ['erase_after' => $facts->eraseAfter->utc()->toIso8601ZuluString(), 'consent_needed' => $facts->consentNeeded];
    }

    private function secondStep(SecondStepRequest $request, Surface $surface): JsonResponse
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();

        return self::answer($this->flow->secondStep($surface, $ticket, $request->pin(), $request->code(), $request->recoveryCode(),
            DeviceInfo::fromRequest($request, $surface)));
    }

    /** @param array<string, mixed> $body */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'no-store');
    }
}
