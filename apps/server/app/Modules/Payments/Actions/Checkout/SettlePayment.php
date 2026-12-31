<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Ledger\NegativeBalance;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Contracts\BankState;
use App\Modules\Payments\Contracts\BankTry;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\HoldReason;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Enums\UnusedReason;
use App\Modules\Payments\Events\MoneyNeedsYou;
use App\Modules\Payments\Gateway\GatewayBinding;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\BasketDiscounts;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\BuyBasket;
use App\Modules\Payments\Support\PaymentState;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\Purposes;
use App\Modules\Payments\Support\Purse;
use App\Modules\Payments\Support\TranId;
use App\Modules\Payments\Support\WalletBalance;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use LogicException;

/**
 * Decides what becomes of a payment (plan-WP-13 decision 13): lines S1 to S9, the first that fits counts. The bank's own answer comes in,
 * asked by us; a notice or a browser never gets here.
 *
 * One transaction per try, under the locks of the plan: the purpose (rows 1 to 7), every basket of it, their dues, their payments. In
 * S5 to S9 the money is recorded in every case: no way out of here forgets a payment that the bank confirmed.
 *
 * It is called with the same news once or ten times, from the notice, the waiting page and the night.
 */
final class SettlePayment
{
    public function __construct(
        private readonly Purposes $purposes,
        private readonly Baskets $baskets,
        private readonly LetGoOfBasket $letGo,
        private readonly BuyBasket $buy,
        private readonly OpenRefund $refund,
        private readonly WalletBalance $wallet,
        private readonly Discounts $discounts,
        private readonly BasketDiscounts $cuts,
        private readonly Postings $postings,
        private readonly GatewayBinding $gateways,
        private readonly SettingsService $settings,
        private readonly PaymentState $state,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  list<BankTry>  $tries  every try the bank knows under this number; an empty list: it does not know the number
     */
    public function handle(string $paymentId, array $tries): void
    {
        $valid = array_values(array_filter($tries, static fn (BankTry $try): bool => $try->state === BankState::Valid));
        // One valid try counts, whatever happened to the others. Without one, the last word of the bank does.
        foreach ($valid === [] ? [$tries === [] ? BankTry::unknown() : $tries[array_key_last($tries)]] : $valid as $try) {
            $this->underLocks($paymentId, fn (Payment $payment, Collection $baskets) => $try->state === BankState::Valid
                ? $this->money($payment, $baskets, $try) : $this->noMoney($payment, $baskets, $try));
        }
    }

    /**
     * A held payment is released: as if the bank had never called it risky (S5 to S9, with `2210` in the place of the clearing account).
     * Who may do it, and whether a second person is needed, is asked by the caller (DecideHeldPayment).
     */
    public function release(string $paymentId): void
    {
        $this->underLocks($paymentId, function (Payment $payment, Collection $baskets): void {
            if ($payment->status === PaymentStatus::OnHold->value && $payment->hold_reason === HoldReason::Risk->value) {
                $this->accept($payment, $baskets, Postings::OWED_BACK);
            }
        });
    }

    /**
     * A held payment is refused, by a person or by the clock: its money goes back. Of another amount or currency only the whole taka go
     * back this way; the rest is given back in the bank's panel, and a payment of which no whole taka is left is closed.
     */
    public function refuse(string $paymentId): void
    {
        $this->underLocks($paymentId, function (Payment $payment, Collection $baskets): void {
            if ($payment->status !== PaymentStatus::OnHold->value) {
                return;
            }
            if ($payment->hold_reason !== HoldReason::Risk->value) {
                $whole = $payment->hold_reason === HoldReason::Currency->value ? 0 : intdiv($payment->confirmed_paisa ?? 0, 100);
                if ($whole === 0) {
                    $this->state->change($payment, PaymentStatus::Closed);

                    return;
                }
                $payment->amount_taka = $whole;
            }
            $this->sendBack($payment, $baskets, UnusedReason::HeldRefused);
        });
    }

    /** @param Closure(Payment, Collection<string, Checkout>): mixed $decide */
    private function underLocks(string $paymentId, Closure $decide): void
    {
        $tries = 0;
        do {
            try {
                DB::transaction(function () use ($paymentId, $decide): void {
                    $seen = Checkout::query()->whereHas('payments', static fn ($query) => $query->whereKey($paymentId))->firstOrFail(['id', 'purpose_type', 'purpose_id']);
                    $this->purposes->of($seen->purpose_type)->lock($seen->purpose_id);
                    $baskets = $this->baskets->lockFor($seen->purpose_type, $seen->purpose_id);
                    $this->discounts->lock($baskets->modelKeys());
                    $this->baskets->lockDuesIn($baskets->modelKeys());
                    $payment = $this->baskets->lockPayments($baskets->modelKeys())->get($paymentId) ?? throw new LogicException('the payment left its basket');
                    $decide($payment, $baskets);
                }, 3);

                return;
            } catch (NegativeBalance $e) {
                // The wallet part was free when S6 looked and gone at the entry. The second look sees that.
                if (++$tries >= 3) {
                    throw $e;
                }
            }
        } while (true);
    }

    /**
     * S1 and S2: nothing was paid. Only an attempt that still runs ends by it.
     *
     * @param  Collection<string, Checkout>  $baskets
     */
    private function noMoney(Payment $payment, Collection $baskets, BankTry $try): void
    {
        if (! in_array($payment->status, PaymentStatus::ATTEMPT, true)) {
            return;
        }
        $basket = $this->basketOf($payment, $baskets);
        $now = $this->clock->now();
        $end = match ($try->state) {
            BankState::Failed => PaymentStatus::Failed,
            BankState::Cancelled => PaymentStatus::Cancelled,
            BankState::Expired => PaymentStatus::Expired,
            // The page stands open; the patient may still pay there until the kept time is over.
            BankState::Unattempted => $basket->expires_at->lessThanOrEqualTo($now) ? PaymentStatus::Expired : null,
            BankState::Unknown => $payment->created_at->addMinutes($this->settings->int('payments.unknown_after_minutes'))->lessThanOrEqualTo($now) ? PaymentStatus::Expired : null,
            BankState::Valid => throw new LogicException('a valid try is money'),
        };
        if ($end !== null) {
            $this->state->change($payment, $end);
            $this->letGo->release($basket, $payment);
        }
    }

    /**
     * The bank has money.
     *
     * @param  Collection<string, Checkout>  $baskets
     */
    private function money(Payment $payment, Collection $baskets, BankTry $try): void
    {
        $number = $try->bankTranId ?? throw new LogicException('a valid try has a number of the bank');
        if (Payment::query()->where('gateway', $payment->gateway)->where('gateway_bank_tran_id', $number)->exists()) {
            return; // S1: this money has its row, and its answer.
        }
        // Money that came before stands on this row already, so this is a second payment under one number of ours.
        $isSecond = $payment->gateway_bank_tran_id !== null || in_array($payment->status, PaymentStatus::HAS_MONEY, true);
        if ($isSecond) {
            $payment = $this->rowOfItsOwn($payment, $try);
        }
        // Of another currency no taka was confirmed; what it was stands in the diary and in the panel of the bank.
        $confirmed = $try->currency === 'BDT' ? $try->paisa : 0;
        $facts = ['gateway_bank_tran_id' => $number, 'gateway_val_id' => $try->valId, 'confirmed_paisa' => $confirmed, 'card_brand' => $try->cardBrand,
            'validated_at' => $this->clock->now(), 'gateway_fee_taka' => $try->feePaisa === null ? null : intdiv($try->feePaisa + 50, 100)];

        // S3: another amount or currency. Paid is what the bank confirmed, to the paisa.
        $asWeAsked = $try->currency === 'BDT' && $try->paisa === $payment->amount_taka * 100;
        if (! $asWeAsked) {
            $this->hold($payment, $baskets, $try->currency === 'BDT' ? HoldReason::Amount : HoldReason::Currency, $facts);
            MoneyDifference::query()->create(['kind' => DifferenceKind::Amount->value, 'payment_id' => $payment->id, 'expected_paisa' => $payment->amount_taka * 100,
                'found_paisa' => $confirmed, 'found_at' => $this->clock->now(), 'last_seen_at' => $this->clock->now()]);

            return;
        }
        $payment->forceFill($facts);
        if ($isSecond) {
            $this->sendBack($payment, $baskets, UnusedReason::PaidTwice);

            return;
        }
        // S4: the bank would like a person to look at it. The money is with it, so we owe it until somebody decides.
        if ($try->isRisky) {
            $entryId = $this->postings->moneyUnused($payment->id, $this->clearing($payment), $payment->amount_taka);
            $this->hold($payment, $baskets, HoldReason::Risk, [...$facts, 'journal_entry_id' => $entryId]);

            return;
        }
        $this->accept($payment, $baskets, $this->clearing($payment));
    }

    /**
     * S5 to S9.
     *
     * @param  Collection<string, Checkout>  $baskets
     * @param  string  $cashAccount  where the money stands: the clearing account, or `2210` for a held payment that is released
     */
    private function accept(Payment $payment, Collection $baskets, string $cashAccount): void
    {
        $basket = $this->basketOf($payment, $baskets);
        if (in_array($basket->status, CheckoutStatus::BOUGHT, true)) {
            $this->sendBack($payment, $baskets, UnusedReason::PaidTwice);

            return;
        }
        // Before the purpose is asked: nothing may be confirmed by a basket that cannot be closed.
        $dues = $this->duesOf($basket);
        if ($dues === null || $basket->total_taka !== $payment->amount_taka || ! $this->walletPartIsThere($basket) || ! $this->discountsAreThere($basket)) {
            $this->sendBack($payment, $baskets, UnusedReason::BasketChanged);

            return;
        }
        $purpose = $this->purposes->of($basket->purpose_type);
        match ($purpose->confirm($basket->purpose_id, $basket->id)) {
            PurposeAnswer::Given => $this->bought($payment, $baskets, $dues, $cashAccount),
            // What was to be bought now carries the debt, and the money goes back from there (SettleBookingDebts).
            PurposeAnswer::TooLateOwed => $this->unused($payment, $baskets, UnusedReason::TooLate),
            PurposeAnswer::CancelledOwed => $this->unused($payment, $baskets, UnusedReason::CancelledBefore),
            PurposeAnswer::TooLate => $this->sendBack($payment, $baskets, UnusedReason::TooLate),
            PurposeAnswer::Already => $this->sendBack($payment, $baskets, UnusedReason::PaidTwice),
        };
    }

    /**
     * S7. Whatever else runs for the same thing is closed here; if its money comes too, it goes back (S5, S9).
     *
     * @param  Collection<string, Checkout>  $baskets
     * @param  Collection<string, PatientDue>  $dues
     */
    private function bought(Payment $payment, Collection $baskets, Collection $dues, string $cashAccount): void
    {
        $basket = $this->basketOf($payment, $baskets);
        // Put aside by this attempt or by a newer one of the same basket: either way it is the wallet part of this basket.
        $isHeld = $basket->status === CheckoutStatus::AwaitingPayment->value;
        foreach ($baskets as $other) {
            if ($other->id !== $basket->id && in_array($other->status, CheckoutStatus::LIVING, true)) {
                $this->letGo->end($other);
            }
        }
        Payment::query()->where('checkout_id', $basket->id)->whereKeyNot($payment->id)->whereIn('status', PaymentStatus::ATTEMPT)->get()
            ->each(fn (Payment $other) => $this->state->change($other, PaymentStatus::Cancelled));

        $this->state->change($payment, PaymentStatus::Paid, ['paid_at' => $this->clock->now(), 'next_check_at' => null]);
        $purse = new Purse($basket->payer_user_id, $payment->amount_taka, $basket->wallet_used_taka, $cashAccount, $isHeld);
        $entryId = $this->buy->handle($basket, $this->purposes->of($basket->purpose_type)->facts($basket->purpose_id), $dues, $purse);
        $payment->forceFill(['journal_entry_id' => $entryId])->save();
    }

    /**
     * S5, S6, S9 and a refused held payment: unused, and its refund row in the same transaction.
     *
     * @param  Collection<string, Checkout>  $baskets
     */
    private function sendBack(Payment $payment, Collection $baskets, UnusedReason $reason): void
    {
        $this->unused($payment, $baskets, $reason);
        $this->refund->ofUnused($payment, $reason->refundReason(), $payment->id);
    }

    /**
     * Paid, and it buys nothing (P5).
     *
     * @param  Collection<string, Checkout>  $baskets
     */
    private function unused(Payment $payment, Collection $baskets, UnusedReason $reason): void
    {
        $wasAttempt = in_array($payment->status, PaymentStatus::ATTEMPT, true);
        // A payment held for its risk was booked as owed when it was held.
        $isBooked = $payment->status === PaymentStatus::OnHold->value && $payment->hold_reason === HoldReason::Risk->value;
        $entryId = $isBooked ? $payment->journal_entry_id : $this->postings->moneyUnused($payment->id, $this->clearing($payment), $payment->amount_taka);
        $this->state->change($payment, PaymentStatus::Paid, ['late_after_hold' => true, 'unused_reason' => $reason->value,
            'unused_entry_id' => $entryId, 'paid_at' => $this->clock->now(), 'next_check_at' => null]);
        if ($wasAttempt) {
            $this->letGo->release($this->basketOf($payment, $baskets), $payment);
        }
    }

    /**
     * @param  Collection<string, Checkout>  $baskets
     * @param  array<string, mixed>  $facts
     */
    private function hold(Payment $payment, Collection $baskets, HoldReason $why, array $facts): void
    {
        $wasAttempt = in_array($payment->status, PaymentStatus::ATTEMPT, true);
        $this->state->change($payment, PaymentStatus::OnHold, [...$facts, 'hold_reason' => $why->value, 'next_check_at' => null]);
        if ($wasAttempt) {
            $this->letGo->release($this->basketOf($payment, $baskets), $payment);
        }
        $paymentId = $payment->id;
        DB::afterCommit(static fn () => MoneyNeedsYou::dispatch($paymentId));
    }

    /** A second payment under one number of ours: the amount is that of the bank, if it is one in whole taka. */
    private function rowOfItsOwn(Payment $first, BankTry $try): Payment
    {
        $isWhole = $try->currency === 'BDT' && $try->paisa >= 100 && $try->paisa % 100 === 0;

        return new Payment(['id' => (string) Str::uuid7(), 'checkout_id' => $first->checkout_id, 'amount_taka' => $isWhole ? intdiv($try->paisa, 100) : $first->amount_taka, 'currency' => 'BDT',
            'gateway' => $first->gateway, 'tran_id' => TranId::next('P'), 'status' => PaymentStatus::Failed->value]);
    }

    /**
     * The dues this basket asks for, if each can still be paid by it and by exactly the sum it asks. Null: one was settled elsewhere, lies
     * in another basket, or owes another sum by now.
     *
     * @return Collection<string, PatientDue>|null
     */
    private function duesOf(Checkout $basket): ?Collection
    {
        $lines = DB::table('checkout_lines')->where('checkout_id', $basket->id)->whereNotNull('patient_due_id')->pluck('amount_taka', 'patient_due_id')->all();
        $dues = PatientDue::query()->whereKey(array_keys($lines))->orderBy('id')->get()->keyBy('id');
        foreach ($lines as $dueId => $taka) {
            $due = $dues->get($dueId);
            if ($due === null || $due->status !== 'open' || $due->owed_taka !== $taka || ! in_array($due->in_checkout_id, [null, $basket->id], true)) {
                return null;
            }
        }

        return $dues;
    }

    /** Still put aside, or let go and still in the wallet. */
    private function walletPartIsThere(Checkout $basket): bool
    {
        return $basket->status === CheckoutStatus::AwaitingPayment->value || $this->wallet->free($basket->payer_user_id) >= $basket->wallet_used_taka;
    }

    /** Late money takes the coupon and the tokens again under the rules of today, or nothing and all of it goes back (plan-WP-14 decision 2). */
    private function discountsAreThere(Checkout $basket): bool
    {
        return $basket->status === CheckoutStatus::AwaitingPayment->value || $this->cuts->areThere($basket, $this->purposes->of($basket->purpose_type)->facts($basket->purpose_id));
    }

    /** @param Collection<string, Checkout> $baskets */
    private function basketOf(Payment $payment, Collection $baskets): Checkout
    {
        return $baskets->get($payment->checkout_id) ?? throw new LogicException('the payment left its basket');
    }

    private function clearing(Payment $payment): string
    {
        return $this->gateways->for($payment->gateway)->clearingAccount();
    }
}
