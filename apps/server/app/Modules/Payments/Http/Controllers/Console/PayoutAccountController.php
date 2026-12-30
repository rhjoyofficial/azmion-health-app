<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Console;

use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Actions\ChangePayoutAccount;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Support\StepUpPrompt;
use App\Modules\Payments\Contracts\DoctorPayouts;
use App\Modules\Payments\Http\Requests\PayoutAccountRequest;
use App\Modules\Payments\Http\Support\EarningsToast;
use App\Modules\Payments\Support\OwnEarnings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** The account that the earnings go to. The page never holds the whole number, not even for its owner: whoever finds an open page sees four digits. */
final class PayoutAccountController
{
    public function show(Request $request, OwnEarnings $earnings, DoctorPayouts $payouts, SettingsService $settings, StepUpPrompt $stepUp): Response
    {
        $user = self::user($request);
        $doctor = $earnings->doctor($user);

        return AuthPages::render('console/earnings/account', [
            'doctorName' => $doctor->name,
            'account' => $doctor->account === null ? null : [
                'method' => $doctor->account->method, 'holder' => $doctor->account->holder, 'provider' => $doctor->account->provider,
                'branch' => $doctor->account->branch, 'last4' => $doctor->account->last4(),
            ],
            'changedAt' => $doctor->account === null ? null : $doctor->accountChangedAt?->toIso8601ZuluString(),
            'waitHours' => $settings->int('payouts.bank_change_cooloff_hours'),
            'saveUrl' => $payouts->isStoppedAfterRecovery($doctor->doctorId) ? null : PublicUrl::to('/console/earnings/account'),
            'backUrl' => PublicUrl::to('/console/earnings'),
            'stepUp' => $stepUp->for($user),
            'problem' => AuthPages::problem($request),
        ]);
    }

    public function update(PayoutAccountRequest $request, ChangePayoutAccount $change): RedirectResponse
    {
        $change->handle(self::user($request), $request->account());

        return EarningsToast::back('account_saved');
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
