<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Patient;

use App\Modules\Accounts\Http\Middleware\BindPerson;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Foundation\Http\AuthPages;
use App\Modules\Payments\Actions\Checkout\QuoteCheckout;
use App\Modules\Payments\Http\Requests\PriceRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Support\PayAddress;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** What it costs and how to pay, before the bank page (plan-WP-13 decisions 4 to 9). */
final class PayPageController
{
    /** The same sums with a code and tokens. It writes nothing. */
    public function price(PriceRequest $request, string $person, string $booking, QuoteCheckout $quote, PaymentPages $pages): JsonResponse
    {
        $offer = $quote->handle(AccountPages::user($request), 'booking', $booking, $request->wish());
        if ($offer->facts->personId !== BindPerson::person($request)->id) {
            throw new NotFoundHttpException;
        }

        return new JsonResponse($pages->price(AccountPages::user($request), $offer, PayAddress::pay($offer->facts->personId, $booking)), headers: ['Cache-Control' => 'no-store, private']);
    }

    public function show(Request $request, string $person, string $booking, QuoteCheckout $quote, PaymentPages $pages): Response|RedirectResponse
    {
        $payFor = BindPerson::person($request);
        $offer = $quote->handle(AccountPages::user($request), 'booking', $booking);
        if ($offer->facts->personId !== $payFor->id) {
            throw new NotFoundHttpException;
        }
        // Paid, given up or run out, also behind the button "back": the booking says how it stands.
        if (! $offer->facts->wanted) {
            return redirect()->route('app.people.bookings.show', ['person' => $payFor->id, 'booking' => $booking], 303);
        }

        return AuthPages::render('patient/payments/pay', $pages->pay(AccountPages::user($request), $offer, BindPerson::basis($request), $booking));
    }
}
