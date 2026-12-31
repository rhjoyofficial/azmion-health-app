<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Checkout\QuoteCheckout;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The twin of Patient\OrderPayController for the app. */
final class OrderPayController
{
    private const string TYPE = 'service_order';

    public function show(Request $request, string $order, QuoteCheckout $quote, Purposes $purposes): JsonResponse
    {
        return PaymentsController::offer($quote->handle(AccountPages::user($request), self::TYPE, $order), $purposes);
    }

    public function store(PayRequest $request, string $order, StartPayment $start): JsonResponse
    {
        return PayController::started($start->handle(AccountPages::user($request), self::TYPE, $order, $request->useWallet(), $request->totalTaka(), $request->instead()));
    }
}
