<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Checkout\DecideHeldPayment;
use App\Modules\Payments\Actions\Finance\ListPayments;
use App\Modules\Payments\Actions\Finance\ShowPayment;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** All payments; one that the bank calls risky is let through or sent back here. */
final class PaymentsController
{
    public function index(Request $request, ListPayments $list): Response
    {
        return Inertia::render('admin/money/payments', ['payments' => $list->handle($request)]);
    }

    public function show(Request $request, string $payment, ShowPayment $show): Response
    {
        return Inertia::render('admin/money/payment', $show->handle(MoneyToast::staff($request), strtolower($payment)));
    }

    public function release(MoneyNoteRequest $request, string $payment, DecideHeldPayment $decide): RedirectResponse
    {
        $done = $decide->release(MoneyToast::staff($request), strtolower($payment), $request->note());

        return MoneyToast::back($done ? 'released' : 'waits', MoneyAddress::payment(strtolower($payment)));
    }

    public function refuse(MoneyNoteRequest $request, string $payment, DecideHeldPayment $decide): RedirectResponse
    {
        $done = $decide->refuse(MoneyToast::staff($request), strtolower($payment), $request->note());

        return MoneyToast::back($done ? 'sent_back' : 'waits', MoneyAddress::payment(strtolower($payment)));
    }
}
