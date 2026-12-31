<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Models\User;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\HandRefundDesk;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The second person answers a refund that waits (plan-WP-13 decisions 26 and 44): one by hand here, one of an office cancel or
 * of an overruled no-show in SettleBookingDebts. All rows of one request are decided together, whichever of them was pressed. The money is read again under the locks.
 */
final class DecideRefund
{
    public function __construct(
        private readonly HandRefundDesk $desk,
        private readonly TwoPeople $people,
        private readonly OpenRefund $refund,
        private readonly SettleBookingDebts $debts,
    ) {}

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, due_in_basket (409), refund_changed (409, with the
     *                        `taka` of now): only for the debt of a booking, whose rule gives more when a due was paid meanwhile
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public function handle(User $by, string $refundId, bool $agrees): void
    {
        Gate::forUser($by)->authorize(MoneyRights::HAND_REFUND);
        $seen = Refund::query()->findOr($refundId, static fn () => throw new NotFoundHttpException);
        if ($seen->status !== RefundStatus::Requested->value || $seen->booking_id === null) {
            throw new PaymentProblem('nothing_waits');
        }
        $bookingId = $seen->booking_id;
        if (isset(MoneyRights::OF_GIFT[$seen->reason_code])) {
            // It opens its own transaction and commits the new rows before it says refund_changed: never call this inside another one.
            $this->debts->decide($bookingId, $by, $agrees, $seen->id);

            return;
        }
        $isDecided = DB::transaction(function () use ($by, $agrees, $seen, $bookingId): bool {
            [$debt, $money] = $this->desk->lock($bookingId, $this->waiting($seen)->modelKeys());
            $asked = $this->waiting($seen);
            // The yes belongs to the row that was pressed, and to the request it is a part of.
            $first = $asked->contains('id', $seen->id) ? $asked->firstOrFail() : throw new PaymentProblem('nothing_waits');
            foreach (HandRefundDesk::payers($money) as $payerId) {
                $this->people->assertMayAnswer($first->requested_by, $by, $payerId, $debt->personId);
                if ($agrees) {
                    $this->people->assertAskerIsNotOwn($first->requested_by, $payerId, $debt->personId);
                }
            }
            if (! $agrees) {
                $this->refund->reject($asked);

                return true;
            }
            $this->people->assertAskerMayStill((string) $first->requested_by, MoneyRights::HAND_REFUND);
            $said = $first->rule_snapshot;
            // What leaves is never more than the rows that were asked for: an open due of then may be waived or paid by now, and closing it
            // takes nothing off the sum any more. Less may leave, when a new due came. Whoever wants to give more asks again.
            [$money, $mayLeave] = HandRefundDesk::askedFirst($money, $asked);
            if ($mayLeave === 0) {
                // It all went back another way. The rows end here, so that nobody is asked for ever, and the second person hears it below.
                $this->refund->reject($asked);

                return false;
            }
            $taka = min((int) $said['back_taka'], $mayLeave + $money->owedTaka(), HandRefundDesk::leftTaka($money));
            $part = $money->byHand($taka);
            $rows = $this->refund->forConsult(new ConsultRefund(
                bookingId: $bookingId, sourceType: 'refund_by_hand', sourceId: (string) $first->cause_ref, reason: $first->reason_code, causeRef: (string) $first->cause_ref,
                backTaka: $taka, ownBaseTaka: $taka, baseTaka: min($money->priceTaka, ($money->earning->base_taka ?? 0) + $part['base']), weAlone: (bool) $said['we_alone'],
                bp: HandRefundDesk::shareOf($taka, $money->patientPriceTaka()), toCard: $first->destination === 'original_method', requestedBy: $first->requested_by, approvedBy: $by->id, needsSecond: true, snapshot: $said,
                discounts: $part['discounts'],
            ), $money, $asked);
            $this->desk->answerRequest((string) $said['checkout_id'], $rows);

            return true;
        }, 3);
        if (! $isDecided) {
            // After the transaction: the end of the rows stays.
            throw new PaymentProblem('nothing_waits');
        }
    }

    /** @return Collection<int, Refund> the rows of the same request that still wait */
    private function waiting(Refund $one): Collection
    {
        return Refund::query()->where('booking_id', $one->booking_id)->where('cause_ref', $one->cause_ref)->where('reason_code', $one->reason_code)
            ->where('status', RefundStatus::Requested->value)->orderBy('id')->get();
    }
}
