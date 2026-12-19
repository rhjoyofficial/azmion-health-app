<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Foundation\Actions\StepUp;
use App\Modules\Foundation\Http\Requests\SecondStepRequest;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignOut;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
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

    /** "Stay signed in": the idle timer starts again (IdleTimeout already counted this POST as activity). */
    public function keepalive(Request $request): Response
    {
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
