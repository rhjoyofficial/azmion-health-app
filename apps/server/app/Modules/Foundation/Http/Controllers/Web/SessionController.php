<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Http\ProblemDetails;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\StepUp;
use App\Modules\Foundation\Http\Middleware\IdleTimeout;
use App\Modules\Foundation\Http\Requests\SecondStepRequest;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\IdleLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** POST /sign-out, /session/keepalive and /step-up (plan-WP-07 decisions 25 and 27, R20, R28). */
final class SessionController
{
    public function __construct(private readonly SignOut $signOut, private readonly Clock $clock) {}

    public function signOut(Request $request): RedirectResponse
    {
        $surface = Surface::tryFrom((string) $request->session()->get(SignInFlow::SESSION_SURFACE)) ?? Surface::PatientWeb;
        $this->signOut->web($request, 'signed_out');

        return redirect('/'.$surface->prefix().'/sign-in', 303);
    }

    /**
     * "Stay signed in": the idle timer starts again (IdleTimeout already counted this POST as activity). With `X-Dorodi-Poll` it is
     * the question of a page whose own clock has run out: how long is left. That is no activity, and an idle session has ended
     * in IdleTimeout before it comes here. Another person in this browser meanwhile: nothing is left for the page that asks. Its
     * keepalive is refused then (409), and the session of the other person stays as it is.
     */
    public function keepalive(Request $request, IdleLimits $limits): Response
    {
        if (! IdleTimeout::counts($request)) {
            $isSame = $request->user() instanceof User && $request->input('user') === $request->user()->id;

            return response()->json(['secondsLeft' => $isSame ? $limits->secondsLeft($request, $this->clock->now()->getTimestamp()) : 0]);
        }

        $user = $request->user();
        if ($user instanceof User && IdleTimeout::isOfAnother($request, $user)) {
            return ProblemDetails::response($request, 409, 'other_account', (string) __('auth.session.not_yet'));
        }

        $request->session()->put(SignInFlow::SESSION_LAST_ACTIVITY, $this->clock->now()->getTimestamp());

        return $request->header('X-Inertia') !== null ? back(303) : response()->noContent();
    }

    /** "Confirm it is you" (decision 25): the second step again on this device session; the session id is regenerated. */
    public function stepUp(SecondStepRequest $request, StepUp $stepUp): Response
    {
        $user = $request->user();
        $deviceSessionId = $request->session()->get(SignInFlow::SESSION_DEVICE);
        if (! $user instanceof User || ! is_string($deviceSessionId)) {
            throw AuthProblem::deviceRevoked();
        }
        $stepUp->handle($user, $deviceSessionId, $request->pin(), $request->code(), $request->recoveryCode(), $request->session());

        return $request->header('X-Inertia') !== null ? back(303) : response()->noContent();
    }
}
