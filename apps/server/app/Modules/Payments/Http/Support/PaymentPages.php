<?php

declare(strict_types=1);

namespace App\Modules\Payments\Http\Support;

use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Accounts\Support\PersonBasis;
use App\Modules\Accounts\Support\PersonNames;
use App\Modules\Payments\Actions\Refunds\RetryRefund;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\CheckoutOffer;
use App\Modules\Payments\Support\MoneyBeingChecked;
use App\Modules\Payments\Support\OwnPayment;
use App\Modules\Payments\Support\OwnPayments;
use App\Modules\Payments\Support\PaperLinks;
use App\Modules\Payments\Support\PayAddress;
use App\Modules\Payments\Support\PaymentEnd;
use App\Modules\Payments\Support\Purposes;
use Carbon\CarbonImmutable;

/** The props of the patient's pages of money (types/payment-pages.d.ts, "Patient"). Every sum comes from the server, every address too. */
final class PaymentPages
{
    private const string LIST = '/app/payments';

    public function __construct(private readonly OwnPayments $payments, private readonly Purposes $purposes, private readonly PersonNames $names, private readonly MoneyBeingChecked $checked, private readonly RetryRefund $retry, private readonly PaperLinks $papers, private readonly SettingsService $settings, private readonly Clock $clock) {}

    /**
     * @param  User  $payer  whoever looks
     * @param  PersonBasis|null  $basis  null: whoever pays an own due of before may have no way to the person any more
     * @param  string  $purposeId  the booking, the order at a partner, or the talk for a doctor on duty
     * @param  string|null  $dueId  an open amount that is paid alone
     * @return array<string, mixed> PayPage
     */
    public function pay(User $payer, CheckoutOffer $offer, ?PersonBasis $basis, string $purposeId, ?string $dueId = null, bool $isChat = false): array
    {
        $running = $offer->runs;
        $personId = $offer->facts->personId;
        $isOrder = $offer->facts->sale !== null;
        $payAddress = match (true) {
            $dueId !== null => PayAddress::due($dueId),
            $isOrder => PayAddress::order($personId, $purposeId),
            $isChat => PayAddress::chat($personId, $purposeId),
            default => PayAddress::pay($personId, $purposeId),
        };

        return [
            'barName' => in_array($basis, [PersonBasis::FamilyManager, PersonBasis::Caregiver], true) ? $this->names->ofPerson($personId) : null,
            'payBy' => self::moment($offer->facts->payBy),
            'checkedUntil' => self::moment($offer->checkedUntil),
            'firstGoesBack' => $offer->firstGoesBack,
            'serverNow' => $this->clock->now()->format('Y-m-d\TH:i:s.v\Z'),
            'walletTaka' => $offer->walletTaka,
            'usesWallet' => $offer->usesWallet,
            ...$this->price($payer, $offer, $dueId === null && ! $isOrder ? $payAddress : null),
            'isPaidByAnother' => $offer->isPaidByAnother,
            'running' => $offer->running,
            'runningUrl' => match (true) {
                $running === null => null,
                $offer->attemptId !== null => PayAddress::wait($offer->attemptId),
                default => $this->purposes->payAddress($running),
            },
            'stopUrl' => $running === null ? null : self::address($running->id).'/stop',
            'isPractice' => $offer->isPractice,
            'payUrl' => $offer->isOpen ? $payAddress : null,
            'bookingUrl' => match (true) {
                $dueId !== null => WalletPages::WALLET,
                $isOrder => PayAddress::orderPage($personId, $purposeId),
                $isChat => PayAddress::chatPage($purposeId),
                default => self::booking($personId, $purposeId),
            },
            'isDueAlone' => $dueId !== null,
            'isOrder' => $isOrder,
            'isChat' => $isChat,
        ];
    }

    /**
     * The sums of both ways to pay, and what a code and tokens do to them.
     *
     * @param  string|null  $payAddress  the page this belongs to; null: a due is paid alone, or an order at a partner is paid, and nothing makes that less
     * @return array<string, mixed> PriceAnswer
     */
    public function price(User $payer, CheckoutOffer $offer, ?string $payAddress): array
    {
        $discount = $offer->discount;

        return [
            'withWallet' => $offer->withWallet?->toArray(),
            'withoutWallet' => $offer->withoutWallet->toArray(),
            'discount' => $payAddress === null || ! $payer->can('perks.rewards.use') ? null : [
                'url' => $payAddress.'/quote',
                'takesCodes' => $this->settings->bool('coupons.enabled'),
                'code' => $discount->couponCode,
                'codeTaka' => $discount->couponTaka,
                'usesTokens' => $discount->tokenTaka > 0,
                'mostTokenTaka' => $discount->mostTokenTaka,
                'mostTokens' => $discount->mostTokenTaka * $discount->tokensPerTaka,
                'freeTokens' => $discount->freeTokens,
                'firstEnd' => $discount->firstEnd === null ? null : ['at' => $discount->firstEnd->toIso8601ZuluString(), 'tokens' => $discount->firstEndTokens],
            ],
        ];
    }

    /** @return array<string, mixed> WaitPage */
    public function wait(User $payer, Payment $payment): array
    {
        $basket = $payment->checkout;
        $end = PaymentEnd::of($payment);
        $sees = $this->purposes->of($basket->purpose_type)->mayPay($payer, $basket->purpose_id);

        return [
            'state' => self::state($payment),
            'stateUrl' => self::address($payment->id).'/state',
            'bookingUrl' => $sees ? $this->page($basket) : null,
            'isOrder' => Purposes::isOrder($basket),
            'isChat' => Purposes::isChat($basket),
            'payAgainUrl' => $sees && in_array($end, ['failed', 'over', 'wrong_sum'], true) && $this->mayStart($payment) ? $this->purposes->payAddress($basket) : null,
            'paymentUrl' => self::address($basket->id),
        ];
    }

    /** @return array{status: string, ends: string} PaymentStateAnswer */
    public static function state(Payment $payment): array
    {
        return ['status' => $payment->status, 'ends' => PaymentEnd::of($payment)];
    }

    /** @return array<string, mixed> MyPaymentRow */
    public static function row(OwnPayment $payment): array
    {
        return [
            'id' => $payment->basket->id,
            'state' => $payment->state,
            'totalTaka' => $payment->totalTaka,
            'backTaka' => $payment->backTaka,
            'at' => self::moment($payment->basket->created_at),
            'url' => self::address($payment->basket->id),
        ];
    }

    /** @return array<string, mixed> MyPaymentPage */
    public function show(User $payer, OwnPayment $payment): array
    {
        $basket = $payment->basket;
        $asked = $this->payments->lastRequest($basket->id);
        $isAsked = $asked?->status === 'open';

        return [
            'payment' => self::row($payment),
            'lines' => self::lines($payment),
            'refunds' => $this->refunds($payer, $payment),
            'papers' => $this->papers->forPayer($basket->id),
            'isPaperBeingMade' => $this->papers->isBeingMade($basket->id),
            'bookingUrl' => $this->purposes->of($basket->purpose_type)->mayPay($payer, $basket->purpose_id) ? $this->page($basket) : null,
            'isOrder' => Purposes::isOrder($basket),
            'isChat' => Purposes::isChat($basket),
            'askRefundUrl' => $payment->mayAsk() && ! $isAsked ? self::address($basket->id).'/refund-request' : null,
            'isRefundAsked' => $isAsked,
            'refundAnswer' => $asked?->answer,
            'listUrl' => self::LIST,
        ];
    }

    /** @return list<array{kind: string, taka: int}> */
    public static function lines(OwnPayment $payment): array
    {
        $lines = [];
        foreach ($payment->basket->lines()->orderBy('id')->get() as $line) {
            $lines[] = ['kind' => $line->kind, 'taka' => $line->amount_taka];
        }

        return $lines;
    }

    /** @return list<array<string, mixed>> RefundTrack */
    public function refunds(User $payer, OwnPayment $payment): array
    {
        $netted = $this->payments->netted($payment->refunds, $payment->basket->payer_user_id);

        $tracks = [];
        foreach ($payment->refunds as $one) {
            $tracks[] = [
                'id' => $one->id,
                'status' => $one->status,
                'reason' => $one->reason_code,
                'backTaka' => $one->amount_taka,
                'walletTaka' => $one->wallet_taka,
                'nettedTaka' => $netted[$one->id] ?? 0,
                'decidedAt' => self::moment($one->created_at),
                'doneAt' => $one->status === 'succeeded' ? self::moment($one->completed_at) : null,
                ...$this->intoWallet($payer, $one),
            ];
        }

        return $tracks;
    }

    /**
     * The way into the wallet instead, and when that ends by itself. A moment that is over is not named: a worker is about to take it.
     *
     * @return array{leavesAt: ?string, toWalletUrl: ?string}
     */
    private function intoWallet(User $payer, Refund $refund): array
    {
        if (! $this->retry->mayTakeWallet($payer, $refund)) {
            return ['leavesAt' => null, 'toWalletUrl' => null];
        }
        $leavesAt = $this->retry->sentAt($refund);

        return [
            'leavesAt' => $leavesAt?->greaterThan($this->clock->now()) ? self::moment($leavesAt) : null,
            'toWalletUrl' => "/app/refunds/{$refund->id}/to-wallet",
        ];
    }

    /** May a payment begin: is there still time, and no other money for it being looked at (StartPayment asks the same under its locks)? */
    private function mayStart(Payment $payment): bool
    {
        $basket = $payment->checkout;
        $facts = $this->purposes->of($basket->purpose_type)->facts($basket->purpose_id);

        return $facts->wanted && $this->checked->untilOf($basket->purpose_type, [$basket->purpose_id]) === []
            && ($facts->payBy === null || $this->clock->now()->addMinutes($this->settings->int('payments.min_minutes_left'))->lessThanOrEqualTo($facts->payBy));
    }

    /** The page of what was paid for; null: it has none. */
    private function page(Checkout $basket): ?string
    {
        if (Purposes::isOrder($basket)) {
            return PayAddress::orderPage($basket->person_id, $basket->purpose_id);
        }
        if (Purposes::isChat($basket)) {
            return PayAddress::chatPage($basket->purpose_id);
        }
        $bookingId = $this->purposes->bookingOf($basket);

        return $bookingId === null ? null : self::booking($basket->person_id, $bookingId);
    }

    private static function address(string $id): string
    {
        return self::LIST.'/'.$id;
    }

    private static function booking(string $personId, string $bookingId): string
    {
        return "/app/people/{$personId}/bookings/{$bookingId}";
    }

    private static function moment(?CarbonImmutable $at): ?string
    {
        return $at?->utc()->format('Y-m-d\TH:i:s\Z');
    }
}
