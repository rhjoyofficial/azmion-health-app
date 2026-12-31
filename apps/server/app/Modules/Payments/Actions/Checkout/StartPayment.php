<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Checkout;

use App\Core\Audit\AuditLogger;
use App\Core\Ledger\NegativeBalance;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\CheckoutPurpose;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\DiscountWish;
use App\Modules\Payments\Contracts\GatewayFailed;
use App\Modules\Payments\Contracts\PaymentGateway;
use App\Modules\Payments\Contracts\PaymentOrder;
use App\Modules\Payments\Contracts\PurposeAnswer;
use App\Modules\Payments\Contracts\PurposeFacts;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\PaymentStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Support\BasketDiscounts;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\BuyBasket;
use App\Modules\Payments\Support\DueLine;
use App\Modules\Payments\Support\GatewayDoor;
use App\Modules\Payments\Support\MoneyBeingChecked;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PaymentState;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\PriceLines;
use App\Modules\Payments\Support\Purposes;
use App\Modules\Payments\Support\Purse;
use App\Modules\Payments\Support\Quote;
use App\Modules\Payments\Support\StartedPayment;
use App\Modules\Payments\Support\TranId;
use App\Modules\Payments\Support\WalletBalance;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A tap on "pay" (plan-WP-13 decisions 4 to 9), in three steps, so that no row is locked while the bank is asked:
 *
 *   1. prepare(): one transaction. Everything the page asked before is asked again under the locks; the basket is written, the dues are
 *      marked with it, the wallet part (P1), the coupon and the tokens are put aside and the attempt stands as `initiated`.
 *   2. The call to the bank, outside of any transaction.
 *   3. opened(): the page is stored and the attempt is `pending`; or the bank gave no page, and all is let go again.
 *
 * A new tap never waits for an old attempt: the same page again if nothing changed, else the old attempt is closed here and a new one
 * opened. The bank does not know that; if both are paid, SettlePayment lets one buy and sends the other back.
 *
 * Nothing left for the bank (the wallet pays all): no attempt and no page, what is bought is confirmed in the first transaction.
 */
final class StartPayment
{
    public function __construct(
        private readonly GatewayDoor $door,
        private readonly Purposes $purposes,
        private readonly Baskets $baskets,
        private readonly LetGoOfBasket $letGo,
        private readonly BuyBasket $buy,
        private readonly PriceLines $prices,
        private readonly Discounts $discounts,
        private readonly BasketDiscounts $cuts,
        private readonly WalletBalance $wallet,
        private readonly MoneyBeingChecked $checked,
        private readonly Postings $postings,
        private readonly PaymentState $state,
        private readonly SettingsService $settings,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  int  $shownTaka  what the page said is left to pay by card or bKash; another sum starts nothing
     * @param  DiscountWish  $wish  a code, and how much to pay with tokens
     * @param  bool  $insteadOfAnother  the patient was told that somebody else is paying this now, and pressed "pay instead"
     *
     * @throws PaymentProblem as Discounts::quote(), about the code; payments_not_open, nothing_to_pay, being_checked, too_little_time, price_changed, attempt_replaced, being_paid_by_another,
     *                        due_in_other_payment (409); below_minimum
     *                        (422); no_bank_page (503)
     */
    public function handle(User $payer, string $purposeType, string $purposeId, bool $useWallet, int $shownTaka, bool $insteadOfAnother = false, DiscountWish $wish = new DiscountWish): StartedPayment
    {
        $gateway = $this->door->gateway() ?? throw new PaymentProblem('payments_not_open');
        $purpose = $this->purposes->of($purposeType);

        try {
            $prepared = DB::transaction(fn (): StartedPayment|Payment => $this->prepare($gateway, $purpose, $payer, $purposeId, $useWallet, $shownTaka, $insteadOfAnother, $wish), 3);
        } catch (NegativeBalance) {
            // Another basket took the wallet money between our look and our entry: the sum the page showed is not true any more.
            throw PaymentProblem::priceChanged($this->quote($gateway, $purpose->facts($purposeId), null, $this->openDues($purpose->facts($purposeId)), $payer, $useWallet, $purpose->type(), $wish));
        }

        return $prepared instanceof StartedPayment ? $prepared : $this->openPage($gateway, $payer, $prepared);
    }

    private function prepare(PaymentGateway $gateway, CheckoutPurpose $purpose, User $payer, string $purposeId, bool $useWallet, int $shownTaka, bool $insteadOfAnother, DiscountWish $wish): StartedPayment|Payment
    {
        $purpose->lock($purposeId, $payer);
        $purpose->assertPayable($payer, $purposeId);
        $facts = $purpose->facts($purposeId);
        $this->assertStillPayable($facts, $purpose->type(), $purposeId);

        $baskets = $this->baskets->lockFor($purpose->type(), $purposeId, $this->holdersOfDues($facts));
        $this->discounts->lock($baskets->modelKeys(), $payer->id, $wish);
        [$ofThis, $others] = $baskets->partition(static fn (Checkout $one): bool => $one->purpose_type === $purpose->type() && $one->purpose_id === $purposeId);
        $basket = $this->ownBasket($ofThis->filter(static fn (Checkout $one): bool => in_array($one->status, CheckoutStatus::LIVING, true)), $payer, $insteadOfAnother);
        foreach ($others as $other) {
            $this->letGo->endIfOver($other);
        }
        $dues = $this->openDues($facts, lock: true);
        $this->assertNoDueIsElsewhere($dues, $basket, $others, $payer);
        $attempt = $basket === null ? null : $this->openAttempt($basket);

        // What an old attempt still holds is free again for the new one, so the wallet counts with it.
        $held = $attempt === null ? 0 : $basket->wallet_used_taka;
        $quote = $this->quote($gateway, $facts, $basket, $dues, $payer, $useWallet, $purpose->type(), $wish, $held);
        if ($quote->toPayTaka() !== $shownTaka) {
            throw PaymentProblem::priceChanged($quote);
        }
        if ($basket !== null && $attempt !== null) {
            if ($attempt->page_address_enc !== null && $this->isSame($basket, $quote)) {
                return new StartedPayment($basket->id, $attempt->id, $attempt->page_address_enc);
            }
            $this->state->change($attempt, PaymentStatus::Cancelled);
            $this->letGo->release($basket, $attempt);
        }

        $basket = $this->write($basket, $purpose->type(), $purposeId, $facts, $payer, $quote);

        $this->discounts->putAside($basket->id, $quote->discount);

        return $quote->toPayTaka() === 0
            ? $this->payWithoutBank($basket, $purpose, $payer, $dues->fresh())
            : $this->attempt($basket, $gateway, $quote, $dues->fresh());
    }

    /**
     * Money for it that is still looked at may buy it yet, so a second payment would only come back. SettlePayment puts money on hold under
     * the same lock of the purpose, so none slips in between. And a payment that starts in the last minutes would only bring its money back.
     */
    private function assertStillPayable(PurposeFacts $facts, string $purposeType, string $purposeId): void
    {
        if (! $facts->wanted) {
            throw new PaymentProblem('nothing_to_pay');
        }
        if ($this->checked->untilOf($purposeType, [$purposeId]) !== []) {
            throw new PaymentProblem('being_checked');
        }
        if ($facts->payBy !== null && $this->clock->now()->addMinutes($this->settings->int('payments.min_minutes_left'))->greaterThan($facts->payBy)) {
            throw new PaymentProblem('too_little_time');
        }
    }

    /**
     * The living basket of this login. A basket has one payer, because its wallet part and what comes back of it are theirs. One that
     * another login of the family began ends here quietly while it lies idle; while they may be at the bank page, only on a press that
     * says so.
     *
     * @param  Collection<string, Checkout>  $living
     *
     * @throws PaymentProblem being_paid_by_another (409)
     */
    private function ownBasket(Collection $living, User $payer, bool $insteadOfAnother): ?Checkout
    {
        foreach ($living as $basket) {
            if ($basket->payer_user_id === $payer->id) {
                return $basket;
            }
            if (! $insteadOfAnother && $this->openAttempt($basket) !== null) {
                throw new PaymentProblem('being_paid_by_another');
            }
            $this->letGo->end($basket);
        }

        return null;
    }

    private function openAttempt(Checkout $basket): ?Payment
    {
        return $this->baskets->lockPayments([$basket->id])->first(static fn (Payment $payment): bool => in_array($payment->status, PaymentStatus::ATTEMPT, true));
    }

    /** @return array<int, string> the baskets that ask now for a due that would be paid with this */
    private function holdersOfDues(PurposeFacts $facts): array
    {
        return PatientDue::openWith($facts)->whereNotNull('in_checkout_id')->distinct()->pluck('in_checkout_id')->all();
    }

    /** @return Collection<string, PatientDue> the open dues that are paid with it, by id */
    private function openDues(PurposeFacts $facts, bool $lock = false): Collection
    {
        return PatientDue::openWith($facts)->orderBy('id')->when($lock, static fn ($query) => $query->lockForUpdate())->get()->keyBy('id');
    }

    /**
     * Whoever books next pays the open due with it (CR-08). While another payment of the person has it at the bank, this one waits: to go
     * on without the due would leave it unpaid for ever, and to take it away could hit somebody who is typing the number of their card.
     *
     * @param  Collection<string, PatientDue>  $dues
     * @param  Collection<string, Checkout>  $others  the baskets that held dues, locked; those that were over have let go
     *
     * @throws PaymentProblem due_in_other_payment (409), naming that payment only to somebody who may pay it
     */
    private function assertNoDueIsElsewhere(Collection $dues, ?Checkout $basket, Collection $others, User $payer): void
    {
        $due = $dues->first(static fn (PatientDue $one): bool => $one->in_checkout_id !== null && $one->in_checkout_id !== $basket?->id);
        if ($due === null) {
            return;
        }
        $holder = $others->get((string) $due->in_checkout_id);
        $isTheirs = $holder !== null && $this->purposes->of($holder->purpose_type)->mayPay($payer, $holder->purpose_id);

        throw new PaymentProblem('due_in_other_payment', facts: $isTheirs
            ? ['checkout_id' => $holder->id, 'purpose_type' => $holder->purpose_type, 'purpose_id' => $holder->purpose_id] : []);
    }

    /** @param Collection<string, PatientDue> $dues */
    private function quote(PaymentGateway $gateway, PurposeFacts $facts, ?Checkout $basket, Collection $dues, User $payer, bool $useWallet, string $purposeType, DiscountWish $wish, int $held = 0): Quote
    {
        $model = $basket->money_model ?? $this->settings->enum('payments.money_model');

        return $this->prices->quote($facts, $model, array_values($dues->map(DueLine::of(...))->all()), $useWallet ? $this->wallet->free($payer->id) + $held : 0,
            $gateway->minimumTaka(), $this->cuts->quote($payer->id, $purposeType, $facts, $model, $wish, $basket?->id));
    }

    /** The open attempt asks for exactly this, so its page still serves. */
    private function isSame(Checkout $basket, Quote $quote): bool
    {
        $dues = CheckoutLine::query()->where('checkout_id', $basket->id)->whereNotNull('patient_due_id')->orderBy('patient_due_id')->pluck('patient_due_id')->all();

        return $basket->subtotal_taka === $quote->priceTaka() && $basket->wallet_used_taka === $quote->walletTaka && $basket->total_taka === $quote->toPayTaka()
            && $dues === array_column($quote->dues, 'dueId') && $basket->only(array_keys($quote->discount->columns())) === $quote->discount->columns()
            && $this->discounts->wishOf($basket->id)->code === ($quote->discount->couponTaka > 0 ? $quote->discount->couponCode : null);
    }

    private function write(?Checkout $basket, string $type, string $purposeId, PurposeFacts $facts, User $payer, Quote $quote): Checkout
    {
        $basket ??= new Checkout(['person_id' => $facts->personId, 'payer_user_id' => $payer->id, 'purpose_type' => $type, 'purpose_id' => $purposeId,
            'money_model' => $quote->moneyModel, 'discount_borne_by' => $this->settings->enum('payments.discount_borne_by')]);
        $basket->forceFill([
            'status' => CheckoutStatus::Open->value,
            'subtotal_taka' => $quote->priceTaka(),
            'dues_added_taka' => $quote->duesTaka(),
            ...$quote->discount->columns(),
            'wallet_used_taka' => $quote->walletTaka,
            'total_taka' => $quote->toPayTaka(),
            'expires_at' => $facts->payBy,
        ])->save();

        CheckoutLine::query()->where('checkout_id', $basket->id)->delete();
        foreach ($quote->lines($facts->doctorId) as $line) {
            CheckoutLine::query()->create(['checkout_id' => $basket->id, ...$line]);
        }

        return $basket;
    }

    /** @param Collection<string, PatientDue> $dues */
    private function attempt(Checkout $basket, PaymentGateway $gateway, Quote $quote, Collection $dues): Payment
    {
        $payment = Payment::query()->create([
            'checkout_id' => $basket->id,
            'amount_taka' => $quote->toPayTaka(),
            'currency' => 'BDT',
            'gateway' => $gateway->name(),
            'tran_id' => TranId::next('P'),
            'status' => PaymentStatus::Initiated->value,
            'next_check_at' => $this->clock->now()->addMinutes($this->settings->json('payments.check_plan')['minutes'][0]),
        ]);
        if ($quote->walletTaka > 0) {
            $this->postings->walletHeld($payment->id, $basket->payer_user_id, $quote->walletTaka);
        }
        $dues->each(static fn (PatientDue $due) => $due->forceFill(['in_checkout_id' => $basket->id])->save());
        $basket->forceFill(['status' => CheckoutStatus::AwaitingPayment->value])->save();
        $this->audit->audit('payment.started', $payment, after: ['status' => $payment->status, 'checkout_id' => $basket->id, 'amount_taka' => $payment->amount_taka,
            'wallet_used_taka' => $quote->walletTaka, 'discount_taka' => $quote->discount->total(), 'dues_added_taka' => $quote->duesTaka(), 'gateway' => $payment->gateway]);

        return $payment;
    }

    /** @param Collection<string, PatientDue> $dues */
    private function payWithoutBank(Checkout $basket, CheckoutPurpose $purpose, User $payer, Collection $dues): StartedPayment
    {
        if ($purpose->confirm($basket->purpose_id, $basket->id, $payer) !== PurposeAnswer::Given) {
            throw new PaymentProblem('nothing_to_pay');
        }
        $purse = new Purse($basket->payer_user_id, 0, $basket->wallet_used_taka, Postings::WALLET, walletIsHeld: false);
        // Read again, as after the bank: what was fixed with the payment stands on it now.
        $this->buy->handle($basket, $purpose->facts($basket->purpose_id), $dues, $purse);
        $this->audit->audit('checkout.paid', $basket, after: ['status' => $basket->status, 'wallet_used_taka' => $basket->wallet_used_taka, 'money_paid_taka' => $basket->money_paid_taka]);

        return new StartedPayment($basket->id);
    }

    /** Steps 2 and 3. */
    private function openPage(PaymentGateway $gateway, User $payer, Payment $payment): StartedPayment
    {
        $name = DB::table('persons')->where('user_id', $payer->id)->value('display_name');
        try {
            $page = $gateway->open(new PaymentOrder($payment->id, $payment->tran_id, $payment->amount_taka, is_string($name) ? $name : '', $payer->phone_enc));
        } catch (GatewayFailed $e) {
            $page = null;
        }

        $isOpen = DB::transaction(function () use ($payment, $page): bool {
            $basket = $this->baskets->lock([$payment->checkout_id])->firstOrFail();
            $row = $this->baskets->lockPayments([$basket->id])->get($payment->id);
            if ($row === null || $row->status !== PaymentStatus::Initiated->value) {
                return false;
            }
            if ($page !== null) {
                $this->state->change($row, PaymentStatus::Pending, ['session_key' => $page->sessionKey, 'page_address_enc' => $page->address]);

                return true;
            }
            // The bank may have made a page all the same: the number stays on the list of those we ask about.
            $this->state->change($row, PaymentStatus::Failed);
            $this->letGo->release($basket, $row);

            return true;
        }, 3);

        return match (true) {
            $page === null => throw new PaymentProblem('no_bank_page', 503),
            // A second tap closed this attempt while the bank was asked: that one has the page.
            ! $isOpen => throw new PaymentProblem('attempt_replaced'),
            default => new StartedPayment($payment->checkout_id, $payment->id, $page->address),
        };
    }
}
