<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Http\Requests\ReasonRequest;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The app asks for money back, or for it in the wallet. */
final class RefundsController
{
    public function ask(ReasonRequest $request, string $checkout, AskRefund $ask): JsonResponse
    {
        $asked = $ask->byPayer(AccountPages::user($request), $checkout, $request->reason());

        // The words are not said again: a phone may lie in another hand.
        return new JsonResponse(['data' => ['id' => $asked->id, 'status' => $asked->status, 'asked_at' => $asked->created_at->utc()->format('Y-m-d\TH:i:s\Z')]], $asked->wasRecentlyCreated ? 201 : 200);
    }

    /** Group C of WP-13a owns the Action; until it is joined this address answers 404. */
    public function toWallet(): never
    {
        throw new NotFoundHttpException;
    }
}
