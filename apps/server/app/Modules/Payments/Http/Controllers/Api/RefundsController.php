<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Http\Requests\ReasonRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Support\OwnPayments;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The app asks for money back, or for it in the wallet. */
final class RefundsController
{
    public function ask(ReasonRequest $request, string $checkout, AskRefund $ask): JsonResponse
    {
        $asked = $ask->byPayer(AccountPages::user($request), $checkout, $request->reason());

        // The words are not said again: a phone may lie in another hand.
        return new JsonResponse(['data' => ['id' => $asked->id, 'status' => $asked->status, 'asked_at' => $asked->created_at->utc()->format('Y-m-d\TH:i:s\Z')]], $asked->wasRecentlyCreated ? 201 : 200);
    }

    /** The answer is the whole payment as it stands now: another refund has taken the place of this one. */
    public function toWallet(Request $request, string $refund, RetryRefund $retry, OwnPayments $payments, PaymentPages $pages): JsonResponse
    {
        $payer = AccountPages::user($request);

        return PaymentsController::whole($payer, $retry->intoWalletByPayer($payer, $refund)->checkout_id, $payments, $pages);
    }
}
