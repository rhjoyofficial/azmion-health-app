<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "The panel of the bank says: arrived" or "not arrived" (plan-WP-13 decision 24), for a refund that the bank itself says nothing clear
 * about. Always two people: "not arrived" sends the money a second time.
 */
final class TellPanel
{
    /** `money_approvals.kind` */
    public const string KIND = 'bank_panel';

    public function __construct(private readonly Baskets $baskets, private readonly TwoPeople $people, private readonly RecordRefundAnswer $record) {}

    /**
     * @param  string  $note  what stands in the panel, 10 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, waits_already (409)
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public function ask(User $by, string $refundId, bool $arrived, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $refundId, $arrived, $note): MoneyApproval {
            [$refund, $basket] = $this->locked($refundId);
            $this->people->assertNotOwn($by, $basket->payer_user_id, $basket->person_id);
            $isUnclear = $refund->status === RefundStatus::Initiated->value && MoneyDifference::query()->where('refund_id', $refund->id)
                ->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open')->exists();
            if (! $isUnclear) {
                throw new PaymentProblem('nothing_waits');
            }

            return $this->people->ask(self::KIND, $refund->id, $refund->to_send_taka, $by, $note, $basket->payer_user_id, $basket->person_id, $this->facts($refund, $arrived));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            [$refund, $basket] = $this->locked($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees, $basket->person_id);
            if (! $agrees) {
                return;
            }
            $arrived = (bool) ($row->payload['arrived'] ?? throw new PaymentProblem('nothing_waits'));
            if ($refund->status !== RefundStatus::Initiated->value || TwoPeople::hash($row->payload) !== TwoPeople::hash($this->facts($refund, $arrived))) {
                throw new PaymentProblem('nothing_waits');
            }
            $arrived ? $this->record->arrived($refund->id, $by, $row->reason) : $this->record->refused($refund->id, $by, $row->reason);
        }, 3);
    }

    /** @return array{0: Refund, 1: Checkout} */
    private function locked(string $refundId): array
    {
        $basketId = Refund::query()->findOr($refundId, static fn () => throw new NotFoundHttpException)->checkout_id;
        $basket = $this->baskets->lock([$basketId])->sole();
        $this->baskets->lockPayments([$basketId]);

        return [$this->baskets->lockRefunds([$basketId])->get($refundId) ?? throw new NotFoundHttpException, $basket];
    }

    /** @return array{arrived: bool, refund_no: string|null, taka: int} the yes of the second person counts for this and nothing else */
    private function facts(Refund $refund, bool $arrived): array
    {
        return ['arrived' => $arrived, 'refund_no' => $refund->gateway_refund_no, 'taka' => $refund->to_send_taka];
    }
}
