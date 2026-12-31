<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Http\RateLimits;
use App\Modules\Accounts\Actions\RegisterPatient;
use App\Modules\Accounts\Http\Requests\ShownLocale;
use App\Modules\Accounts\Http\Requests\SignUpDetailsRequest;
use App\Modules\Foundation\Http\Controllers\Api\SignInController;
use App\Modules\Foundation\SignIn\DeviceInfo;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Illuminate\Http\JsonResponse;

/** POST /api/v1/auth/register (spec/05 M02, decision 36): the sign-up ticket, the ticks, the details; answers the app token. */
final class RegisterController
{
    public function __invoke(SignUpDetailsRequest $request, RegisterPatient $register): JsonResponse
    {
        $ticket = RateLimits::currentTicket($request) ?? throw CodeProblem::ticketInvalid();
        $result = $register->handle(Surface::PatientApp, $ticket, $request->details(), (array) $request->input('ticks'),
            (array) $request->input('versions'), (string) $request->input(ShownLocale::FIELD), DeviceInfo::fromRequest($request, Surface::PatientApp), $request->inviteCode());

        return SignInController::answer($result, 201);
    }
}
