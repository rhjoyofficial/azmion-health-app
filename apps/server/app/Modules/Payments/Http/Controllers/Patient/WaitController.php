<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Actions\Checkout\WatchPayment;
use App\Modules\Payments\Http\Support\PaymentPages;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** "We are asking the bank" (plan-WP-13 decision 10). The way back from the bank proves nothing: the page says what the server knows. */
final class WaitController
{
    public function show(Request $request, string $payment, WatchPayment $watch, PaymentPages $pages): Response
    {
        $payer = AccountPages::user($request);

        return AuthPages::render('patient/payments/wait', $pages->wait($payer, $watch->handle($payer, $payment)));
    }

    public function state(Request $request, string $payment, WatchPayment $watch): JsonResponse
    {
        return new JsonResponse(PaymentPages::state($watch->handle(AccountPages::user($request), $payment)), headers: ['Cache-Control' => 'no-store, private']);
    }
}
