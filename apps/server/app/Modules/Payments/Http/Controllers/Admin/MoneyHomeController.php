<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Admin;

use App\Modules\Payments\Actions\Finance\ShowMoneyHome;
use App\Modules\Payments\Http\Support\MoneyToast;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/** The first page of finance: what waits for somebody. */
final class MoneyHomeController
{
    public function index(Request $request, ShowMoneyHome $show): Response
    {
        return Inertia::render('admin/money/index', $show->handle(MoneyToast::staff($request)));
    }
}
