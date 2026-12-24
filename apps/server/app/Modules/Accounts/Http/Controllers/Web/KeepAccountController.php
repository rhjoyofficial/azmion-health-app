<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Core\People\Contracts\WayBack;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\DataRights\KeepAccount;
use App\Modules\Accounts\Http\Requests\KeepAccountRequest;
use App\Modules\Accounts\Support\AccountsProblem;
use App\Modules\Accounts\Support\ConsentPages;
use App\Modules\Accounts\Support\PeopleLists;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\SignIn\WebSignIn;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/**
 * "Keep your account?": the sign-in gate of a switched-off account on the website (plan-WP-08 decision 51), on the
 * second-step ticket. Still a guest: the page says until when the person may come back and offers two answers. Whoever does
 * not stand at this gate goes back to the sign-in page and learns nothing.
 */
final class KeepAccountController
{
    private const string PAGE = '/app/sign-in/gates/keep-account';

    public function __construct(private readonly SignInFlow $flow, private readonly WayBack $wayBack) {}

    public function show(Request $request, ConsentStatus $consent, Clock $clock): Response|RedirectResponse
    {
        $user = $this->gateUser($request);
        $facts = $user === null ? null : $this->wayBack->of($user->id);
        if ($facts === null) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }
        $texts = $facts->consentNeeded ? ConsentPages::documents($consent->shown(app()->getLocale())->where('key', 'signup_required')) : [];

        return AuthPages::render('patient/auth/keep-account', [
            'eraseAfter' => PeopleLists::iso($facts->eraseAfter),
            'datePassed' => $facts->eraseAfter->lessThan($clock->now()),
            'consent' => $texts[0] ?? null,
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => self::PAGE],
        ]);
    }

    public function submit(KeepAccountRequest $request, KeepAccount $keep): RedirectResponse
    {
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || $this->gateStep($request) === null) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }
        try {
            if (! $request->keeps()) {
                $keep->confirmDeletion(Surface::PatientWeb, $ticket);

                return self::signInPage($request);
            }
            $keep->handle(Surface::PatientWeb, $ticket, $request->ticks(), $request->versions(), $request->shownLocale());
        } catch (AccountsProblem $problem) {
            if ($problem->problem === 'keep_needs_consent') {
                $request->session()->flash(AuthProblem::FLASH, ['code' => $problem->problem, 'minutes' => null]);

                return redirect(self::PAGE, 303);
            }

            return AuthPages::restart($request, Surface::PatientWeb, $problem->problem);
        } catch (AuthProblem $problem) {
            return AuthPages::restart($request, Surface::PatientWeb, $problem->problem);
        } catch (CodeProblem) {
            return AuthPages::restart($request, Surface::PatientWeb);
        }

        return AuthPages::follow($request, Surface::PatientWeb,
            $this->flow->continueAfterGate(Surface::PatientWeb, $ticket, DeviceInfo::fromRequest($request, Surface::PatientWeb), SignInStep::GateSwitchedOff));
    }

    /** The sign-in is over by the person's own choice: no message of an expired step. */
    private static function signInPage(Request $request): RedirectResponse
    {
        foreach (WebSignIn::PROGRESS_KEYS as $key) {
            $request->session()->forget($key);
        }

        return redirect('/app/sign-in', 303);
    }

    private function gateUser(Request $request): ?User
    {
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || $this->gateStep($request) === null) {
            return null;
        }
        try {
            return $this->flow->atGate(Surface::PatientWeb, $ticket, SignInStep::GateSwitchedOff);
        } catch (CodeProblem|AuthProblem) {
            return null;
        }
    }

    private function gateStep(Request $request): ?string
    {
        return AuthPages::currentStep($request, Surface::PatientWeb) === SignInStep::GateSwitchedOff->value ? SignInStep::GateSwitchedOff->value : null;
    }
}
