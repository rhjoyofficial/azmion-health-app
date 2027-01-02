<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Earnings\LeftShare;
use App\Modules\Payments\Http\Requests\LeftShareRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;

/** The doctor did not come, and something of the price is left (plan-WP-13 decision 37). Each press is one request to LeftShare. */
final class LeftSharesController
{
    public function ask(LeftShareRequest $request, string $earning, LeftShare $share): RedirectResponse
    {
        $share->ask(MoneyToast::staff($request), strtolower($earning), $request->to(), $request->note());

        return MoneyToast::back('waits', MoneyAddress::REFUNDS);
    }
}
