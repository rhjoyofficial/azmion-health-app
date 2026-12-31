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
use App\Modules\Payments\Http\Requests\PriceRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\Response as Answer;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Paying a talk that goes to a doctor on duty (RT-47, plan-WP-21 point 17): the page, the sums and the press of PayPageController and PayController. */
final class ChatPayController
{
    private const string TYPE = 'doctor_chat';

    public function show(Request $request, string $person, string $chat, QuoteCheckout $quote, PaymentPages $pages): Response|RedirectResponse
    {
        $personId = BindPerson::person($request)->id;
        $offer = $quote->handle(AccountPages::user($request), self::TYPE, $chat);
        if ($offer->facts->personId !== $personId) {
            throw new NotFoundHttpException;
        }
        if (! $offer->facts->wanted) {
            return redirect(PayAddress::chatPage($chat), 303);
        }

        return AuthPages::render('patient/payments/pay', $pages->pay(AccountPages::user($request), $offer, BindPerson::basis($request), $chat, isChat: true));
    }

    /** The same sums with a code and tokens. It writes nothing. */
    public function price(PriceRequest $request, string $person, string $chat, QuoteCheckout $quote, PaymentPages $pages): JsonResponse
    {
        $offer = $quote->handle(AccountPages::user($request), self::TYPE, $chat, $request->wish());
        if ($offer->facts->personId !== BindPerson::person($request)->id) {
            throw new NotFoundHttpException;
        }

        return new JsonResponse($pages->price(AccountPages::user($request), $offer, PayAddress::chat($offer->facts->personId, $chat)), headers: ['Cache-Control' => 'no-store, private']);
    }

    public function store(PayRequest $request, string $person, string $chat, Purposes $purposes, StartPayment $start): Answer
    {
        $user = AccountPages::user($request);
        $personId = BindPerson::person($request)->id;
        $purpose = $purposes->of(self::TYPE);
        if (! $purpose->mayPay($user, $chat) || $purpose->facts($chat)->personId !== $personId) {
            throw new NotFoundHttpException;
        }
        $started = $start->handle($user, self::TYPE, $chat, $request->useWallet(), $request->totalTaka(), $request->instead(), $request->wish());
        if ($started->address !== null) {
            return Inertia::location($started->address);
        }
        Inertia::flash('toast', ['type' => 'success', 'message' => Words::get('helper_page.paid')]);

        return redirect(PayAddress::chatPage($chat), 303);
    }
}
