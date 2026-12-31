<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Core\Ui\Words;
use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Actions\Checkout\QuoteCheckout;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Http\Requests\PayRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as Answer;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Paying an order at a partner (WP-22): the page and the press of PayPageController and PayController, for the other thing that is sold. */
final class OrderPayController
{
    private const string TYPE = 'service_order';

    public function show(Request $request, string $person, string $order, QuoteCheckout $quote, PaymentPages $pages): Response|RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $offer = $quote->handle(AccountPages::user($request), self::TYPE, $order);
        if ($offer->facts->personId !== $personId) {
            throw new NotFoundHttpException;
        }
        if (! $offer->facts->wanted) {
            return redirect(PayAddress::orderPage($personId, $order), 303);
        }

        return AuthPages::render('patient/payments/pay', $pages->pay(AccountPages::user($request), $offer, BindPerson::basis($request), $order));
    }

    public function store(PayRequest $request, string $person, string $order, Purposes $purposes, StartPayment $start): Answer
    {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $purpose = $purposes->of(self::TYPE);
        if (! $purpose->mayPay($user, $order) || $purpose->facts($order)->personId !== $personId) {
            throw new NotFoundHttpException;
        }
        $started = $start->handle($user, self::TYPE, $order, $request->useWallet(), $request->totalTaka(), $request->instead());
        if ($started->address !== null) {
            return Inertia::location($started->address);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('services.paid')]);

        return redirect(PayAddress::orderPage($personId, $order), 303);
    }
}
