<?php

declare(strict_types=1);

namespace App\Modules\Foundation\Http\Controllers\Web;

use App\Core\Http\RateLimits;
use App\Core\Time\Clock;
use App\Core\Ui\SharedUiProps;
use App\Models\User;
use App\Modules\Foundation\Actions\ConsumeTicket;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Http\Requests\SecondStepRequest;
use App\Modules\Foundation\Models\UserTwoFactor;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use App\Modules\Foundation\Support\RecoveryCodes;
use App\Modules\Foundation\Support\TicketKind;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/** WB-16 / DC-01 / AD-01 second step (plan-WP-07 decisions 13 to 15, 21, R1, R6, R7): the ticket in the session. */
final class SecondStepController
{
    public function __construct(
        private readonly SignInFlow $flow,
        private readonly ConsumeTicket $tickets,
        private readonly Clock $clock,
    ) {}

    public function show(Request $request, string $surface): Response|RedirectResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $user = $this->ticketUser($request, $at);
        if (! $user instanceof User || AuthPages::currentStep($request, $at) !== 'second_step') {
            return AuthPages::restart($request, $at);
        }
        $twoFactor = UserTwoFactor::query()->where('user_id', $user->id)->first();
        $method = $twoFactor?->method === 'totp' ? 'totp' : 'pin';
        $locked = $user->pin_locked_until !== null && $user->pin_locked_until->greaterThan($this->clock->now());
        $askAdmin = $user->account_kind !== 'patient' && $user->pin_reset_required;
        $base = AuthPages::base($at);

        return AuthPages::render(AuthPages::folder($at).'/auth/second-step', [
            'surface' => $at->value,
            'method' => $method,
            'recoveryAllowed' => $method === 'totp' && RecoveryCodes::remaining($twoFactor->recovery_codes_enc) > 0,
            'phoneMasked' => (string) AuthPages::maskedPhone($request),
            'problem' => AuthPages::problem($request),
            'state' => $askAdmin ? 'ask_admin' : ($locked ? 'locked' : 'ready'),
            'actions' => [
                'submit' => "{$base}/sign-in/second-step",
                'forgotPin' => $at->isPatientSide() ? "{$base}/pin/forgot" : null,
                'cancel' => "{$base}/sign-in/change-number",
            ],
        ]);
    }

    public function submit(SecondStepRequest $request, string $surface): HttpResponse
    {
        $at = Surface::fromPrefix($surface) ?? abort(404);
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null || AuthPages::currentStep($request, $at) !== 'second_step') {
            return AuthPages::restart($request, $at);
        }

        $result = $this->flow->secondStep($at, $ticket, $request->pin(), $request->code(), $request->recoveryCode(), DeviceInfo::fromRequest($request, $at));
        if ($result->recoveryCodesLeft !== null) {
            // Waits in the session until a page that draws the banner has been served, then it is gone
            // (RecoveryCodeNotice, `notices.recoveryCodeUsed`, decision 14).
            $request->session()->put(SharedUiProps::RECOVERY_CODE_USED_SESSION_KEY, $result->recoveryCodesLeft);
        }

        return AuthPages::follow($request, $at, $result);
    }

    private function ticketUser(Request $request, Surface $surface): ?User
    {
        $ticket = RateLimits::currentTicket($request);
        if ($ticket === null) {
            return null;
        }
        try {
            $row = $this->tickets->find($ticket, TicketKind::SecondStep, $surface);
        } catch (CodeProblem) {
            return null;
        }

        return User::query()->find((string) $row->getAttribute('user_id'));
    }
}
