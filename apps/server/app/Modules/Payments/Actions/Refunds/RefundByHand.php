<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Models\User;
use App\Modules\Payments\Support\ConsultRefund;
use App\Modules\Payments\Support\HandRefund;
use App\Modules\Payments\Support\HandRefundDesk;
use App\Modules\Payments\Support\MoneyRights;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Finance gives money back for a consult (plan-WP-13 decisions 22, 26, 27 and 44): the open due first, then money, basket by basket, each part
 * to the login that paid it. Never for the own side. Above the sum of one person, counted over 24 hours for the same payer, it is only asked
 * for: DecideRefund is the second person.
 */
final class RefundByHand
{
    public function __construct(private readonly HandRefundDesk $desk, private readonly TwoPeople $people, private readonly OpenRefund $refund) {}

    /**
     * @return bool it is done; false: it waits for a second person
     *
     * @throws PaymentProblem own_money, left_changed, nothing_to_refund, only_we_alone, due_in_basket (409), too_much (422)
     * @throws AuthorizationException
     * @throws NotFoundHttpException no such basket, or it was never bought
     */
    public function handle(User $by, HandRefund $hand): bool
    {
        Gate::forUser($by)->authorize(MoneyRights::HAND_REFUND);
        $bookingId = $this->desk->bookingOf($hand->checkoutId);

        return DB::transaction(function () use ($by, $hand, $bookingId): bool {
            [$debt, $money] = $this->desk->lock($bookingId);
            $payers = HandRefundDesk::payers($money);
            foreach ($payers as $payerId) {
                $this->people->assertNotOwn($by, $payerId, $debt->personId);
            }
            $left = HandRefundDesk::leftTaka($money);
            if ($left === 0) {
                throw new PaymentProblem('nothing_to_refund');
            }
            if ($left !== $hand->leftShownTaka) {
                throw new PaymentProblem('left_changed', facts: ['left_taka' => $left]);
            }
            $taka = $hand->taka ?? $left;
            if ($taka < 1 || $taka > $left) {
                throw new PaymentProblem('too_much', 422, 'taka', ['left_taka' => $left]);
            }
            if (! $hand->weAlone && ! $debt->isOver) {
                throw new PaymentProblem('only_we_alone', field: 'we_alone');
            }
            // Only money that leaves counts, not the due that is closed with it.
            $leaves = $taka - min($taka, $money->owedTaka());
            $needsSecond = $leaves > 0 && collect($payers)->contains(fn (string $payerId): bool => $this->people->needsSecond($payerId, $leaves));
            $id = (string) Str::uuid7();
            $order = new ConsultRefund(
                bookingId: $bookingId, sourceType: 'refund_by_hand', sourceId: $id, reason: $hand->reason, causeRef: $id, backTaka: $taka, ownBaseTaka: $taka,
                baseTaka: min($money->priceTaka, ($money->earning->base_taka ?? 0) + $taka), weAlone: $hand->weAlone, bp: $this->shareOf($taka, $money->priceTaka),
                toCard: $this->desk->goesToCard($debt), requestedBy: $by->id, approvedBy: $needsSecond ? null : $by->id, needsSecond: $needsSecond,
                snapshot: ['back_taka' => $taka, 'we_alone' => $hand->weAlone, 'note' => $hand->note, 'price_taka' => $money->priceTaka, 'checkout_id' => $hand->checkoutId],
            );
            if ($needsSecond) {
                $this->refund->ask($order, $money);

                return false;
            }
            $this->desk->answerRequest($hand->checkoutId, $this->refund->forConsult($order, $money));

            return true;
        }, 3);
    }

    private function shareOf(int $taka, int $priceTaka): int
    {
        return $priceTaka === 0 ? 10000 : min(10000, intdiv($taka * 10000, $priceTaka));
    }
}
