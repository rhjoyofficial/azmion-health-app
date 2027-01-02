<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Core\Time\Clock;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Http\Requests\NewPinRequest;
use App\Modules\Foundation\Http\Requests\SendCodeRequest;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * Patient "Forgot PIN?" (FL-02, spec/03 6.3, plan-WP-07 R1: patient side only; staff and doctors ask an admin): phone,
 * code (purpose `pin_reset`), the new PIN twice. ResetPin signs out every other device (R2) and starts the cool-off.
 */
final class ForgotPinController
{
    public function __construct(private readonly SignInFlow $flow, private readonly Clock $clock) {}

    public function show(Request $request): Response
    {
        $session = $request->session();
        $inFlow = $session->get(WebSignIn::FLOW) === 'pin_reset' && $session->get(WebSignIn::SURFACE) === Surface::PatientWeb->value;
        $step = $inFlow ? $session->get(WebSignIn::STEP) : null;
        $step = in_array($step, ['code', 'new_pin', 'done'], true) ? $step : 'phone';
        if ($step === 'done') {
            $session->forget(WebSignIn::PROGRESS_KEYS);
        }

        return AuthPages::render('patient/auth/forgot-pin', [
            'step' => $step,
            'phoneMasked' => $step === 'phone' ? null : AuthPages::maskedPhone($request),
            'codeLength' => 6,
            'pinLength' => 6,
            'resendAfterSeconds' => $step === 'code' ? AuthPages::resendAfterSeconds($request) : 0,
            'manyAskForCodes' => AuthPages::manyAskForCodes(),
            'problem' => AuthPages::problem($request),
            'devMessagesUrl' => AuthPages::devMessagesUrl(),
            'actions' => [
                'sendCode' => '/app/pin/forgot/code',
                'verifyCode' => '/app/pin/forgot/verify',
                'setPin' => '/app/pin/forgot/pin',
                'signIn' => '/app/sign-in',
                'lostNumber' => '/app/lost-number',
            ],
        ]);
    }

    /** @throws CodeProblem */
    public function sendCode(SendCodeRequest $request): RedirectResponse
    {
        $session = $request->session();
        $phone = $request->boolean('resend') && $session->get(WebSignIn::FLOW) === 'pin_reset' ? $session->get(WebSignIn::PHONE) : $request->input('phone');
        if (! is_string($phone)) {
            throw CodeProblem::phoneInvalid();
        }
        $requested = $this->flow->requestCode(Surface::PatientWeb, $phone, app()->getLocale(), 'pin_reset',
            DeviceInfo::fromRequest($request, Surface::PatientWeb));
        SignInController::keepPhone($request, Surface::PatientWeb, $requested->e164, 'pin_reset', $this->clock->now()->getTimestamp());
        $session->put(WebSignIn::STEP, 'code');

        return redirect('/app/pin/forgot', 303);
    }

    /** @throws CodeProblem */
    public function verify(CodeRequest $request): RedirectResponse
    {
        $session = $request->session();
        $phone = $session->get(WebSignIn::PHONE);
        if ($session->get(WebSignIn::FLOW) !== 'pin_reset' || $session->get(WebSignIn::STEP) !== 'code' || ! is_string($phone)) {
            return $this->restart($request, 'code_required');
        }
        $result = $this->flow->verifyPinResetCode(Surface::PatientWeb, $phone, (string) $request->input('code'));
        $session->put(RateLimits::SESSION_TICKET, (string) $result->ticket);
        $session->put(WebSignIn::STEP, 'new_pin');

        return redirect('/app/pin/forgot', 303);
    }

    public function setPin(NewPinRequest $request): RedirectResponse
    {
        $session = $request->session();
        $ticket = RateLimits::currentTicket($request);
        if ($session->get(WebSignIn::FLOW) !== 'pin_reset' || $session->get(WebSignIn::STEP) !== 'new_pin' || $ticket === null) {
            return $this->restart($request);
        }
        $this->flow->resetPin(Surface::PatientWeb, $ticket, (string) $request->input('pin'), (string) $request->input('pin_confirmation'));
        $session->forget(RateLimits::SESSION_TICKET);
        $session->put(WebSignIn::STEP, 'done');

        return redirect('/app/pin/forgot', 303);
    }

    private function restart(Request $request, string $code = 'ticket_invalid'): RedirectResponse
    {
        $request->session()->forget(WebSignIn::PROGRESS_KEYS);
        $request->session()->flash(AuthProblem::FLASH, ['code' => $code, 'minutes' => null]);

        return redirect('/app/pin/forgot', 303);
    }
}
