<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Bank\SolveDifference;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Support\BankPages;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The one list of what does not agree (plan-WP-13 decision 41), and how a person ends one. */
final class DifferencesController
{
    public function index(Request $request, BankPages $pages): Response
    {
        return Inertia::render('admin/money/differences', $pages->differences(MoneyToast::staff($request), $request));
    }

    public function solve(MoneyNoteRequest $request, string $difference, SolveDifference $solve): RedirectResponse
    {
        $solve->handle(MoneyToast::staff($request), strtolower($difference), $request->note());

        return MoneyToast::back('difference_solved', MoneyAddress::DIFFERENCES);
    }
}
