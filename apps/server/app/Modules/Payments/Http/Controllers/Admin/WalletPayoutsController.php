<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Finance\ListWalletPayouts;
use App\Modules\Payments\Actions\Wallet\DecideWalletPayout;
use App\Modules\Payments\Actions\Wallet\TellPayoutPanel;
use App\Modules\Payments\Http\Requests\PanelRequest;
use App\Modules\Payments\Http\Requests\PayoutAskRequest;
use App\Modules\Payments\Http\Requests\PayoutPaidRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** Wallet money on its way out (plan-WP-13 decision 29): who has to agree, what is to be paid by hand, and what the bank did not take. */
final class WalletPayoutsController
{
    public function index(Request $request, ListWalletPayouts $list): Response
    {
        return Inertia::render('admin/money/wallet-payouts', $list->handle(MoneyToast::staff($request), $request));
    }

    public function ask(PayoutAskRequest $request, string $payout, DecideWalletPayout $decide): RedirectResponse
    {
        $decide->ask(MoneyToast::staff($request), strtolower($payout), $request->what(), $request->note());

        return self::back('waits');
    }

    public function refuse(Request $request, string $payout, DecideWalletPayout $decide): RedirectResponse
    {
        $decide->refuse(MoneyToast::staff($request), strtolower($payout));

        return self::back('payout_refused');
    }

    public function paid(PayoutPaidRequest $request, string $payout, DecideWalletPayout $decide): RedirectResponse
    {
        $decide->paid(MoneyToast::staff($request), strtolower($payout), $request->reference());

        return self::back('payout_paid');
    }

    /** JSON and never kept: the number stands on the screen of whoever asked, and nowhere else. */
    public function account(Request $request, string $payout, DecideWalletPayout $decide): JsonResponse
    {
        return new JsonResponse($decide->account(MoneyToast::staff($request), strtolower($payout)), headers: ['Cache-Control' => 'no-store, private']);
    }

    public function panel(PanelRequest $request, string $payout, TellPayoutPanel $tell): RedirectResponse
    {
        $tell->ask(MoneyToast::staff($request), strtolower($payout), $request->arrived(), $request->note());

        return self::back('waits');
    }

    private static function back(string $what): RedirectResponse
    {
        return MoneyToast::back($what, MoneyAddress::PAYOUTS);
    }
}
