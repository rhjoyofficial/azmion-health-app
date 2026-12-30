<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Approvals\DecideApproval;
use App\Modules\Payments\Actions\Payouts\LeftAccount;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The second person says yes or no to what somebody asked (TwoPeople). */
final class ApprovalsController
{
    public function approve(Request $request, string $approval, DecideApproval $decide): RedirectResponse
    {
        $decide->handle(MoneyToast::staff($request), strtolower($approval), true);

        return MoneyToast::back('agreed');
    }

    public function refuse(Request $request, string $approval, DecideApproval $decide): RedirectResponse
    {
        $decide->handle(MoneyToast::staff($request), strtolower($approval), false);

        return MoneyToast::back('refused');
    }

    public function account(Request $request, string $approval, LeftAccount $account): JsonResponse
    {
        return new JsonResponse($account->read(MoneyToast::staff($request), strtolower($approval)), headers: ['Cache-Control' => 'no-store, private']);
    }
}
