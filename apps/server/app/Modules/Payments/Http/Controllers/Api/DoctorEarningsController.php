<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Http\Support\AccountPages;
use App\Modules\Payments\Actions\Withdrawals\AskWithdrawal;
use App\Modules\Payments\Http\Requests\WithdrawRequest;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\OwnEarnings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The own money for the doctor app (spec/05 M08): the same facts from the same classes as the website. */
final class DoctorEarningsController
{
    private const array PRIVATE = ['Cache-Control' => 'no-store, private'];

    public function show(Request $request, OwnEarnings $earnings): JsonResponse
    {
        $sums = $earnings->sums($earnings->doctor(AccountPages::user($request))->doctorId);

        return new JsonResponse(['data' => ['available_taka' => $sums['readyTaka'], 'pending_taka' => $sums['waitingTaka'], 'in_payout_taka' => $sums['inPayoutTaka'],
            'paid_taka' => $sums['paidTaka'], 'minimum_taka' => $sums['minimumTaka'], 'needed_taka' => $sums['missingTaka'], 'hold_days' => $sums['holdDays']]], headers: self::PRIVATE);
    }

    public function index(Request $request, OwnEarnings $earnings): JsonResponse
    {
        $doctorId = $earnings->doctor(AccountPages::user($request))->doctorId;

        return new JsonResponse($earnings->withdrawals($doctorId, ListQuery::from($request))->through(self::row(...))->toArray(), headers: self::PRIVATE);
    }

    public function store(WithdrawRequest $request, AskWithdrawal $ask): JsonResponse
    {
        return new JsonResponse(['data' => self::row($ask->handle(AccountPages::user($request), $request->taka()))], 201, self::PRIVATE);
    }

    /** @return array<string, mixed> */
    private static function row(WithdrawalRequest $request): array
    {
        $row = OwnEarnings::row($request);

        return ['id' => $row['id'], 'amount_taka' => $row['amountTaka'], 'status' => $row['state'], 'asked_at' => $row['askedAt'], 'reason' => $row['isOurReason'] ? null : $row['reason'],
            'reason_code' => $row['isOurReason'] ? $row['reason'] : null, 'paid_at' => $row['paidAt'], 'account_last4' => $row['accountLast4'], 'reference' => $row['reference']];
    }
}
