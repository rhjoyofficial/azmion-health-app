<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\Discounts;
use App\Modules\Payments\Contracts\SaleDebt;
use App\Modules\Payments\Enums\CheckoutStatus;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Events\RefundDecided;
use App\Modules\Payments\Events\RefundDone;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\PatientDue;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\ConsultMoney;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\MoneyBack;
use App\Modules\Payments\Support\PaidBasket;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\RefundPart;
use App\Modules\Payments\Support\RefundParts;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * The only writer of new rows in `refunds` (plan-WP-13 decisions 17 and 20 to 25). Always inside the transaction of its caller, which
 * holds the locks; it asks nobody whether the refund is right, it makes it come out right.
 *
 * - ofUnused(): money of the bank that bought nothing goes back whole. Its entry (P5) stands already.
 * - forConsult(): a part of a consult goes back: the open due first, then money, one row per basket, one entry for all (P6, P8). Our
 *   discounts go back in the same part and the same entry, also when no money does.
 * - forSale(): a part of an order at a partner goes back (plan-WP-22 decision 23).
 * - ask(): the same, but a second person must agree first. The rows stand as `requested` and hold their place in the caps.
 * - follow(): a refund that failed, or that the patient wants in the wallet, gets a follower, so the debt never disappears.
 *
 * A row for the bank is `approved` with `to_send_taka`; SendRefund takes it from there. A row for the wallet is done at once.
 */
final class OpenRefund
{
    /** `perk_returns.kind` by the source of the entry. */
    private const array RETURN_KIND = ['booking' => 'rule', 'refund_by_hand' => 'hand', 'booking_intervention' => 'pass'];

    /** The patient ended it: tokens that come back keep their old last day (plan-WP-14 decision 4). */
    private const array BY_PATIENT = ['patient_cancel', 'queue_left'];

    public function __construct(private readonly Postings $postings, private readonly Discounts $discounts, private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /**
     * @param  string  $causeRef  the payment, or the booking that carries the debt (S8)
     */
    public function ofUnused(Payment $payment, string $reason, string $causeRef, ?string $bookingId = null): Refund
    {
        if (! $payment->late_after_hold || $payment->unused_entry_id === null) {
            throw new LogicException("payment {$payment->id} was used, or its entry is missing");
        }
        $refund = $this->row([
            'checkout_id' => $payment->checkout_id, 'payment_id' => $payment->id, 'booking_id' => $bookingId,
            'amount_taka' => $payment->amount_taka, 'cash_taka' => $payment->amount_taka, 'wallet_taka' => 0, 'from_payment_taka' => $payment->amount_taka,
            'fraction_bp' => 10000, 'base_taka' => $payment->amount_taka, 'doctor_clawback_taka' => 0, 'platform_part_taka' => 0,
            'destination' => 'original_method', 'reason_code' => $reason, 'cause_ref' => $causeRef, 'debt_entry_id' => $payment->unused_entry_id,
            'rule_snapshot' => ['unused_reason' => $payment->unused_reason], 'second_person_needed' => false,
        ]);

        return $this->decide($refund, $payment->amount_taka);
    }

    /**
     * @param  ConsultMoney  $money  read under the locks of this transaction, without $asked
     * @param  Collection<int, Refund>|null  $asked  the rows of ask() that a second person agrees to now
     * @param  (Closure(MoneyBack): ?string)|null  $book  writes the entry instead of P6: a pass to a cheaper doctor (P10) moves the whole share with it
     * @return list<Refund> empty: nothing but a due was closed, or only the doctor's part moved
     *
     * @throws LogicException more would leave than the rows of $asked say. The caller asks again; a yes never counts for more than was shown
     */
    public function forConsult(ConsultRefund $order, ConsultMoney $money, ?Collection $asked = null, ?Closure $book = null): array
    {
        $leaving = $money->leavingTaka($order->backTaka);
        if ($asked !== null && $leaving > (int) $asked->sum('amount_taka')) {
            throw new LogicException("{$leaving} taka would leave for {$order->bookingId}, a second person agreed to {$asked->sum('amount_taka')}");
        }
        $parts = RefundParts::overBaskets($leaving, $order->toCard, $money->baskets);
        $earning = $money->earning;
        $fromDoctor = $order->weAlone || $earning === null ? 0
            : RefundParts::doctorPart($earning->share_taka, $order->baseTaka, $money->priceTaka, $earning->clawed_back_taka);

        $leftToUs = $money->leftToUsTaka();
        $dues = $this->net($money->dues, $order->backTaka - $leaving);
        $wallets = [];
        foreach ($parts as $part) {
            $wallets[$part->payerId] = ($wallets[$part->payerId] ?? 0) + $part->walletTaka();
        }
        $back = new MoneyBack($dues, array_sum(array_column($parts, 'cashTaka')), $wallets, $order->discounts);
        $entryId = $book === null ? $this->postings->refundDecided($order->sourceType, $order->sourceId, $money->share(), $fromDoctor, $leftToUs, $back, $order->approvedBy) : $book($back);
        if ($earning !== null && ! $order->weAlone) {
            $earning->forceFill(['clawed_back_taka' => $earning->clawed_back_taka + $fromDoctor, 'base_taka' => max($earning->base_taka, $order->baseTaka)])->save();
        }

        $rows = [];
        foreach ($parts as $part) {
            $ofDoctor = min($fromDoctor, $part->amountTaka);
            $fromDoctor -= $ofDoctor;
            $values = [...$this->values($order, $part), 'doctor_clawback_taka' => $ofDoctor, 'platform_part_taka' => $part->amountTaka - $ofDoctor,
                'clawback_account' => $ofDoctor === 0 ? null : ($earning?->released_at === null ? 'pending' : 'available'),
                'debt_entry_id' => $entryId, 'approved_by' => $order->approvedBy];
            $row = $asked?->firstWhere('checkout_id', $part->checkoutId);
            $row = $row instanceof Refund ? tap($row)->forceFill($values) : $this->row($values);
            $rows[] = $this->decide($row, $part->cashTaka);
            $this->countOnBasket($part);
        }
        if ($order->discounts->total() > 0) {
            $basketId = $money->basketId ?? throw new LogicException("booking {$order->bookingId} has discounts and no basket");
            $ofBasket = array_values(array_filter($rows, static fn (Refund $row): bool => $row->checkout_id === $basketId))[0] ?? null;
            $this->discounts->giveBack($basketId, self::RETURN_KIND[$order->sourceType], $order->causeRef, $ofBasket?->id, $order->discounts, in_array($order->reason, self::BY_PATIENT, true));
        }
        // A basket that has no part any more: a due was paid or a refund by hand was given while the rows waited.
        $this->reject($asked?->reject(static fn (Refund $row): bool => in_array($row->id, array_column($rows, 'id'), true)) ?? []);

        return $rows;
    }

    /**
     * The way it was paid: the card part to the card, the wallet part into the wallet.
     *
     * @param  int  $ofPartnerTaka  the partner's part of it
     * @param  int  $fromPartnerTaka  what of that part is taken from the partner's money with us
     */
    public function forSale(SaleDebt $debt, PaidBasket $basket, int $backTaka, int $ofPartnerTaka, int $fromPartnerTaka): Refund
    {
        [$part] = RefundParts::overBaskets($backTaka, true, [$basket]);
        $entryId = $this->postings->saleBack($debt->orderId, $debt->partnerId, $ofPartnerTaka, $fromPartnerTaka,
            new MoneyBack([], $part->cashTaka, [$part->payerId => $part->walletTaka()]));
        $row = $this->decide($this->row([
            'checkout_id' => $part->checkoutId, 'payment_id' => $part->paymentId, 'booking_id' => null,
            'amount_taka' => $part->amountTaka, 'cash_taka' => $part->cashTaka, 'wallet_taka' => $part->walletTaka(), 'from_payment_taka' => $part->fromPaymentTaka,
            'fraction_bp' => max(1, $debt->refundBp), 'base_taka' => $backTaka, 'doctor_clawback_taka' => 0, 'platform_part_taka' => $part->amountTaka,
            'destination' => 'original_method', 'reason_code' => $debt->reason, 'cause_ref' => $debt->orderId, 'debt_entry_id' => $entryId,
            'rule_snapshot' => ['refund_bp' => $debt->refundBp, 'price_taka' => $debt->priceTaka, 'partner_taka' => $fromPartnerTaka], 'second_person_needed' => false,
        ]), $part->cashTaka);
        $this->countOnBasket($part);

        return $row;
    }

    /**
     * @return list<Refund> `requested`: nothing is booked and nothing is sent
     */
    public function ask(ConsultRefund $order, ConsultMoney $money): array
    {
        $parts = RefundParts::overBaskets($money->leavingTaka($order->backTaka), $order->toCard, $money->baskets);

        return array_map(function (RefundPart $part) use ($order): Refund {
            $row = $this->row([...$this->values($order, $part), 'doctor_clawback_taka' => 0, 'platform_part_taka' => $part->amountTaka, 'to_send_taka' => 0]);
            $row->save();
            $this->audit->audit('refund.requested', $row, after: $this->facts($row));

            return $row;
        }, $parts);
    }

    /**
     * The second person said no: nothing was booked, so nothing has to go back.
     *
     * @param  iterable<Refund>  $asked
     */
    public function reject(iterable $asked): void
    {
        foreach ($asked as $row) {
            $this->change($row, RefundStatus::Rejected);
        }
    }

    /**
     * The next try for the same money. It carries what is still to send, never a wallet part that was given at once.
     *
     * @param  Refund  $old  `failed`, or `approved` and not sent yet: that one is rejected here
     * @param  string|null  $note  what a person wrote about this try; null keeps what stood on the old one
     */
    public function follow(Refund $old, bool $intoWallet, ?string $note = null): Refund
    {
        if ($old->status === RefundStatus::Approved->value) {
            $toSend = $old->to_send_taka;
            $old->forceFill(['to_send_taka' => 0, 'next_check_at' => null]);
            $this->change($old, RefundStatus::Rejected);
        } elseif ($old->status === RefundStatus::Failed->value) {
            $toSend = $old->cash_taka;
        } else {
            throw new LogicException("refund {$old->id} is {$old->status}: nothing follows it");
        }
        $copied = array_diff_key($old->getAttributes(), array_flip(['id', 'status', 'created_at', 'updated_at', 'completed_at', 'gateway_refund_no',
            'gateway_refund_ref', 'journal_entry_id', 'next_check_at', 'checks', 'to_send_taka', 'retry_of_id', 'rule_snapshot']));
        $new = $this->row([...$copied, 'rule_snapshot' => $note === null ? $old->rule_snapshot : [...$old->rule_snapshot, 'note' => $note], 'retry_of_id' => $old->id]);
        if ($intoWallet) {
            $new->forceFill(['destination' => 'wallet', 'cash_taka' => 0, 'wallet_taka' => $new->amount_taka]);
        }
        $new = $this->decide($new, $intoWallet ? 0 : $toSend);
        if ($intoWallet) {
            $payerId = Checkout::query()->findOrFail($new->checkout_id)->payer_user_id;
            $new->forceFill(['journal_entry_id' => $this->postings->refundIntoWallet($new->id, $payerId, $toSend)])->save();
        }

        return $new;
    }

    /**
     * Closes open dues of the booking, oldest first (decision 27).
     *
     * @param  Collection<string, PatientDue>  $dues
     * @return array<string, int> login that owed => taka
     */
    private function net(Collection $dues, int $taka): array
    {
        $byOwner = [];
        foreach ($dues as $due) {
            $part = min($taka, $due->owed_taka);
            if ($part === 0) {
                continue;
            }
            $isWhole = $part === $due->owed_taka;
            $due->forceFill(['netted_taka' => $due->netted_taka + $part, ...($isWhole ? ['status' => 'netted'] : [])])->save();
            $byOwner[$due->payer_user_id] = ($byOwner[$due->payer_user_id] ?? 0) + $part;
            $taka -= $part;
        }

        return $byOwner;
    }

    /** Money given back counts from the decision on, not when the bank is done, so it never moves down. */
    private function countOnBasket(RefundPart $part): void
    {
        $basket = Checkout::query()->findOrFail($part->checkoutId);
        $refunded = $basket->refunded_taka + $part->amountTaka;
        $basket->forceFill(['refunded_taka' => $refunded,
            'status' => ($refunded === $basket->money_paid_taka ? CheckoutStatus::Refunded : CheckoutStatus::PartiallyRefunded)->value])->save();
    }

    /** @return array<string, mixed> */
    private function values(ConsultRefund $order, RefundPart $part): array
    {
        return [
            'checkout_id' => $part->checkoutId, 'payment_id' => $part->paymentId, 'booking_id' => $order->bookingId,
            'amount_taka' => $part->amountTaka, 'cash_taka' => $part->cashTaka, 'wallet_taka' => $part->walletTaka(), 'from_payment_taka' => $part->fromPaymentTaka,
            'fraction_bp' => max(1, min(10000, $order->bp)), 'base_taka' => $order->ownBaseTaka,
            'destination' => $order->toCard ? 'original_method' : 'wallet', 'reason_code' => $order->reason, 'cause_ref' => $order->causeRef,
            'rule_snapshot' => $order->snapshot, 'requested_by' => $order->requestedBy, 'second_person_needed' => $order->needsSecond,
        ];
    }

    /** @param array<string, mixed> $values */
    private function row(array $values): Refund
    {
        return new Refund(['coupon_released_taka' => 0, 'token_released_taka' => 0, 'to_send_taka' => 0, ...$values, 'status' => RefundStatus::Requested->value]);
    }

    /** From `requested` to `approved`, and on to `succeeded` when nothing is left for the bank. The database wants every step. */
    private function decide(Refund $row, int $toSendTaka): Refund
    {
        $row->forceFill(['to_send_taka' => $toSendTaka])->save();
        $row->forceFill(['status' => RefundStatus::Approved->value])->save();
        $this->audit->audit('refund.approved', $row, after: $this->facts($row));
        $id = $row->id;
        DB::afterCommit(static fn () => RefundDecided::dispatch($id));
        if ($toSendTaka === 0) {
            $row->forceFill(['status' => RefundStatus::Initiated->value])->save();
            $row->forceFill(['completed_at' => $this->clock->now()]);
            $this->change($row, RefundStatus::Succeeded);
            DB::afterCommit(static fn () => RefundDone::dispatch($id));
        }

        return $row;
    }

    private function change(Refund $row, RefundStatus $status): void
    {
        $before = $row->getOriginal('status');
        $row->forceFill(['status' => $status->value])->save();
        $this->audit->audit('refund.'.$status->value, $row, ['status' => $before], $this->facts($row));
    }

    /** @return array<string, mixed> */
    private function facts(Refund $row): array
    {
        return ['status' => $row->status, 'amount_taka' => $row->amount_taka, 'cash_taka' => $row->cash_taka, 'wallet_taka' => $row->wallet_taka,
            'reason_code' => $row->reason_code, 'destination' => $row->destination, 'checkout_id' => $row->checkout_id, 'booking_id' => $row->booking_id];
    }
}
