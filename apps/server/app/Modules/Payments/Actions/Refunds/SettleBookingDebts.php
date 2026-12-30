<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Payments\Contracts\BookingDebt;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Enums\UnusedReason;
use App\Modules\Payments\Models\Payment;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\ConsultMoney;
use App\Modules\Payments\Support\ConsultMoneyReader;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\RefundParts;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * A debt on a booking becomes a refund by itself (plan-WP-13 decisions 21 to 23). One booking, one transaction: the booking first, its
 * share read under that lock, then the money rows, the entry, and the stamp `refund_settled_at`. Called again it finds the stamp.
 *
 * It waits, and says so with false, while a due of the booking lies in a basket at the bank, and while a second person has to agree
 * (the office gave back more than the rule, by a cancel or by overruling a no-show, and with what people of ours gave to the same payer in 24 hours that is above the threshold).
 * That person says yes or no with decide(); a no gives the share of the rule, never less. Whoever cancelled for the own side gives the
 * share of the rule too, whatever the sum: CancelBooking refuses it, and here it is asked again, because a family can begin in between.
 *
 * Rows, in the lock order of the plan: 2 (the payers), 5, 9, 10, 11, 12, 13, 15.
 */
final class SettleBookingDebts
{
    public function __construct(
        private readonly BookingDebts $bookings,
        private readonly ConsultMoneyReader $reader,
        private readonly Baskets $baskets,
        private readonly OpenRefund $refund,
        private readonly TwoPeople $people,
        private readonly SettingsService $settings,
    ) {}

    /** @return bool this call settled it */
    public function handle(string $bookingId): bool
    {
        return DB::transaction(function () use ($bookingId): bool {
            $held = $this->reader->payersOf($bookingId);
            $this->people->lockPayers($held);
            $debt = $this->bookings->lock($bookingId);
            if ($debt === null || $debt->refundBp === null || $debt->isSettled) {
                return false;
            }
            if ($debt->reason === 'hold_expired_paid') {
                return $this->unusedMoney($debt);
            }
            $money = $this->reader->lock($debt);
            if ($money === null || $this->asked($debt)->isNotEmpty()) {
                return false;
            }
            $order = $this->order($debt, $money, $debt->refundBp);
            if ($debt->ruleBp !== null && $debt->refundBp > $debt->ruleBp) {
                $payers = array_values(array_unique(array_column($money->baskets, 'payerId')));
                if (array_diff($payers, $held) !== []) {
                    // Paid by one more login between our look and the lock: the next round holds that one too.
                    return false;
                }
                if ($this->isOwn($debt, $payers)) {
                    $this->bookings->cut($bookingId, $debt->ruleBp, 'own_money');
                    $order = $this->order($debt, $money, $debt->ruleBp);
                } elseif ($this->needsSecond($payers, $money->leavingTaka($order->backTaka))) {
                    $this->refund->ask($this->order($debt, $money, $debt->refundBp, needsSecond: true), $money);

                    return false;
                }
            }
            $this->refund->forConsult($order, $money);
            $this->bookings->settled($bookingId);

            return true;
        }, 3);
    }

    /**
     * The second person has answered. The caller has asked for the right and for the PIN, and holds no transaction open: refund_changed is
     * thrown after the new rows were committed.
     *
     * A yes counts for the sum of the rows it was given to. When more would leave by now, because an open due was paid meanwhile, nothing
     * is paid: the rows are rejected, new ones ask for the sum of now, and the next yes counts for those. A no to a row that waits is
     * always taken.
     *
     * @param  string  $rowId  the row that was pressed. A second tap, or a second person, on a row of before answers a sum they have not seen: refused
     *
     * @throws PaymentProblem refund_changed (409, with the `taka` of now), own_money, second_person_same, asker_may_not, nothing_waits (409),
     *                        due_in_basket (409): a due of the booking is being paid
     */
    public function decide(string $bookingId, User $by, bool $agrees, string $rowId): void
    {
        $changedTo = DB::transaction(function () use ($bookingId, $by, $agrees, $rowId): ?int {
            $debt = $this->bookings->lock($bookingId);
            $asked = $debt === null || $debt->isSettled ? new Collection : $this->asked($debt);
            if ($debt === null || $debt->refundBp === null || $asked->isEmpty()) {
                throw new PaymentProblem('nothing_waits');
            }
            $askedTaka = (int) $asked->sum('amount_taka');
            if (! $asked->contains('id', $rowId)) {
                return $askedTaka;
            }
            $money = $this->reader->lock($debt, $asked->modelKeys()) ?? throw new PaymentProblem('due_in_basket');
            foreach ($money->baskets as $basket) {
                $this->people->assertMayAnswer($debt->decidedBy, $by, $basket->payerId, $debt->personId);
                if ($agrees) {
                    $this->people->assertAskerIsNotOwn($debt->decidedBy, $basket->payerId, $debt->personId);
                }
            }
            if ($agrees) {
                $this->people->assertAskerMayStill((string) $debt->decidedBy, ...(MoneyRights::OF_GIFT[$debt->reason] ?? throw new LogicException("nobody gives more than the rule for {$debt->reason}")));
                $order = $this->order($debt, $money, $debt->refundBp, $by->id, needsSecond: true);
                $leaving = $money->leavingTaka($order->backTaka);
                if ($leaving > $askedTaka) {
                    $this->refund->reject($asked);
                    $this->refund->ask($this->order($debt, $money, $debt->refundBp, needsSecond: true), $money);

                    return $leaving;
                }
                $this->refund->forConsult($order, $money, $asked);
            } else {
                $this->refund->reject($asked);
                $this->refund->forConsult($this->order($debt, $money, $debt->ruleBp ?? $debt->refundBp), $money);
            }
            $this->bookings->settled($bookingId);

            return null;
        }, 3);
        if ($changedTo !== null) {
            throw new PaymentProblem('refund_changed', facts: ['taka' => $changedTo]);
        }
    }

    /** S8: the money came for a booking that was over. It goes back whole; the entry stands since the payment came. */
    private function unusedMoney(BookingDebt $debt): bool
    {
        $baskets = $this->baskets->lockFor('booking', $debt->bookingId);
        $payments = $this->baskets->lockPayments($baskets->modelKeys());
        $refunds = $this->baskets->lockRefunds($baskets->modelKeys());
        $payments = $payments->filter(static fn (Payment $payment): bool => in_array($payment->unused_reason, [UnusedReason::TooLate->value, UnusedReason::CancelledBefore->value], true)
            && ! $refunds->contains('payment_id', $payment->id));
        if ($payments->count() !== 1) {
            throw new LogicException("booking {$debt->bookingId} owes for one payment that came too late, found {$payments->count()}");
        }
        $this->refund->ofUnused($payments->firstOrFail(), 'hold_expired_paid', $debt->bookingId, $debt->bookingId);
        $this->bookings->settled($debt->bookingId);

        return true;
    }

    /** @param  array<int, string>  $payers */
    private function isOwn(BookingDebt $debt, array $payers): bool
    {
        $by = $debt->decidedBy === null ? null : User::query()->find($debt->decidedBy);

        return $by !== null && collect($payers)->contains(fn (string $payer): bool => $this->people->isOwn($by, $payer, $debt->personId));
    }

    /** @param  array<int, string>  $payers  one of them may get it all, so each is asked with the whole sum */
    private function needsSecond(array $payers, int $taka): bool
    {
        return collect($payers)->contains(fn (string $payer): bool => $this->people->needsSecond($payer, $taka));
    }

    /** @return Collection<int, Refund> the rows of this debt that wait for a second person */
    private function asked(BookingDebt $debt): Collection
    {
        return Refund::query()->where('booking_id', $debt->bookingId)->where('cause_ref', $debt->bookingId)->where('reason_code', $debt->reason)
            ->where('status', RefundStatus::Requested->value)->orderBy('id')->get();
    }

    private function order(BookingDebt $debt, ConsultMoney $money, int $bp, ?string $approvedBy = null, bool $needsSecond = false): ConsultRefund
    {
        $rule = RefundParts::ofRule($money->patientPriceTaka(), $bp, $money->paidNetTaka(), $money->owedTaka());

        // The doctor's part runs on the list price: our discounts are ours, not the doctor's.
        $base = RefundParts::share($money->priceTaka, $bp, 10000);

        return new ConsultRefund(
            bookingId: $debt->bookingId, sourceType: 'booking', sourceId: $debt->bookingId, reason: $debt->reason ?? throw new LogicException('a debt has a reason'),
            causeRef: $debt->bookingId, backTaka: $rule['back'], ownBaseTaka: $rule['base'], baseTaka: max($base, $money->earning->base_taka ?? 0),
            weAlone: false, bp: $bp, toCard: $this->goesToCard($debt), requestedBy: $needsSecond ? $debt->decidedBy : null, approvedBy: $approvedBy,
            needsSecond: $needsSecond, snapshot: ['refund_bp' => $debt->refundBp, 'rule_bp' => $debt->ruleBp, 'price_taka' => $money->priceTaka],
            discounts: $money->discountsOfRule($bp),
        );
    }

    /** Decision 23. A person who may not be booked for any more has no use for a wallet: the money goes back the way it came. */
    private function goesToCard(BookingDebt $debt): bool
    {
        if (! $debt->personIsBookable) {
            return true;
        }

        return match ($this->settings->enum('refunds.destination')) {
            'original_method' => true,
            'wallet' => false,
            default => $debt->refundTo !== 'wallet',
        };
    }
}
