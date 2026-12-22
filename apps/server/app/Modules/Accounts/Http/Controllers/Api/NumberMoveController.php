<?php

declare(strict_types=1);

namespace App\Modules\Accounts\Http\Controllers\Api;

use App\Core\Settings\SettingsService;
use App\Core\Time\DhakaTime;
use App\Modules\Accounts\Actions\Moves\CheckNumberMoveCode;
use App\Modules\Accounts\Actions\Moves\RequestNumberMoveCode;
use App\Modules\Accounts\Http\Requests\NumberMoveCodeRequest;
use App\Modules\Foundation\SignIn\Surface;
use App\Modules\Foundation\Support\CodeProblem;
use Carbon\CarbonInterface;
use Illuminate\Http\JsonResponse;

/**
 * The guest's lost-number move in the patient app (spec/05 /phone-change-requests, plan-WP-08 decision 37): the code to the
 * new number, its check (the answer carries the single-use `phone_move` ticket once), then the form. The signed-in number
 * change of WP-07 is PhoneMoveController.
 */
final class NumberMoveController
{
    /** The same answer for every number. @throws CodeProblem */
    public function code(NumberMoveCodeRequest $request, RequestNumberMoveCode $codes, SettingsService $settings): JsonResponse
    {
        $codes->handle(Surface::PatientApp, (string) $request->validated('phone'), app()->getLocale());

        return response()->json(['sent' => true, 'code_valid_minutes' => $settings->int('otp.valid_minutes')], 202)->header('Cache-Control', 'no-store');
    }

    /** @throws CodeProblem */
    public function verify(NumberMoveCodeRequest $request, CheckNumberMoveCode $codes): JsonResponse
    {
        $issued = $codes->handle(Surface::PatientApp, (string) $request->validated('phone'), (string) $request->validated('code'));
        $expires = $issued->model->getAttribute('expires_at');

        return response()->json([
            'ticket' => $issued->ticket,
            'ticket_expires_at' => $expires instanceof CarbonInterface ? DhakaTime::toDhaka($expires)->toIso8601String() : null,
        ])->header('Cache-Control', 'no-store');
    }
}
