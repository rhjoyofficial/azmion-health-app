<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Accounts\Actions\Moves\CheckNumberMoveCode;
use App\Modules\Accounts\Actions\Moves\RequestNumberMoveCode;
use App\Modules\Accounts\Actions\Moves\StartSupportNumberMove;
use App\Modules\Accounts\Http\Requests\NumberMoveRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\EvidenceRefused;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Controllers\Web\SignInController;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Http\Requests\SendCodeRequest;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * "I lost my old number" for a guest (PA-98, plan-WP-08 decision 37), three steps on one page: the new number, the code
 * sent to it, the form. The number and the `phone_move` ticket stay in the encrypted session under the keys the limiters
 * read, never in a prop, a URL or a hidden field. The steps have names of their own, so a sign-in in progress in the same
 * browser is never continued here, nor this flow on the sign-in page.
 */
final class LostNumberController
{
    private const string FLOW = 'phone_move';

    /** The session step => the step of the page (types/accounts-pages.d.ts, LostNumberPageProps). */
    private const array STEPS = ['move_code' => 'code', 'move_form' => 'form', 'move_done' => 'done'];

    public function __construct(private readonly Clock $clock) {}

    public function show(Request $request, SettingsService $settings): Response
    {
        $step = self::STEPS[$this->step($request) ?? ''] ?? 'number';
        $masked = $step === 'number' ? null : AuthPages::maskedPhone($request);
        if ($step === 'done') {
            $request->session()->forget(WebSignIn::PROGRESS_KEYS);
        }

        return AuthPages::render('patient/auth/lost-number', [
            'step' => $step,
            'newPhoneMasked' => $masked,
            'codeLength' => 6,
            'resendAfterSeconds' => $step === 'code' ? AuthPages::resendAfterSeconds($request) : 0,
            'manyAskForCodes' => AuthPages::manyAskForCodes(),
            'maxUploadMb' => $settings->int('uploads.max_original_mb'),
            'evidenceKinds' => ['nid_photo', 'birth_certificate'],
            'problem' => AuthPages::problem($request),
            'devMessagesUrl' => AuthPages::devMessagesUrl(),
            'actions' => [
                'sendCode' => '/app/lost-number/code',
                'verifyCode' => '/app/lost-number/verify',
                'submit' => '/app/lost-number',
                'changeNumber' => '/app/lost-number/change-number',
                'signIn' => '/app/sign-in',
            ],
        ]);
    }

    /** @throws CodeProblem */
    public function sendCode(SendCodeRequest $request, RequestNumberMoveCode $codes): RedirectResponse
    {
        $phone = $request->boolean('resend') && $this->step($request) !== null
            ? $request->session()->get(WebSignIn::PHONE) : $request->input('phone');
        if (! is_string($phone)) {
            throw CodeProblem::phoneInvalid();
        }
        $requested = $codes->handle(Surface::PatientWeb, $phone, app()->getLocale());
        SignInController::keepPhone($request, Surface::PatientWeb, $requested->e164, self::FLOW, $this->clock->now()->getTimestamp());
        $request->session()->put(WebSignIn::STEP, 'move_code');

        return self::page();
    }

    /** The number is the session's; one typed in the form that differs is refused by the limiter `otp_verify`. @throws CodeProblem */
    public function verify(CodeRequest $request, CheckNumberMoveCode $codes): RedirectResponse
    {
        $session = $request->session();
        $phone = $session->get(WebSignIn::PHONE);
        if ($this->step($request) !== 'move_code' || ! is_string($phone)) {
            return $this->restart($request, 'code_required');
        }
        $issued = $codes->handle(Surface::PatientWeb, $phone, (string) $request->input('code'));
        $session->put(RateLimits::SESSION_TICKET, $issued->ticket);
        $session->put(WebSignIn::STEP, 'move_form');

        return self::page();
    }

    /**
     * The ticket works once, so whatever the Action answers it is let go: a refusal starts over at the number step.
     *
     * @throws CodeProblem|AccountsProblem|EvidenceRefused
     */
    public function submit(NumberMoveRequest $request, StartSupportNumberMove $moves): RedirectResponse
    {
        $ticket = $request->session()->pull(RateLimits::SESSION_TICKET);
        if ($this->step($request) !== 'move_form' || ! is_string($ticket)) {
            return $this->restart($request, 'code_required');
        }
        try {
            $moves->handle(Surface::PatientWeb, $ticket, $request->oldPhone(), $request->typed(), (string) $request->validated('evidence_kind'), $request->photo());
        } catch (CodeProblem|AccountsProblem|EvidenceRefused $refused) {
            $request->session()->forget(WebSignIn::PROGRESS_KEYS);

            throw $refused;
        }
        $request->session()->put(WebSignIn::STEP, 'move_done');

        return self::page();
    }

    public function changeNumber(Request $request): RedirectResponse
    {
        $request->session()->forget(WebSignIn::PROGRESS_KEYS);

        return self::page();
    }

    /** The step of this flow in the session, or null (none in progress, or another flow's). */
    private function step(Request $request): ?string
    {
        $session = $request->session();
        $step = $session->get(WebSignIn::STEP);

        return $session->get(WebSignIn::FLOW) === self::FLOW && $session->get(WebSignIn::SURFACE) === Surface::PatientWeb->value
            && is_string($step) && isset(self::STEPS[$step]) ? $step : null;
    }

    private function restart(Request $request, string $code): RedirectResponse
    {
        $request->session()->forget(WebSignIn::PROGRESS_KEYS);
        $request->session()->flash(AuthProblem::FLASH, ['code' => $code, 'minutes' => null]);

        return self::page();
    }

    private static function page(): RedirectResponse
    {
        return redirect('/app/lost-number', 303);
    }
}
