<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Models\User;
use App\Modules\Accounts\Actions\Consent\AiListeningStatus;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Http\Requests\ConsentTicksRequest;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\DueDependants;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * Re-consent (FR-ACC-08, plan-WP-07 decision 33, FL-43): as the last sign-in gate (`/app/sign-in/gates/consent`, on
 * the second-step ticket) and, signed in, at `/app/consent/renew` when a new version was published. Declining the
 * required tick signs the person out (the gate: the sign-in stops) with the explanation; the optional tick may be
 * declined.
 */
final class ConsentController
{
    public function __construct(
        private readonly ConsentStatus $consent,
        private readonly RecordConsentTicks $record,
        private readonly SignInFlow $flow,
    ) {}

    public function showGate(Request $request, AiListeningStatus $listening): Response|RedirectResponse
    {
        $user = $this->gateUser($request);
        if ($user === null) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }

        // Still a guest: every page of the signed-in links leads back to sign-in, and a dependant is nobody's business yet.
        return $this->page($request, $user, '/app/sign-in/gates/consent', $listening);
    }

    public function submitGate(ConsentTicksRequest $request): RedirectResponse
    {
        $user = $this->gateUser($request);
        $ticket = RateLimits::currentTicket($request);
        if ($user === null || $ticket === null) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }
        if (($request->ticks()['signup_required'] ?? false) !== true) {
            return AuthPages::restart($request, Surface::PatientWeb, 'consent_required');
        }
        $personId = $this->consent->personId($user) ?? throw new AuthProblem('consent_required', 422);
        $this->record->handle($user, $personId, $request->ticks(), $request->versions(), $request->shownLocale(), 'reconsent', null);

        return AuthPages::follow($request, Surface::PatientWeb,
            $this->flow->continueAfterGate(Surface::PatientWeb, $ticket, DeviceInfo::fromRequest($request, Surface::PatientWeb), SignInStep::GateConsent));
    }

    public function showRenew(Request $request, AiListeningStatus $listening, DueDependants $dependants): Response|RedirectResponse
    {
        $user = $request->user();
        if (! $user instanceof User || $this->consent->isCurrent($user)) {
            return redirect('/app', 303);
        }

        $personId = $this->consent->personId($user);

        // plan-WP-08 decisions 24 and 50: what stays open while the consent waits, and each dependant who is due as well.
        return $this->page($request, $user, '/app/consent/renew', $listening,
            links: $personId === null ? null : ['consentHistory' => "/app/people/{$personId}/consents", 'devices' => '/app/settings/devices', 'signOut' => '/sign-out'],
            dependantsDue: $dependants->all($user));
    }

    public function submitRenew(ConsentTicksRequest $request, SignOut $signOut, DueDependants $dependants): RedirectResponse
    {
        $user = $request->user();
        if (! $user instanceof User) {
            return redirect('/app/sign-in', 303);
        }
        if (($request->ticks()['signup_required'] ?? false) !== true) {
            $signOut->web($request, 'signed_out');
            $request->session()->flash(AuthProblem::FLASH, ['code' => 'consent_required', 'minutes' => null]);

            return redirect('/app/sign-in', 303);
        }
        $personId = $this->consent->personId($user) ?? throw new AuthProblem('consent_required', 422);
        $deviceSessionId = $request->session()->get(SignInFlow::SESSION_DEVICE);
        $this->record->handle($user, $personId, $request->ticks(), $request->versions(), $request->shownLocale(), 'reconsent', is_string($deviceSessionId) ? $deviceSessionId : null);

        // plan-WP-08 decision 50: a dependant whose consent is due is offered next; it may be left for later.
        return redirect($dependants->nextUrl($user) ?? '/app', 303);
    }

    /**
     * @param  array{consentHistory: string, devices: string, signOut: string}|null  $links  null for a guest at the gate
     * @param  list<array{personId: string, name: string, consentUrl: string}>  $dependantsDue
     */
    private function page(Request $request, User $user, string $submit, AiListeningStatus $listening, ?array $links = null, array $dependantsDue = []): Response
    {
        $personId = $this->consent->personId($user);

        return AuthPages::render('patient/auth/renew-consent', [
            'documents' => ConsentPages::documents($this->consent->due($user, app()->getLocale()), true),
            'dataRightsUrl' => '/app/account/data-rights',
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => $submit],
            'aiListeningOff' => $personId !== null && $listening->withdrawnAlone($personId),
            'links' => $links,
            'dependantsDue' => $dependantsDue,
        ]);
    }

    private function gateUser(Request $request): ?User
    {
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || AuthPages::currentStep($request, Surface::PatientWeb) !== SignInStep::GateConsent->value) {
            return null;
        }
        try {
            return $this->flow->atGate(Surface::PatientWeb, $ticket, SignInStep::GateConsent);
        } catch (CodeProblem|AuthProblem) {
            return null;
        }
    }
}
