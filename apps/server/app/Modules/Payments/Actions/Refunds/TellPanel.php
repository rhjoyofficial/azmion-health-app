<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Refunds;

use App\Models\User;
use App\Modules\Payments\Enums\DifferenceKind;
use App\Modules\Payments\Enums\EarlierSays;
use App\Modules\Payments\Enums\RefundStatus;
use App\Modules\Payments\Models\Checkout;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\MoneyDifference;
use App\Modules\Payments\Models\Refund;
use App\Modules\Payments\Support\Baskets;
use App\Modules\Payments\Support\EarlierNumbers;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\RefundQueue;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "The panel of the bank says: arrived" or "not arrived" (plan-WP-13 decision 24), for a refund that the bank itself says nothing clear
 * about. Always two people: "not arrived" sends the money a second time.
 *
 * The same for a refund that is held up, because the bank does not say what became of an earlier number (AskBeforeItLeaves). The yes counts
 * for the numbers that were looked at. Here the bank is asked once more before each step, and its word wins over the panel.
 */
final class TellPanel
{
    /** `money_approvals.kind` */
    public const string KIND = 'bank_panel';

    public function __construct(private readonly Baskets $baskets, private readonly TwoPeople $people, private readonly RecordRefundAnswer $record,
        private readonly EarlierNumbers $earlier, private readonly RefundQueue $queue) {}

    /** The refund goes another way: nobody has to say yes any more to what stood in the panel. */
    public static function isOver(string $refundId): void
    {
        MoneyApproval::query()->where('kind', self::KIND)->where('subject_id', $refundId)->where('status', 'pending')->update(['status' => 'expired']);
    }

    /**
     * @param  string  $note  what stands in the panel, 10 letters or more
     *
     * @throws PaymentProblem nothing_waits, own_money, waits_already, panel_too_early, bank_says_arrived, bank_still_working (409)
     * @throws AuthorizationException
     * @throws NotFoundHttpException
     */
    public function ask(User $by, string $refundId, bool $arrived, string $note): MoneyApproval
    {
        $earlier = $this->waitsFor($refundId);

        return DB::transaction(function () use ($by, $refundId, $arrived, $note, $earlier): MoneyApproval {
            [$refund, $basket] = $this->locked($refundId);
            $this->people->assertNotOwn($by, $basket->payer_user_id, $basket->person_id);
            $isUnclear = $refund->status === RefundStatus::Initiated->value && MoneyDifference::query()->where('refund_id', $refund->id)
                ->where('kind', DifferenceKind::RefundUnknown->value)->where('status', 'open')->exists();
            if (! $isUnclear && ($earlier === null || ! $this->queue->mayBeLetGo($refund))) {
                throw new PaymentProblem('nothing_waits');
            }

            return $this->people->ask(self::KIND, $refund->id, $refund->to_send_taka, $by, $note, $basket->payer_user_id, $basket->person_id, $this->facts($refund, $arrived, $earlier));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, bank_says_arrived, bank_still_working (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        if ($agrees && $asked->status === 'pending' && isset($asked->payload['earlier'])) {
            $this->askOnceMore(Refund::query()->with('payment')->findOr($asked->subject_id, static fn () => throw new NotFoundHttpException));
        }
        DB::transaction(function () use ($by, $asked, $agrees): void {
            [$refund, $basket] = $this->locked($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees, $basket->person_id);
            if (! $agrees) {
                return;
            }
            $arrived = (bool) ($row->payload['arrived'] ?? throw new PaymentProblem('nothing_waits'));
            $earlier = $row->payload['earlier'] ?? null;
            $isAsIt = $earlier === null ? $refund->status === RefundStatus::Initiated->value : RefundQueue::isHeldUp($refund);
            if (! $isAsIt || TwoPeople::hash($row->payload) !== TwoPeople::hash($this->facts($refund, $arrived, $earlier))) {
                throw new PaymentProblem('nothing_waits');
            }
            if ($earlier !== null) {
                $arrived ? $this->record->arrivedEarlier($refund->id, $this->bankNumber($refund, $earlier), $by, $row->reason) : $this->record->letGo($refund, $earlier);

                return;
            }
            $arrived ? $this->record->arrived($refund->id, $by, $row->reason) : $this->record->refused($refund->id, $by, $row->reason);
        }, 3);
    }

    /**
     * @return list<string>|null the numbers that hold it back; null: nothing does
     *
     * @throws PaymentProblem panel_too_early, bank_says_arrived, bank_still_working (409)
     */
    private function waitsFor(string $refundId): ?array
    {
        $refund = Refund::query()->with('payment')->findOr($refundId, static fn () => throw new NotFoundHttpException);
        if (! RefundQueue::isHeldUp($refund)) {
            return null;
        }
        if (! $this->queue->mayBeLetGo($refund)) {
            throw new PaymentProblem('panel_too_early');
        }
        $numbers = $this->askOnceMore($refund);

        return $numbers === [] ? null : $numbers;
    }

    /**
     * No row is held here.
     *
     * @return list<string> the numbers that nobody knows about
     *
     * @throws PaymentProblem bank_says_arrived: it is written down as arrived. bank_still_working: nothing is written
     */
    private function askOnceMore(Refund $refund): array
    {
        $answer = $this->earlier->ask($refund);
        if ($answer->says === EarlierSays::Arrived) {
            $this->record->arrivedEarlier($refund->id, (string) $answer->bankRef);
            throw new PaymentProblem('bank_says_arrived');
        }
        if ($answer->says === EarlierSays::OnItsWay) {
            throw new PaymentProblem('bank_still_working');
        }

        return $answer->numbers;
    }

    /**
     * What the bank calls the newest of these numbers, or our own number when it never gave one.
     *
     * @param  list<string>  $earlier
     */
    private function bankNumber(Refund $refund, array $earlier): string
    {
        return (string) (Refund::query()->where('checkout_id', $refund->checkout_id)->where('gateway_refund_no', $earlier[0])->value('gateway_refund_ref') ?? $earlier[0]);
    }

    /** @return array{0: Refund, 1: Checkout} */
    private function locked(string $refundId): array
    {
        $basketId = Refund::query()->findOr($refundId, static fn () => throw new NotFoundHttpException)->checkout_id;
        $basket = $this->baskets->lock([$basketId])->sole();
        $this->baskets->lockPayments([$basketId]);

        return [$this->baskets->lockRefunds([$basketId])->get($refundId) ?? throw new NotFoundHttpException, $basket];
    }

    /**
     * @param  list<string>|null  $earlier
     * @return array{arrived: bool, refund_no: string|null, taka: int, earlier?: list<string>} the yes of the second person counts for this and nothing else
     */
    private function facts(Refund $refund, bool $arrived, ?array $earlier): array
    {
        return ['arrived' => $arrived, 'refund_no' => $refund->gateway_refund_no, 'taka' => $refund->to_send_taka, ...($earlier === null ? [] : ['earlier' => $earlier])];
    }
}
