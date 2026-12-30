<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Console;

use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Foundation\Support\StepUpPrompt;
use App\Modules\Payments\Actions\Withdrawals\AskWithdrawal;
use App\Modules\Payments\Actions\Withdrawals\CancelWithdrawal;
use App\Modules\Payments\Http\Requests\WithdrawRequest;
use App\Modules\Payments\Http\Support\EarningsToast;
use App\Modules\Payments\Http\Support\StatementFile;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\OwnEarnings;
use App\Modules\Payments\Support\PayoutsUnderWay;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as FileResponse;

/** The money of the doctor who is signed in: sums, withdrawals, and the paper of each payment. */
final class EarningsController
{
    public function index(Request $request, OwnEarnings $earnings, StatementFile $statements, PayoutsUnderWay $payouts, StepUpPrompt $stepUp): Response
    {
        $user = self::user($request);
        $doctor = $earnings->doctor($user);
        $sums = $earnings->sums($doctor->doctorId);
        $page = $earnings->withdrawals($doctor->doctorId, ListQuery::from($request))->through(static function (WithdrawalRequest $one) use ($statements): array {
            $row = OwnEarnings::row($one);

            return [...$row,
                'cancelUrl' => in_array($one->status, ['requested', 'approved'], true) ? PublicUrl::to("/console/earnings/withdrawals/{$one->id}/cancel") : null,
                'statementUrl' => $row['state'] === 'paid' && $one->payoutItem !== null ? $statements->address($one->payoutItem->id) : null];
        });
        $hasOpen = $payouts->isUnderWay($doctor->doctorId);

        return AuthPages::render('console/earnings/index', [
            ...$sums,
            'account' => $doctor->account === null ? null : ['method' => $doctor->account->method, 'provider' => $doctor->account->provider, 'last4' => $doctor->account->last4()],
            'hasOpenRequest' => $hasOpen,
            'withdrawals' => ['data' => $page->data, 'meta' => $page->meta],
            'shifts' => $earnings->shifts($doctor->doctorId),
            'withdrawUrl' => ! $hasOpen && $doctor->account !== null && $sums['missingTaka'] === 0 ? PublicUrl::to('/console/earnings/withdrawals') : null,
            'accountUrl' => PublicUrl::to('/console/earnings/account'),
            'stepUp' => $stepUp->for($user),
            'problem' => AuthPages::problem($request),
        ]);
    }

    public function store(WithdrawRequest $request, AskWithdrawal $ask): RedirectResponse
    {
        $ask->handle(self::user($request), $request->taka());

        return EarningsToast::back('asked');
    }

    public function cancel(Request $request, string $withdrawal, CancelWithdrawal $cancel): RedirectResponse
    {
        $cancel->handle(self::user($request), strtolower($withdrawal));

        return EarningsToast::back('cancelled');
    }

    public function statement(Request $request, string $item, StatementFile $statements): FileResponse
    {
        return $statements->toDoctor(self::user($request), strtolower($item));
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
