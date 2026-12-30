<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Dues\WaiveDue;
use App\Modules\Payments\Actions\Finance\ListDues;
use App\Modules\Payments\Http\Requests\MoneyNoteRequest;
use App\Modules\Payments\Http\Support\MoneyAddress;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** What patients still owe, and letting go of one of these amounts (plan-WP-13 decision 33). */
final class DuesController
{
    public function index(Request $request, ListDues $list): Response
    {
        return Inertia::render('admin/money/dues', $list->handle(MoneyToast::staff($request), $request));
    }

    public function waive(MoneyNoteRequest $request, string $due, WaiveDue $waive): RedirectResponse
    {
        return MoneyToast::back($waive->handle(MoneyToast::staff($request), strtolower($due), $request->note()) ? 'waived' : 'waits', MoneyAddress::DUES);
    }
}
