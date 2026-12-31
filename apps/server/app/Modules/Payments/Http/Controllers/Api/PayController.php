<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Checkout\StopPayment;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Support\StartedPayment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The twin of Patient\PayController for the app. `address` is a path of ours or the page of the bank; null when nothing was left to pay. */
final class PayController
{
    public function store(PayRequest $request, string $booking, StartPayment $start): JsonResponse
    {
        $started = $start->handle(AccountPages::user($request), 'booking', $booking, $request->useWallet(), $request->totalTaka(), $request->instead(), $request->wish());

        return self::started($started);
    }

    public static function started(StartedPayment $started): JsonResponse
    {
        return new JsonResponse(['data' => [
            'checkout_id' => $started->checkoutId, 'payment_id' => $started->paymentId, 'is_paid' => $started->isPaid(), 'address' => $started->address,
        ]], 201);
    }

    public function stop(Request $request, string $checkout, StopPayment $stop): JsonResponse
    {
        return new JsonResponse(['data' => ['stopped' => $stop->handle(AccountPages::user($request), $checkout)]]);
    }
}
