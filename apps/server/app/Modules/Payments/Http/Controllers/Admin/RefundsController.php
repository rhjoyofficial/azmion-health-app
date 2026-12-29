<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Finance\ListRefunds;
use App\Modules\Payments\Actions\Refunds\DecideRefund;
use App\Modules\Payments\Actions\Refunds\RefundByHand;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Actions\Refunds\TellPanel;
use App\Modules\Payments\Http\Requests\HandRefundRequest;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Requests\PanelRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Refunds: by hand, the second person, again, into the wallet, and what the panel of the bank says. */
final class RefundsController
{
    public function index(Request $request, ListRefunds $list): Response
    {
        return Inertia::render('admin/money/refunds', $list->handle(MoneyToast::staff($request), $request));
    }

    public function store(HandRefundRequest $request, RefundByHand $refund): RedirectResponse
    {
        return self::back($refund->handle(MoneyToast::staff($request), $request->hand()) ? 'refunded' : 'waits');
    }

    public function approve(Request $request, string $refund, DecideRefund $decide): RedirectResponse
    {
        $decide->handle(MoneyToast::staff($request), strtolower($refund), true);

        return self::back('agreed');
    }

    public function refuse(Request $request, string $refund, DecideRefund $decide): RedirectResponse
    {
        $decide->handle(MoneyToast::staff($request), strtolower($refund), false);

        return self::back('refused');
    }

    public function again(Request $request, string $refund, RetryRefund $retry): RedirectResponse
    {
        $retry->again(MoneyToast::staff($request), strtolower($refund));

        return self::back('again');
    }

    public function toWallet(MoneyNoteRequest $request, string $refund, RetryRefund $retry): RedirectResponse
    {
        $retry->intoWallet(MoneyToast::staff($request), strtolower($refund), $request->note());

        return self::back('to_wallet');
    }

    public function panel(PanelRequest $request, string $refund, TellPanel $tell): RedirectResponse
    {
        $tell->ask(MoneyToast::staff($request), strtolower($refund), $request->arrived(), $request->note());

        return self::back('waits');
    }

    private static function back(string $what): RedirectResponse
    {
        return MoneyToast::back($what, MoneyAddress::REFUNDS);
    }
}
