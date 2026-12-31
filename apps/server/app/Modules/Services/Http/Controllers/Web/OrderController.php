<?php

declare(strict_types=1);

namespace App\Modules\Services\Http\Controllers\Web;

use App\Core\Http\ListQuery;
use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Services\Actions\CancelOrder;
use App\Modules\Services\Actions\MyOrders;
use App\Modules\Services\Http\Support\OrderPages;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The orders of one person at partners (PA-70): the list, one of them, and leaving it. */
final class OrderController
{
    public function index(Request $request, MyOrders $orders, OrderPages $pages): Response
    {
        $personId = BindPerson::person($request)->id;
        $page = $orders->page(AccountPages::user($request), $personId, ListQuery::from($request));

        return AuthPages::render('patient/orders/index', $pages->list(BindPerson::basis($request), $personId, $page));
    }

    public function show(Request $request, string $person, string $order, MyOrders $orders, OrderPages $pages): Response
    {
        $opened = $orders->open(AccountPages::user($request), $order);
        if ($opened->person_id !== BindPerson::person($request)->id) {
            throw new NotFoundHttpException;
        }

        return AuthPages::render('patient/orders/show', $pages->show(AccountPages::user($request), BindPerson::basis($request), $opened));
    }

    public function cancel(Request $request, string $person, string $order, MyOrders $orders, CancelOrder $cancel): RedirectResponse
    {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        if ($orders->open($user, $order)->person_id !== $personId) {
            throw new NotFoundHttpException;
        }
        $cancel->handle($user, $order);
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('services.cancelled')]);

        return redirect(PayAddress::orderPage($personId, $order), 303);
    }
}
