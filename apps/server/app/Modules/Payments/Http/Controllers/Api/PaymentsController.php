<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Controllers\Api;

use App\Core\Http\ListQuery;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Accounts\Support\AccountPages;
use App\Modules\Payments\Actions\Checkout\QuoteCheckout;
use App\Modules\Payments\Actions\Checkout\WatchPayment;
use App\Modules\Payments\Http\Requests\PriceRequest;
use App\Modules\Payments\Http\Support\PaymentPages;
use App\Modules\Payments\Support\CheckoutOffer;
use App\Modules\Payments\Support\OwnPayment;
use App\Modules\Payments\Support\OwnPayments;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\Purposes;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/** The patient's pages of money for the app: the same facts from the same classes, without the addresses of the website. */
final class PaymentsController
{
    private const array PRIVATE = ['Cache-Control' => 'no-store, private'];

    /** @throws PaymentProblem nothing_to_pay (409): paid, given up or run out */
    public function quote(Request $request, string $booking, QuoteCheckout $quote, Purposes $purposes): JsonResponse
    {
        return self::offer($quote->handle(AccountPages::user($request), 'booking', $booking), $purposes);
    }

    /**
     * The same with a code and tokens. It writes nothing.
     *
     * @throws PaymentProblem nothing_to_pay, and what Discounts::quote() says about the code
     */
    public function price(PriceRequest $request, string $booking, QuoteCheckout $quote, Purposes $purposes): JsonResponse
    {
        return self::offer($quote->handle(AccountPages::user($request), 'booking', $booking, $request->wish()), $purposes);
    }

    /** @throws PaymentProblem nothing_to_pay (409) */
    public static function offer(CheckoutOffer $offer, Purposes $purposes): JsonResponse
    {
        if (! $offer->facts->wanted) {
            throw new PaymentProblem('nothing_to_pay');
        }

        return self::data([
            'pay_by' => $offer->facts->payBy?->utc()->format('Y-m-d\TH:i:s\Z'),
            'checked_until' => $offer->checkedUntil?->utc()->format('Y-m-d\TH:i:s\Z'),
            'first_goes_back' => $offer->firstGoesBack,
            'is_open' => $offer->isOpen,
            'wallet_taka' => $offer->walletTaka,
            'uses_wallet' => $offer->usesWallet,
            'with_wallet' => $offer->withWallet?->toArray(),
            'without_wallet' => $offer->withoutWallet->toArray(),
            'coupon' => $offer->discount->couponCode,
            'coupon_taka' => $offer->discount->couponTaka,
            'uses_tokens' => $offer->discount->tokenTaka > 0,
            'most_token_taka' => $offer->discount->mostTokenTaka,
            'free_tokens' => $offer->discount->freeTokens,
            'first_end' => $offer->discount->firstEnd === null ? null : ['last_day' => DhakaTime::date($offer->discount->firstEnd), 'tokens' => $offer->discount->firstEndTokens],
            'is_paid_by_another' => $offer->isPaidByAnother,
            'running' => $offer->running,
            // Named only to somebody who may see that payment.
            'running_checkout_id' => $offer->runs?->id,
            'running_payment_id' => $offer->attemptId,
            'running_booking_id' => $offer->runs === null ? null : $purposes->bookingOf($offer->runs),
        ]);
    }

    public function state(Request $request, string $payment, WatchPayment $watch): JsonResponse
    {
        $seen = $watch->handle(AccountPages::user($request), $payment);

        return self::data([...PaymentPages::state($seen), 'checkout_id' => $seen->checkout_id]);
    }

    public function index(Request $request, OwnPayments $payments): JsonResponse
    {
        return new JsonResponse($payments->page(AccountPages::user($request), ListQuery::from($request))->through(self::row(...))->toArray(), headers: self::PRIVATE);
    }

    public function show(Request $request, string $checkout, OwnPayments $payments, PaymentPages $pages): JsonResponse
    {
        return self::whole(AccountPages::user($request), $checkout, $payments, $pages);
    }

    /** One payment with its lines and its refunds. */
    public static function whole(User $payer, string $checkout, OwnPayments $payments, PaymentPages $pages): JsonResponse
    {
        $payment = $payments->open($payer, $checkout);
        $page = $pages->show($payer, $payment);

        return self::data([
            ...self::row($payment),
            'booking_id' => $page['bookingUrl'] === null || $page['isOrder'] ? null : Str::afterLast($page['bookingUrl'], '/'),
            'order_id' => $page['bookingUrl'] === null || ! $page['isOrder'] ? null : Str::afterLast($page['bookingUrl'], '/'),
            'lines' => $page['lines'],
            'refunds' => array_map(static fn (array $one): array => self::snake([...array_diff_key($one, ['toWalletUrl' => true]), 'mayTakeWallet' => $one['toWalletUrl'] !== null]), $page['refunds']),
            'may_ask_refund' => $page['askRefundUrl'] !== null,
            'is_refund_asked' => $page['isRefundAsked'],
            'refund_answer' => $page['refundAnswer'],
        ]);
    }

    /** @return array<string, mixed> */
    private static function row(OwnPayment $payment): array
    {
        return self::snake(array_diff_key(PaymentPages::row($payment), ['url' => true]));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function snake(array $values): array
    {
        return array_combine(array_map(Str::snake(...), array_keys($values)), $values);
    }

    /** @param array<string, mixed> $data */
    private static function data(array $data): JsonResponse
    {
        return new JsonResponse(['data' => $data], headers: self::PRIVATE);
    }
}
