<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Auth\Contracts\InviteDoor;
use App\Core\Http\RateLimits;
use App\Core\Settings\SettingsService;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RegisterPatient;
use App\Modules\Accounts\Http\Requests\ConsentTicksRequest;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Http\Requests\SignUpDetailsRequest;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\AuthProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * WB-15 patient sign-up on the website (FL-01, plan-WP-07 decision 36): after the code, the two ticks, then the
 * details step. The sign-up ticket stays in the encrypted session; the ticks, their versions and the language of the
 * texts shown wait there between the two steps (the language may be switched on either page) and are written with the account in RegisterPatient's single transaction.
 */
final class SignUpController
{
    public function __construct(private readonly ConsentStatus $consent) {}

    public function showConsent(Request $request): Response|RedirectResponse
    {
        if (! $this->inSignUp($request)) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }

        return AuthPages::render('patient/auth/sign-up-consent', [
            'phoneMasked' => (string) AuthPages::maskedPhone($request),
            'documents' => ConsentPages::documents($this->consent->current(app()->getLocale())),
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => '/app/sign-up/consent', 'cancel' => '/app/sign-up/cancel'],
        ]);
    }

    public function submitConsent(ConsentTicksRequest $request): RedirectResponse
    {
        if (! $this->inSignUp($request)) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }
        $required = $this->consent->shown($request->shownLocale())->get('signup_required');
        $ticks = $request->ticks();
        $versions = $request->versions();
        if ($required === null || ($ticks['signup_required'] ?? false) !== true || ($versions['signup_required'] ?? 0) !== $required->version) {
            throw new AuthProblem('consent_required', 422);
        }
        $request->session()->put(WebSignIn::SIGN_UP_TICKS, ['ticks' => $ticks, 'versions' => $versions, ShownLocale::FIELD => $request->shownLocale()]);
        $request->session()->put(WebSignIn::STEP, SignInStep::SignUpDetails->value);

        return redirect('/app/sign-up/details', 303);
    }

    public function showDetails(Request $request, SettingsService $settings, InviteDoor $invites): Response|RedirectResponse
    {
        if (! $this->inSignUp($request, SignInStep::SignUpDetails)) {
            return $this->inSignUp($request) ? redirect('/app/sign-up/consent', 303) : AuthPages::restart($request, Surface::PatientWeb);
        }

        return AuthPages::render('patient/auth/sign-up-details', [
            'phoneMasked' => (string) AuthPages::maskedPhone($request),
            'ownAccountAge' => $settings->int('accounts.own_account_age'),
            ...ConsentPages::areas(app()->getLocale()),
            'sexes' => ['female', 'male', 'other'],
            'languages' => ['bn', 'en'],
            'pinLength' => 6,
            'takesInvites' => $invites->isOpen(),
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => '/app/sign-up/details', 'back' => '/app/sign-up/back'],
        ]);
    }

    public function submitDetails(SignUpDetailsRequest $request, RegisterPatient $register): RedirectResponse
    {
        $ticket = RateLimits::currentTicket($request);
        $ticks = $request->session()->get(WebSignIn::SIGN_UP_TICKS);
        if ($ticket === null || ! is_array($ticks) || ! $this->inSignUp($request, SignInStep::SignUpDetails)) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }
        $shownLocale = $ticks[ShownLocale::FIELD] ?? null;
        if (! is_string($shownLocale)) {
            // Ticks kept before the page sent its language: nobody can say which text was read, so it is shown again.
            return $this->back($request);
        }
        $result = $register->handle(Surface::PatientWeb, $ticket, $request->details(), (array) $ticks['ticks'], (array) $ticks['versions'], $shownLocale,
            DeviceInfo::fromRequest($request, Surface::PatientWeb), $request->inviteCode());

        return AuthPages::follow($request, Surface::PatientWeb, $result);
    }

    /** Back from the details step to the ticks (nothing is lost but the ticks). */
    public function back(Request $request): RedirectResponse
    {
        if (! $this->inSignUp($request)) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }
        $request->session()->put(WebSignIn::STEP, SignInStep::SignUpConsent->value);

        return redirect('/app/sign-up/consent', 303);
    }

    public function cancel(Request $request): RedirectResponse
    {
        $request->session()->forget(WebSignIn::PROGRESS_KEYS);

        return redirect('/app/sign-in', 303);
    }

    private function inSignUp(Request $request, ?SignInStep $step = null): bool
    {
        $at = AuthPages::currentStep($request, Surface::PatientWeb);
        $ok = $step === null ? in_array($at, [SignInStep::SignUpConsent->value, SignInStep::SignUpDetails->value], true) : $at === $step->value;

        return $ok && RateLimits::currentTicket($request) !== null;
    }
}
