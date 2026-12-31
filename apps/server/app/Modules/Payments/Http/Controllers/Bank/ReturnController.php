<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Bank;

use App\Core\Http\PublicUrl;
use App\Modules\Payments\Gateway\BankMessage;
use App\Modules\Payments\Gateway\PaymentDiary;
use App\Modules\Payments\Support\WayBack;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The browser of a payer comes back from the page of the bank, without a session (plan-WP-13 decision 10). What it says is not believed
 * and nobody is asked for it. It goes on to our own waiting page, which asks who is there, and asks the bank.
 */
final class ReturnController
{
    public function show(Request $request, PaymentDiary $diary, WayBack $back, string $result): RedirectResponse
    {
        $payment = BankMessage::from($request)?->payment();
        if ($payment !== null) {
            $diary->browser($payment, $result);
        }

        return new RedirectResponse(PublicUrl::to($payment === null ? '/app/payments' : $back->of($payment)), 303, ['Cache-Control' => 'no-store, private', 'Referrer-Policy' => 'no-referrer']);
    }
}
