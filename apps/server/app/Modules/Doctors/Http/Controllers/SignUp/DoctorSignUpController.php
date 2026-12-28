<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\SignUp;

use App\Core\Http\PublicUrl;
use App\Core\Http\RateLimits;
use App\Core\Time\Clock;
use App\Modules\Doctors\Actions\Application\RegisterDoctorApplicant;
use App\Modules\Doctors\Actions\Application\RequestDoctorSignUpCode;
use App\Modules\Doctors\Actions\Application\StartDoctorSignUp;
use App\Modules\Doctors\Http\Middleware\RegistrationOpen;
use App\Modules\Doctors\Http\Requests\SignUp\SignUpAccountRequest;
use App\Modules\Doctors\Http\Support\OwnLimits;
use App\Modules\Doctors\Models\DoctorDocumentType;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Doctors\Support\SpokenLanguages;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Controllers\Web\SignInController;
use App\Modules\Foundation\Http\Requests\CodeRequest;
use App\Modules\Foundation\Http\Requests\SendCodeRequest;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * The public sign-up of a doctor (plan-WP-11 decisions 5 and 6): a number, the code sent to it, then the account. The number
 * and the ticket stay in the encrypted session under the keys the limiters read, never in a prop, a URL or a hidden field.
 * The steps have names of their own, so a sign-in in progress in the same browser is never continued here, nor this one on
 * the sign-in page. RegistrationOpen stands before every form.
 */
final class DoctorSignUpController
{
    private const string FLOW = 'doctor_sign_up';

    private const string CODE = 'doctor_sign_up_code';

    private const string ACCOUNT = 'doctor_sign_up_account';

    private const string START_PAGE = '/console/sign-up';

    private const string ACCOUNT_PAGE = '/console/sign-up/account';

    public function __construct(
        private readonly RegistrationOpen $registration,
        private readonly Clock $clock,
    ) {}

    public function start(Request $request): Response
    {
        $isOpen = $this->registration->isOpen();
        $atCode = $isOpen && $this->step($request) === self::CODE;

        return AuthPages::render('console/sign-up/start', [
            'isOpen' => $isOpen,
            'step' => $atCode ? 'code' : 'phone',
            'documentsNeeded' => RequiredDocuments::ofEveryone()
                ->map(fn (DoctorDocumentType $type): array => ['bn' => $type->name_bn, 'en' => $type->name_en])->values()->all(),
            'phoneMasked' => $atCode ? AuthPages::maskedPhone($request) : null,
            'codeLength' => 6,
            'resendAfterSeconds' => $atCode ? AuthPages::resendAfterSeconds($request) : 0,
            'manyAskForCodes' => AuthPages::manyAskForCodes(),
            'problem' => AuthPages::problem($request),
            'devMessagesUrl' => AuthPages::devMessagesUrl(),
            'actions' => [
                'sendCode' => $isOpen ? self::START_PAGE.'/code' : null,
                'verifyCode' => $isOpen ? self::START_PAGE.'/verify' : null,
                'signIn' => '/console/sign-in',
            ],
        ]);
    }

    /** @throws CodeProblem */
    public function sendCode(SendCodeRequest $request, RequestDoctorSignUpCode $codes): RedirectResponse
    {
        $phone = $request->boolean('resend') && $this->step($request) !== null
            ? $request->session()->get(WebSignIn::PHONE) : $request->input('phone');
        if (! is_string($phone)) {
            throw CodeProblem::phoneInvalid();
        }
        $requested = $codes->handle($phone, app()->getLocale());
        SignInController::keepPhone($request, Surface::Console, $requested->e164, self::FLOW, $this->clock->now()->getTimestamp());
        $request->session()->put(WebSignIn::STEP, self::CODE);

        return redirect(self::START_PAGE, 303);
    }

    /** The number is the session's; one typed in the form that differs is refused by the limiter `otp_verify`. @throws CodeProblem */
    public function verify(CodeRequest $request, StartDoctorSignUp $signUp): RedirectResponse
    {
        $session = $request->session();
        $phone = $session->get(WebSignIn::PHONE);
        if ($this->step($request) !== self::CODE || ! is_string($phone)) {
            return $this->restart($request, 'code_required');
        }
        $issued = $signUp->handle($phone, (string) $request->input('code'));
        $session->put(RateLimits::SESSION_TICKET, $issued->ticket);
        $session->put(WebSignIn::STEP, self::ACCOUNT);

        return redirect(self::ACCOUNT_PAGE, 303);
    }

    public function showAccount(Request $request): Response|RedirectResponse
    {
        if (! $this->registration->isOpen() || $this->ticket($request) === null) {
            // A refusal of the form that ended this sign-up is still told, on the first page.
            return $this->restart($request, AuthPages::problem($request)['code'] ?? 'ticket_invalid');
        }

        return AuthPages::render('console/sign-up/account', [
            'phoneMasked' => (string) AuthPages::maskedPhone($request),
            'sexes' => OwnLimits::SEXES,
            'languages' => SpokenLanguages::CODES,
            'pinLength' => 6,
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => self::ACCOUNT_PAGE, 'cancel' => self::START_PAGE.'/cancel'],
        ]);
    }

    /** @throws CodeProblem|AuthProblem|DoctorProblem */
    public function register(SignUpAccountRequest $request, RegisterDoctorApplicant $register): RedirectResponse
    {
        $ticket = $this->ticket($request);
        if ($ticket === null) {
            return $this->restart($request, 'ticket_invalid');
        }
        try {
            $result = $register->handle($ticket, $request->values(), DeviceInfo::fromRequest($request, Surface::Console), app()->getLocale());
        } catch (CodeProblem|AuthProblem $refused) {
            // A ticket that is used or too old, or a number somebody took: no second try can help. A PIN can be typed again.
            if ($refused instanceof CodeProblem || $refused->problem === 'number_taken') {
                $request->session()->forget(WebSignIn::PROGRESS_KEYS);
            }

            throw $refused;
        }

        return AuthPages::follow($request, Surface::Console, $result)->setTargetUrl(PublicUrl::to('/console/application'));
    }

    public function cancel(Request $request, ConsumeTicket $tickets): RedirectResponse
    {
        $ticket = $this->ticket($request);
        if ($ticket !== null) {
            try {
                $tickets->consume($ticket, TicketKind::SignUp, Surface::Console);
            } catch (CodeProblem) {
                // Used or too old already: it opens nothing any more.
            }
        }
        $request->session()->forget(WebSignIn::PROGRESS_KEYS);

        return redirect(self::START_PAGE, 303);
    }

    /** The ticket of this sign-up, once the number is proven. */
    private function ticket(Request $request): ?string
    {
        return $this->step($request) === self::ACCOUNT ? RateLimits::currentTicket($request) : null;
    }

    /** The step of this flow in the session, or null (none in progress, or another flow's). */
    private function step(Request $request): ?string
    {
        $step = AuthPages::currentStep($request, Surface::Console);

        return $request->session()->get(WebSignIn::FLOW) === self::FLOW && in_array($step, [self::CODE, self::ACCOUNT], true) ? $step : null;
    }

    private function restart(Request $request, string $code): RedirectResponse
    {
        $request->session()->forget(WebSignIn::PROGRESS_KEYS);
        $request->session()->flash(AuthProblem::FLASH, ['code' => $code, 'minutes' => null]);

        return redirect(self::START_PAGE, 303);
    }
}
