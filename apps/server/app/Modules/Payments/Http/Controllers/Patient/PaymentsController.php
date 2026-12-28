<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Core\Http\ListQuery;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Support\OwnPayments;
use Illuminate\Http\Request;
use Inertia\Response;

/** "My payments", and one of them. */
final class PaymentsController
{
    public function index(Request $request, OwnPayments $payments): Response
    {
        $page = $payments->page(AccountPages::user($request), ListQuery::from($request))->through(PaymentPages::row(...))->toArray();

        return AuthPages::render('patient/payments/index', ['payments' => ['data' => $page['data'], 'meta' => $page['meta']]]);
    }

    public function show(Request $request, string $checkout, OwnPayments $payments, PaymentPages $pages): Response
    {
        $payer = AccountPages::user($request);

        return AuthPages::render('patient/payments/show', $pages->show($payer, $payments->open($payer, $checkout)));
    }
}
