<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Http\Requests\ReasonRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The payer asks for money back, or for it in the wallet. */
final class RefundsController
{
    public function ask(ReasonRequest $request, string $checkout, AskRefund $ask): RedirectResponse
    {
        $ask->byPayer(AccountPages::user($request), $checkout, $request->reason());

        return redirect()->back(303);
    }

    public function toWallet(Request $request, string $refund, RetryRefund $retry): RedirectResponse
    {
        $retry->intoWalletByPayer(AccountPages::user($request), $refund);

        return redirect()->back(303);
    }
}
