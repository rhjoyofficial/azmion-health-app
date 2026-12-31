<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Actions\Checkout\LetGoOfBasket;
use App\Modules\Payments\Actions\Checkout\StartPayment;
use App\Modules\Payments\Actions\Refunds\OpenRefund;
use App\Modules\Payments\Contracts\PassDeal;
use App\Modules\Payments\Contracts\PassDeals;
use App\Modules\Payments\Contracts\PassMoney;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\CheckoutLine;
use App\Modules\Payments\Models\PatientDue;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use LogicException;

/** The money side of a pass (plan-WP-13 decision 32). Locks: 9, 10, 11, 12, 13, 15, inside the transaction of the caller, which holds 1 to 7. */
final class PassMoneyDesk implements PassMoney
{
    public function __construct(
        private readonly PassDeals $passes,
        private readonly PassBooks $books,
        private readonly StartPayment $start,
        private readonly BuyBasket $buy,
        private readonly OpenRefund $refund,
        private readonly ConsultMoneyReader $reader,
        private readonly Baskets $baskets,
        private readonly LetGoOfBasket $letGo,
        private readonly WalletBalance $wallet,
        private readonly MoneyBeingChecked $checked,
        private readonly SettingsService $settings,
        private readonly MoneyNotices $notices,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    public function offer(string $interventionId, User $payer): array
    {
        $pass = $this->pass($interventionId);
        $more = max(0, $pass->differenceTaka());
        $wallet = min($more, $this->wallet->free($payer->id));

        return ['old_taka' => $pass->oldTaka, 'new_taka' => $pass->newTaka, 'difference_taka' => $pass->differenceTaka(), 'wallet_taka' => $wallet, 'due_taka' => $more - $wallet,
            'due_allowed' => $this->mayOwe($pass->personId, $more - $wallet), 'why_not' => PassBooks::whyNot($pass),
            'checked_until' => $this->checked->untilOf(FeeDifferencePurpose::TYPE, [$pass->id])[$pass->id] ?? null];
    }

    public function pay(string $interventionId, User $payer, bool $useWallet, int $shownTaka, bool $insteadOfAnother = false): StartedPayment
    {
        return $this->start->handle($payer, FeeDifferencePurpose::TYPE, $interventionId, $useWallet, $shownTaka, $insteadOfAnother);
    }

    public function settle(string $interventionId, User $payer): void
    {
        $pass = $this->pass($interventionId);
        $more = $pass->differenceTaka();
        if ($more <= 0) {
            throw new InvalidArgumentException("pass {$pass->id} is not dearer: credit() is for it");
        }
        $this->reader->hold($pass->bookingId, FeeDifferencePurpose::TYPE, $pass->id);
        $money = $this->books->read($pass);
        // They may have been at the bank for it a moment ago. What the wallet had put aside for that is free again for this.
        $this->endBaskets($pass->id);
        $wallet = min($more, $this->wallet->free($payer->id));
        $owed = $more - $wallet;
        if (! $this->mayOwe($pass->personId, $owed)) {
            throw new PaymentProblem('due_not_allowed');
        }

        $basket = $wallet === 0 ? null : $this->walletBasket($pass, $payer, $wallet, $money->passThrough);
        $entryId = $this->books->move($pass, $money, $owed === 0 ? [] : [$payer->id => $owed], new Purse($payer->id, 0, $wallet, Postings::WALLET, walletIsHeld: false));
        if ($basket !== null) {
            $this->buy->close($basket, $wallet);
        }
        $due = $owed === 0 ? null : PatientDue::query()->create(['person_id' => $pass->personId, 'payer_user_id' => $payer->id, 'booking_id' => $pass->bookingId,
            'booking_intervention_id' => $pass->id, 'amount_taka' => $owed, 'status' => 'open', 'raised_entry_id' => $entryId]);
        if ($due !== null) {
            $this->audit->audit('due.raised', $due, after: ['amount_taka' => $owed, 'booking_id' => $pass->bookingId, 'status' => 'open']);
            [$userId, $id] = [$payer->id, $due->id];
            DB::afterCommit(fn () => $this->notices->wallet($userId, MoneyNotices::DUE_ADDED, $id, 'patient_due'));
        }
        $this->passes->settled($pass->id, match (true) {
            $due === null => 'wallet',
            $basket === null => 'due',
            default => 'wallet_and_due',
        }, checkoutId: $basket?->id, dueId: $due?->id);
    }

    public function credit(string $interventionId): void
    {
        $pass = $this->pass($interventionId);
        if ($pass->differenceTaka() > 0) {
            throw new InvalidArgumentException("pass {$pass->id} is dearer: settle() is for it");
        }
        $money = $this->books->read($pass);
        // Money goes back first; a discount only when it alone is more than the new price.
        $off = $this->books->discountsOff($pass, $money);
        $back = max(0, $money->paidNetTaka() + $money->owedTaka() - ($this->books->newPriceTaka($pass, $money) - $money->discounts->total() + $off->total()));
        if ($back === 0 && $off->total() === 0) {
            $this->books->move($pass, $money);

            return;
        }
        if ($money->dues->contains(static fn (PatientDue $due): bool => $due->in_checkout_id !== null)) {
            throw new PaymentProblem('due_in_basket');
        }
        $rows = $this->refund->forConsult(new ConsultRefund(
            bookingId: $pass->bookingId, sourceType: 'booking_intervention', sourceId: $pass->id, reason: 'fee_difference', causeRef: $pass->id, backTaka: $back,
            // It does not touch the base of the refunds to come (decision 20).
            ownBaseTaka: 0, baseTaka: 0, weAlone: true, bp: HandRefundDesk::shareOf($back, $money->patientPriceTaka()), toCard: false,
            snapshot: ['old_taka' => $pass->oldTaka, 'new_taka' => $pass->newTaka],
            discounts: $off,
        ), $money, book: fn (MoneyBack $parts): ?string => $this->books->move($pass, $money, back: $parts));
        if ($rows !== []) {
            // One row per basket. The pass names the first; all of them carry it as their cause.
            $this->passes->settled($pass->id, 'wallet_credit', refundId: $rows[0]->id);
        }
    }

    public function lapse(string $interventionId): void
    {
        $this->endBaskets($interventionId);
    }

    /** `dues.allowed`, and with this one the open dues of the person stay within `dues.max_open_taka`. */
    private function mayOwe(string $personId, int $taka): bool
    {
        if ($taka === 0) {
            return true;
        }
        $open = (int) PatientDue::query()->where('person_id', $personId)->where('status', 'open')->sum('owed_taka');

        return $this->settings->bool('dues.allowed') && $open + $taka <= $this->settings->int('dues.max_open_taka');
    }

    /** What the wallet pays needs a basket like every payment: the receipt and each later refund hang on it. */
    private function walletBasket(PassDeal $pass, User $payer, int $taka, bool $passThrough): Checkout
    {
        $quote = new Quote($passThrough ? PriceLines::PASS_THROUGH : PriceLines::PLATFORM_COLLECTS, $taka, 0, [], $taka, isDifference: true);
        $basket = Checkout::query()->create(['person_id' => $pass->personId, 'payer_user_id' => $payer->id, 'purpose_type' => FeeDifferencePurpose::TYPE, 'purpose_id' => $pass->id,
            'money_model' => $quote->moneyModel, 'discount_borne_by' => $this->settings->enum('payments.discount_borne_by'), 'status' => CheckoutStatus::Open->value,
            'subtotal_taka' => $taka, 'dues_added_taka' => 0, 'wallet_used_taka' => $taka, 'total_taka' => 0, 'expires_at' => $pass->decideBy ?? $this->clock->now()]);
        foreach ($quote->lines($pass->newDoctorId) as $line) {
            CheckoutLine::query()->create(['checkout_id' => $basket->id, ...$line]);
        }

        return $basket;
    }

    private function endBaskets(string $interventionId): void
    {
        $living = $this->baskets->lockFor(FeeDifferencePurpose::TYPE, $interventionId)->filter(static fn (Checkout $one): bool => in_array($one->status, CheckoutStatus::LIVING, true));
        foreach ($living as $basket) {
            $this->letGo->end($basket);
        }
    }

    private function pass(string $interventionId): PassDeal
    {
        return $this->passes->find($interventionId) ?? throw new LogicException("there is no pass {$interventionId}");
    }
}
