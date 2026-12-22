<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\RateLimits;
use App\Modules\Accounts\Actions\ConsentStatus;
use App\Modules\Accounts\Actions\RecordConsentTicks;
use App\Modules\Accounts\Http\Requests\ConsentTicksRequest;
use App\Modules\Foundation\Http\Controllers\Api\SignInController;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\SignInFlow;
use App\Modules\Foundation\SignIn\SignInStep;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\JsonResponse;

/** POST /api/v1/auth/gates/consent (patient app): the re-consent gate on the second-step ticket (decision 33). */
final class GateConsentController
{
    public function __invoke(ConsentTicksRequest $request, SignInFlow $flow, ConsentStatus $consent, RecordConsentTicks $record): JsonResponse
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();
        $user = $flow->atGate(Surface::PatientApp, $ticket, SignInStep::GateConsent);
        $personId = $consent->personId($user) ?? throw new AuthProblem('consent_required', 422);
        $record->handle($user, $personId, $request->ticks(), $request->versions(), $request->shownLocale(), 'reconsent', null);

        return SignInController::answer($flow->continueAfterGate(Surface::PatientApp, $ticket, DeviceInfo::fromRequest($request, Surface::PatientApp), SignInStep::GateConsent));
    }
}
