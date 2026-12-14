<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Core\Phone\BdPhone;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\EnrolRequest;
use App\Modules\Foundation\Http\Requests\NewPinRequest;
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
 * The first sign-in gates of decision 23 on the staff and doctor surfaces: set a 6-digit PIN (R7 window) and set up
 * the second step (PIN by default, or an authenticator app). Each gate answers only when it is the NEXT gate of a
 * sign-in whose second step passed (SignInFlow::atGate), so no gate is skipped by opening another URL.
 */
final class GateController
{
    public function __construct(private readonly SignInFlow $flow) {}

    public function showSetPin(Request $request, string $surface): Response|RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        if (! $this->at($request, $at, SignInStep::GateSetPin)) {
            return AuthPages::restart($request, $at);
        }
        $base = AuthPages::base($at);

        return AuthPages::render(AuthPages::folder($at).'/auth/set-pin', [
            'surface' => $at->value,
            'pinLength' => 6,
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => "{$base}/sign-in/gates/set-pin", 'cancel' => "{$base}/sign-in/change-number"],
        ]);
    }

    public function submitSetPin(NewPinRequest $request, string $surface): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || AuthPages::currentStep($request, $at) !== SignInStep::GateSetPin->value) {
            return AuthPages::restart($request, $at);
        }

        return AuthPages::follow($request, $at, $this->flow->setPinGate($at, $ticket, (string) $request->input('pin'),
            (string) $request->input('pin_confirmation'), DeviceInfo::fromRequest($request, $at)));
    }

    public function showEnrol(Request $request, string $surface): Response|RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        if (! $this->at($request, $at, SignInStep::GateEnrol)) {
            return AuthPages::restart($request, $at);
        }
        $totp = $request->session()->get(WebSignIn::TOTP);
        $user = $this->flow->atGate($at, (string) RateLimits::currentTicket($request), SignInStep::GateEnrol);
        $base = AuthPages::base($at);

        return AuthPages::render('admin/auth/enrol', [
            'surface' => $at->value,
            'totp' => is_array($totp) && is_string($totp['secret'] ?? null) ? [
                'qrDataUri' => (string) $totp['qr'],
                'secretText' => trim(chunk_split((string) $totp['secret'], 4, ' ')),
                'issuer' => (string) config('app.name'),
                'accountLabel' => BdPhone::mask((string) $user->phone_enc),
            ] : null,
            'problem' => AuthPages::problem($request),
            'actions' => ['submit' => "{$base}/sign-in/gates/enrol", 'cancel' => "{$base}/sign-in/change-number"],
        ]);
    }

    public function submitEnrol(EnrolRequest $request, string $surface): RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || AuthPages::currentStep($request, $at) !== SignInStep::GateEnrol->value) {
            return AuthPages::restart($request, $at);
        }
        $code = $request->input('code');

        return AuthPages::follow($request, $at, $this->flow->enrolGate($at, $ticket, (string) $request->input('method'),
            is_string($code) ? $code : null, DeviceInfo::fromRequest($request, $at)));
    }

    private function at(Request $request, Surface $surface, SignInStep $gate): bool
    {
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || AuthPages::currentStep($request, $surface) !== $gate->value) {
            return false;
        }
        try {
            $this->flow->atGate($surface, $ticket, $gate);
        } catch (CodeProblem|AuthProblem) {
            return false;
        }

        return true;
    }
}
