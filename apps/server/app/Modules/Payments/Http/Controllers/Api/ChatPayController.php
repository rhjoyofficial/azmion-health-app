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

/** The twin of Patient\ChatPayController for the app. */
final class ChatPayController
{
    private const string TYPE = 'doctor_chat';

    public function show(Request $request, string $chat, QuoteCheckout $quote, Purposes $purposes): JsonResponse
    {
        return PaymentsController::offer($quote->handle(AccountPages::user($request), self::TYPE, $chat), $purposes);
    }

    public function store(PayRequest $request, string $chat, StartPayment $start): JsonResponse
    {
        return PayController::started($start->handle(AccountPages::user($request), self::TYPE, $chat, $request->useWallet(), $request->totalTaka(), $request->instead(), $request->wish()));
    }
}
