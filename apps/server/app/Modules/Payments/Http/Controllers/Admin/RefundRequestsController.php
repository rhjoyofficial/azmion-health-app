<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Refunds\AnswerRequest;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Http\Requests\AskForPayerRequest;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;

/** A patient asked for money back: written down by support, answered by finance. */
final class RefundRequestsController
{
    public function store(AskForPayerRequest $request, string $checkout, AskRefund $ask): RedirectResponse
    {
        $ask->forPayer(MoneyToast::staff($request), strtolower($checkout), $request->reason());

        return MoneyToast::back('asked');
    }

    public function answer(MoneyNoteRequest $request, string $id, AnswerRequest $answer): RedirectResponse
    {
        $answer->handle(MoneyToast::staff($request), strtolower($id), $request->note());

        return MoneyToast::back('answered', MoneyAddress::REFUNDS);
    }
}
