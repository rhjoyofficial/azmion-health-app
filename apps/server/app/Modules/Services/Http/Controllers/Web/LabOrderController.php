<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Web;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Services\Actions\PlaceLabOrder;
use App\Modules\Services\Http\Requests\LabOrderRequest;
use App\Modules\Services\Http\Support\LabOrderPage;
use App\Modules\Services\Support\OrderAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;

/** What can be ordered (PA-78), and tests at a lab (PA-65). A placed order goes on to its payment. */
final class LabOrderController
{
    public function start(Request $request, OrderAccess $access, LabOrderPage $page): Response
    {
        $personId = BindPerson::person($request)->id;

        return AuthPages::render('patient/services/start', $page->start($access->side(AccountPages::user($request), $personId), $personId));
    }

    public function show(Request $request, OrderAccess $access, LabOrderPage $page): Response
    {
        $personId = BindPerson::person($request)->id;

        return AuthPages::render('patient/services/lab', $page->lab($access->side(AccountPages::user($request), $personId), $personId, $request));
    }

    public function store(LabOrderRequest $request, PlaceLabOrder $place): RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $order = $place->handle(AccountPages::user($request), $personId, $request->order());

        return redirect(PayAddress::order($personId, $order->id), 303);
    }
}
