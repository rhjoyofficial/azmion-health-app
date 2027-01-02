<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Auth\Contracts\OpenNumberMove;
use App\Core\Phone\BdPhone;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Foundation\Actions\ChangePin;
use App\Modules\Foundation\Actions\ConfirmTotp;
use App\Modules\Foundation\Actions\DisableTwoStep;
use App\Modules\Foundation\Actions\EnableTwoStep;
use App\Modules\Foundation\Actions\RegenerateRecoveryCodes;
use App\Modules\Foundation\Actions\RequestCode;
use App\Modules\Foundation\Actions\RevokeDeviceSession;
use App\Modules\Foundation\Actions\SignOutOtherDevices;
use App\Modules\Foundation\Actions\StartTotpEnrolment;
use App\Modules\Foundation\Actions\SwitchToPin;
use App\Modules\Foundation\Actions\VerifyCode;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\ChangePinRequest;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Http\Requests\EnableTwoStepRequest;
use App\Modules\Foundation\Http\Requests\EnrolRequest;
use App\Modules\Foundation\Http\Requests\SecondStepRequest;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\SecurityOverview;
use App\Modules\Foundation\Support\TotpService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * WB-27 security tab, DC-30 part, the staff security page (plan-WP-07 decisions 13 to 18, 22, 25, 38, R2, R4, R6):
 * the own account only. Thin: each action is one Foundation Action; refusals come back as the page's `problem`.
 * The open phone move (decision 38) is kept in the session by the Accounts module under `phone_change`.
 */
final class SecurityController
{
    /** Session key of the open phone move, written by Accounts' phone move controller (no ticket in it). */
    public const string PHONE_CHANGE = 'phone_change';

    public function show(Request $request, string $surface, SecurityOverview $overview, SettingsService $settings, TotpService $totp): Response
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $user = self::user($request);
        $base = AuthPages::base($at);
        $devices = $overview->devices($user, self::deviceId($request));
        // An applicant opens this page for the own devices and the own PIN (OwnLogin); the page offers no route that refuses them.
        $full = $user->can(PermissionKeys::SECURITY_MANAGE_OWN);
        $staff = $full && in_array($user->account_kind, ['staff', 'doctor'], true);
        $enrol = $request->session()->get('security.totp');
        $codes = $request->session()->get('security.recovery_codes');
        $move = $request->session()->get(self::PHONE_CHANGE);

        return AuthPages::render(AuthPages::folder($at).'/settings/security', [
            'surface' => $at->value,
            'phoneMasked' => BdPhone::mask((string) $user->phone_enc),
            'twoStep' => $overview->twoStep($user),
            'devices' => $devices,
            'stepUpMinutes' => $settings->int('sessions.step_up_minutes'),
            'recoveryCodes' => is_array($codes) ? array_values(array_map('strval', $codes)) : null,
            'totpEnrolment' => is_array($enrol) && is_string($enrol['secret'] ?? null) ? [
                'qrDataUri' => (string) $enrol['qr'],
                'secretText' => trim(chunk_split((string) $enrol['secret'], 4, ' ')),
                'issuer' => (string) config('app.name'),
                'accountLabel' => BdPhone::mask((string) $user->phone_enc),
            ] : null,
            'phoneChange' => is_array($move) && is_string($move['id'] ?? null) ? [
                'oldPhoneMasked' => (string) $move['old'],
                'newPhoneMasked' => (string) $move['new'],
                'codeLength' => 6,
                'problem' => null,
                'actions' => ['confirm' => "{$base}/settings/phone/{$move['id']}/confirm", 'cancel' => "{$base}/settings/phone/cancel"],
            ] : null,
            // Bound by Accounts, which this module may not name. Of the signed-in login alone, whoever it cares for.
            'numberMove' => $at->isPatientSide() && app()->bound(OpenNumberMove::class) ? app(OpenNumberMove::class)->of($user) : null,
            'problem' => AuthPages::problem($request),
            'actions' => [
                'disableTwoStep' => $full ? "{$base}/settings/two-step/disable" : null,
                'enableTwoStep' => $full ? "{$base}/settings/two-step/enable" : null,
                'enableTwoStepCode' => $full ? "{$base}/settings/two-step/code" : null,
                'changePin' => "{$base}/settings/pin",
                'revokeDevice' => array_column(array_map(fn (array $d): array => [$d['id'], "{$base}/settings/devices/{$d['id']}"], $devices), 1, 0),
                'signOutOthers' => "{$base}/settings/devices/sign-out-others",
                'startPhoneChange' => $full ? "{$base}/settings/phone" : null,
                'totpStart' => $staff ? "{$base}/settings/totp" : null,
                'totpConfirm' => $staff ? "{$base}/settings/totp/confirm" : null,
                'recoveryCodes' => $staff ? "{$base}/settings/recovery-codes" : null,
                'switchToPin' => $staff ? "{$base}/settings/second-step-method" : null,
                'stepUp' => '/step-up',
            ],
        ]);
    }

    public function revokeDevice(Request $request, string $device, RevokeDeviceSession $revoke): RedirectResponse
    {
        $revoke->handle(self::user($request), $device);

        return back(303);
    }

    public function signOutOthers(Request $request, SignOutOtherDevices $signOut): RedirectResponse
    {
        $signOut->handle(self::user($request), self::deviceId($request));

        return back(303);
    }

    public function disableTwoStep(SecondStepRequest $request, DisableTwoStep $disable): RedirectResponse
    {
        $disable->handle(self::user($request), $request->pin(), $request->code(), $request->recoveryCode());

        return back(303);
    }

    /** FL-04 step 4: a fresh code to the person's own number (purpose sign_in, decision 18). */
    public function enableTwoStepCode(Request $request, string $surface, RequestCode $requestCode): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $user = self::user($request);
        $requestCode->handle((string) $user->phone_enc, SignInFlow::signInPurpose($at), $at, app()->getLocale(), $user);

        return back(303);
    }

    public function enableTwoStep(EnableTwoStepRequest $request, string $surface, VerifyCode $verifyCode, EnableTwoStep $enable): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $user = self::user($request);
        $check = $verifyCode->handle((string) $user->phone_enc, SignInFlow::signInPurpose($at), $at, (string) $request->input('code'));
        if (! $check->passed) {
            throw $check->problem();
        }
        $pin = $request->input('pin');
        $totpCode = $request->input('totp_code');
        $enable->handle($user, is_string($pin) ? $pin : null, is_string($totpCode) ? $totpCode : null);

        return back(303);
    }

    public function totpStart(Request $request, StartTotpEnrolment $start): RedirectResponse
    {
        $request->session()->flash('security.totp', $start->handle(self::user($request)));

        return back(303);
    }

    public function totpConfirm(CodeRequest $request, ConfirmTotp $confirm): RedirectResponse
    {
        $request->session()->flash('security.recovery_codes', $confirm->handle(self::user($request), (string) $request->input('code')));

        return back(303);
    }

    public function recoveryCodes(Request $request, RegenerateRecoveryCodes $regenerate): RedirectResponse
    {
        $request->session()->flash('security.recovery_codes', $regenerate->handle(self::user($request)));

        return back(303);
    }

    /** Back from the authenticator to the PIN (decision 13): the current authenticator or recovery code and step-up. */
    public function secondStepMethod(EnrolRequest $request, SwitchToPin $switch): RedirectResponse
    {
        if ($request->input('method') !== 'pin') {
            abort(422);
        }
        $code = $request->input('code');
        $recovery = $request->input('recovery_code');
        $switch->handle(self::user($request), is_string($code) ? $code : null, is_string($recovery) ? $recovery : null);

        return back(303);
    }

    public function changePin(ChangePinRequest $request, ChangePin $change): RedirectResponse
    {
        $change->handle(self::user($request), (string) $request->input('current_pin'), (string) $request->input('pin'), (string) $request->input('pin_confirmation'));

        return back(303);
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }

    private static function deviceId(Request $request): ?string
    {
        $id = $request->session()->get(SignInFlow::SESSION_DEVICE);

        return is_string($id) ? $id : null;
    }
}
