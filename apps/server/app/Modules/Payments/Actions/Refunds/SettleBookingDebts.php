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
 * (the office gave back more than the rule, above the threshold). That person says yes or no with decide(); a no gives the share of the
 * rule, never less.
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
            if ($debt->ruleBp !== null && $debt->refundBp > $debt->ruleBp && max(0, $order->backTaka - $money->owedTaka()) > $this->people->threshold()) {
                $this->refund->ask($this->order($debt, $money, $debt->refundBp, needsSecond: true), $money);

                return false;
            }
            $this->refund->forConsult($order, $money);
            $this->bookings->settled($bookingId);

            return true;
        }, 3);
    }

    /**
     * The second person has answered. The caller has asked for the right and for the PIN.
     *
     * @throws PaymentProblem own_money, second_person_same, asker_may_not, nothing_waits (409), due_in_basket (409): a due of the booking is being paid
     */
    public function decide(string $bookingId, User $by, bool $agrees): void
    {
        DB::transaction(function () use ($bookingId, $by, $agrees): void {
            $debt = $this->bookings->lock($bookingId);
            $asked = $debt === null || $debt->isSettled ? new Collection : $this->asked($debt);
            if ($debt === null || $debt->refundBp === null || $asked->isEmpty()) {
                throw new PaymentProblem('nothing_waits');
            }
            $money = $this->reader->lock($debt, $asked->modelKeys()) ?? throw new PaymentProblem('due_in_basket');
            foreach ($money->baskets as $basket) {
                $this->people->assertThree((string) $debt->decidedBy, $by, $basket->payerId, $debt->personId);
            }
            if ($agrees) {
                $this->people->assertAskerMayStill((string) $debt->decidedBy, ...MoneyRights::OFFICE_CANCEL);
                $this->refund->forConsult($this->order($debt, $money, $debt->refundBp, $by->id, needsSecond: true), $money, $asked);
            } else {
                $this->refund->reject($asked);
                $this->refund->forConsult($this->order($debt, $money, $debt->ruleBp ?? $debt->refundBp), $money);
            }
            $this->bookings->settled($bookingId);
        }, 3);
    }

    /** S8: the money came for a booking that was over. It goes back whole; the entry stands since the payment came. */
    private function unusedMoney(BookingDebt $debt): bool
    {
        $baskets = $this->baskets->lockFor('booking', $debt->bookingId);
        $refunds = $this->baskets->lockRefunds($baskets->modelKeys());
        $payments = $this->baskets->lockPayments($baskets->modelKeys())
            ->filter(static fn (Payment $payment): bool => in_array($payment->unused_reason, [UnusedReason::TooLate->value, UnusedReason::CancelledBefore->value], true)
                && ! $refunds->contains('payment_id', $payment->id));
        if ($payments->count() !== 1) {
            throw new LogicException("booking {$debt->bookingId} owes for one payment that came too late, found {$payments->count()}");
        }
        $this->refund->ofUnused($payments->firstOrFail(), 'hold_expired_paid', $debt->bookingId, $debt->bookingId);
        $this->bookings->settled($debt->bookingId);

        return true;
    }

    /** @return Collection<int, Refund> the rows of this debt that wait for a second person */
    private function asked(BookingDebt $debt): Collection
    {
        return Refund::query()->where('booking_id', $debt->bookingId)->where('cause_ref', $debt->bookingId)->where('reason_code', $debt->reason)
            ->where('status', RefundStatus::Requested->value)->orderBy('id')->get();
    }

    private function order(BookingDebt $debt, ConsultMoney $money, int $bp, ?string $approvedBy = null, bool $needsSecond = false): ConsultRefund
    {
        $rule = RefundParts::ofRule($money->priceTaka, $bp, $money->paidNetTaka(), $money->owedTaka());

        return new ConsultRefund(
            bookingId: $debt->bookingId, sourceType: 'booking', sourceId: $debt->bookingId, reason: $debt->reason ?? throw new LogicException('a debt has a reason'),
            causeRef: $debt->bookingId, backTaka: $rule['back'], ownBaseTaka: $rule['base'], baseTaka: max($rule['base'], $money->earning->base_taka ?? 0),
            weAlone: false, bp: $bp, toCard: $this->goesToCard($debt), requestedBy: $needsSecond ? $debt->decidedBy : null, approvedBy: $approvedBy,
            needsSecond: $needsSecond, snapshot: ['refund_bp' => $debt->refundBp, 'rule_bp' => $debt->ruleBp, 'price_taka' => $money->priceTaka],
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
