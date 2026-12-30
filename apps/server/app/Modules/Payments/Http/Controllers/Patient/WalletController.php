<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Core\Http\ListQuery;
use App\Core\Ui\Words;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Actions\Wallet\AskWalletPayout;
use App\Modules\Payments\Actions\Wallet\StopWalletPayout;
use App\Modules\Payments\Http\Requests\WalletPayoutRequest;
use App\Modules\Payments\Http\Support\WalletPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** "My wallet": what is in it, what moved, what is still to pay, and the way out for the money (plan-WP-13 decisions 28 to 30). */
final class WalletController
{
    public function show(Request $request, WalletPages $pages): Response
    {
        $payer = AccountPages::user($request);
        $moves = $pages->moves($payer, ListQuery::from($request));

        return AuthPages::render('patient/payments/wallet', [...$pages->facts($payer), 'moves' => ['data' => $moves->data, 'meta' => $moves->meta],
            'stepUp' => AccountPages::stepUp(), 'problem' => AccountPages::problem($request)]);
    }

    public function ask(WalletPayoutRequest $request, AskWalletPayout $ask): RedirectResponse
    {
        $ask->handle(AccountPages::user($request), $request->taka(), $request->account());

        return self::back('asked');
    }

    public function stop(Request $request, string $payout, StopWalletPayout $stop): RedirectResponse
    {
        $stop->handle(AccountPages::user($request), strtolower($payout));

        return self::back('stopped');
    }

    private static function back(string $what): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get("payments.wallet.toast.{$what}")]);

        return redirect()->route('app.wallet.show', status: 303);
    }
}
