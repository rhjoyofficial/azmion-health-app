<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Refunds\AnswerRequest;
use App\Modules\Payments\Actions\Refunds\AskRefund;
use App\Modules\Payments\Http\Requests\AskForPayerRequest;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use App\Modules\Payments\Support\PaymentProblem;
use Illuminate\Http\RedirectResponse;

/** A patient asked for money back: written down by support, answered by finance. */
final class RefundRequestsController
{
    private const string FIELD = 'ask';

    public function store(AskForPayerRequest $request, string $checkout, AskRefund $ask): RedirectResponse
    {
        try {
            $ask->forPayer(MoneyToast::staff($request), strtolower($checkout), $request->reason());
        } catch (PaymentProblem $no) {
            // The page of a booking has a cancel too: a field of its own keeps the words of the two apart.
            throw new PaymentProblem($no->problem, $no->status, self::FIELD, $no->facts);
        }

        return MoneyToast::back('asked');
    }

    public function answer(MoneyNoteRequest $request, string $id, AnswerRequest $answer): RedirectResponse
    {
        $answer->handle(MoneyToast::staff($request), strtolower($id), $request->note());

        return MoneyToast::back('answered', MoneyAddress::REFUNDS);
    }
}
