<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Crypto\BlindIndex;
use App\Core\Http\RateLimits;
use App\Core\Phone\BdPhone;
use App\Core\Time\Clock;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Http\Requests\SendCodeRequest;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\LostStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * WB-14 / DC-01 / AD-01 phone and code steps (plan-WP-07 route table, decisions 6, 7, 24, R3, R24). Thin: every rule is
 * SignInFlow's. The phone (E.164) and its hash live in the encrypted session between the phone and code steps (so
 * "Resend code" posts no phone, and the limiters read the same hash); the ticket after the code too.
 */
final class SignInController
{
    public function __construct(private readonly SignInFlow $flow, private readonly Clock $clock) {}

    public function show(Request $request, string $surface): Response
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $step = AuthPages::currentStep($request, $at);
        $step = in_array($step, ['code', 'choose_account'], true) && $request->session()->get(WebSignIn::FLOW) !== 'pin_reset' ? $step : 'phone';
        $accounts = $step === 'choose_account' ? $request->session()->get(WebSignIn::ACCOUNTS) : null;
        $base = AuthPages::base($at);
        $notice = $request->session()->get(WebSignIn::NOTICE);
        if ($step === 'phone') {
            // Whoever stands here is a guest: a session that ran out without a sign-out leaves no readable page behind.
            Inertia::clearHistory();
        }

        return AuthPages::render(AuthPages::folder($at).'/auth/sign-in', [
            'surface' => $at->value,
            'step' => $step,
            'phoneMasked' => $step === 'phone' ? null : AuthPages::maskedPhone($request),
            'codeLength' => 6,
            'resendAfterSeconds' => $step === 'code' ? AuthPages::resendAfterSeconds($request) : 0,
            'codeValidMinutes' => AuthPages::codeValidMinutes(),
            'manyAskForCodes' => AuthPages::manyAskForCodes(),
            'problem' => AuthPages::problem($request),
            'devMessagesUrl' => AuthPages::devMessagesUrl(),
            'accounts' => is_array($accounts) ? array_map(fn (mixed $kind): array => [
                'kind' => (string) $kind,
                'label' => (string) __('auth.account_kind.'.$kind),
            ], $accounts) : null,
            'notice' => in_array($notice, ['signed_out', 'signed_out_idle', LostStep::NOTICE, 'signed_out_other_surface', 'freeze_done'], true) ? $notice : null,
            'actions' => [
                'sendCode' => "{$base}/sign-in/code",
                'verifyCode' => "{$base}/sign-in/verify",
                'changeNumber' => "{$base}/sign-in/change-number",
                'chooseAccount' => $step === 'choose_account' ? "{$base}/sign-in/choose-account" : null,
                'forgotPin' => $at->isPatientSide() ? "{$base}/pin/forgot" : null,
                'lostNumber' => $at->isPatientSide() ? "{$base}/lost-number" : null,
            ],
        ]);
    }

    /** @throws CodeProblem */
    public function sendCode(SendCodeRequest $request, string $surface): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $session = $request->session();
        $phone = $request->boolean('resend') && $session->get(WebSignIn::SURFACE) === $at->value
            ? $session->get(WebSignIn::PHONE)
            : $request->input('phone');
        if (! is_string($phone)) {
            throw CodeProblem::phoneInvalid();
        }

        $requested = $this->flow->requestCode($at, $phone, app()->getLocale(), device: DeviceInfo::fromRequest($request, $at));
        self::keepPhone($request, $at, $requested->e164, 'sign_in', $this->clock->now()->getTimestamp());
        $session->put(WebSignIn::STEP, SignInStep::Code->value);

        return redirect(AuthPages::base($at).'/sign-in', 303);
    }

    /** @throws CodeProblem */
    public function verifyCode(CodeRequest $request, string $surface): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $phone = $request->session()->get(WebSignIn::PHONE);
        if (AuthPages::currentStep($request, $at) !== 'code' || ! is_string($phone) || $request->session()->get(WebSignIn::FLOW) !== 'sign_in') {
            return AuthPages::restart($request, $at, 'code_required');
        }

        $result = $this->flow->verifyCode($at, $phone, (string) $request->input('code'), DeviceInfo::fromRequest($request, $at));

        return AuthPages::follow($request, $at, $result);
    }

    public function chooseAccount(Request $request, string $surface): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $kind = $request->input('kind');
        $accounts = $request->session()->get(WebSignIn::ACCOUNTS);
        $hash = RateLimits::sessionPhoneHash($request);
        if (AuthPages::currentStep($request, $at) !== 'choose_account' || ! is_array($accounts) || ! in_array($kind, $accounts, true) || $hash === null) {
            return AuthPages::restart($request, $at);
        }
        $request->session()->forget(WebSignIn::ACCOUNTS);

        return AuthPages::follow($request, $at, $this->flow->chooseAccount($at, $hash, (string) $kind, DeviceInfo::fromRequest($request, $at)));
    }

    /** "Change number" and "Cancel": back to the phone step, every step state cleared. */
    public function restart(Request $request, string $surface): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        foreach (WebSignIn::PROGRESS_KEYS as $key) {
            $request->session()->forget($key);
        }

        return redirect(AuthPages::base($at).'/sign-in', 303);
    }

    /** The number of the sign-in in progress, its hash for the limiters, and the resend pacing. */
    public static function keepPhone(Request $request, Surface $surface, string $e164, string $flow, int $now): void
    {
        $session = $request->session();
        foreach (WebSignIn::PROGRESS_KEYS as $key) {
            $session->forget($key);
        }
        $session->put(WebSignIn::SURFACE, $surface->value);
        $session->put(WebSignIn::FLOW, $flow);
        $session->put(WebSignIn::PHONE, BdPhone::parse($e164));
        $session->put(RateLimits::SESSION_PHONE_HASH, bin2hex(BlindIndex::of(BlindIndex::PHONE, $e164)));
        $session->put(WebSignIn::RESEND_AT, $now + WebSignIn::RESEND_SECONDS);
    }
}
