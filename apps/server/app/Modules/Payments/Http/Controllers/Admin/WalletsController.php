<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Wallet\AdjustWallet;
use App\Modules\Payments\Http\Requests\AdjustWalletRequest;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;

/** A wallet changed by hand (plan-WP-13 decision 30), from the page of a payment of its owner. */
final class WalletsController
{
    public function adjust(AdjustWalletRequest $request, string $user, AdjustWallet $adjust): RedirectResponse
    {
        return MoneyToast::back($adjust->handle(MoneyToast::staff($request), strtolower($user), $request->direction(), $request->taka(), $request->note()) ? 'adjusted' : 'waits');
    }
}
