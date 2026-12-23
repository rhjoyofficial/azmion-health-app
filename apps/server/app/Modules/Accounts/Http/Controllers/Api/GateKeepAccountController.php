<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\RateLimits;
use App\Modules\Accounts\Actions\DataRights\KeepAccount;
use App\Modules\Accounts\Http\Requests\KeepAccountRequest;
use App\Modules\Foundation\Http\Controllers\Api\SignInController;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as Answer;

/** POST /api/v1/auth/gates/keep-account (patient app): the gate of a switched-off account (plan-WP-08 decision 51). */
final class GateKeepAccountController
{
    public function __invoke(KeepAccountRequest $request, KeepAccount $keep, SignInFlow $flow): Answer
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();
        if (! $request->keeps()) {
            $keep->confirmDeletion(Surface::PatientApp, $ticket);

            return new Response(status: 204);
        }
        $keep->handle(Surface::PatientApp, $ticket, $request->ticks(), $request->versions(), $request->shownLocale());

        return SignInController::answer($flow->continueAfterGate(Surface::PatientApp, $ticket, DeviceInfo::fromRequest($request, Surface::PatientApp), SignInStep::GateSwitchedOff));
    }
}
