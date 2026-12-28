<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Http\Requests\ReasonRequest;
use Illuminate\Http\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The payer asks for money back, or for it in the wallet. */
final class RefundsController
{
    public function ask(ReasonRequest $request, string $checkout, AskRefund $ask): RedirectResponse
    {
        $ask->byPayer(AccountPages::user($request), $checkout, $request->reason());

        return redirect()->back(303);
    }

    /** Group C of WP-13a owns the Action; until it is joined this address answers 404 and no page shows the button. */
    public function toWallet(): never
    {
        throw new NotFoundHttpException;
    }
}
