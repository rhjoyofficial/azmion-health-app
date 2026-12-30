<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Models\MoneyApproval;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\EndRun;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutRows;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

/**
 * The bank did not pay an item (P15), or sent back what was marked paid (P15b): the money is ready for the doctor again, who asks for it anew
 * (plan-WP-13 decision 40). One person says so, a second one agrees: whoever says "failed" about money that arrived pays it twice.
 */
final readonly class ItemFailed
{
    /** `money_approvals.kind` */
    public const string KIND = 'item_failed';

    /** Never paid. */
    public const string FAILED = 'failed';

    /** Marked paid, and it came back to our bank. */
    public const string RETURNED = 'returned';

    public function __construct(
        private PayoutRows $rows,
        private DoctorPayees $doctors,
        private TwoPeople $people,
        private Postings $postings,
        private EndRun $end,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /**
     * @param  self::FAILED|self::RETURNED  $what
     * @param  string  $note  what the bank says, 10 letters or more
     *
     * @throws PaymentProblem own_money, item_moved, waits_already (409)
     * @throws AuthorizationException
     */
    public function ask(User $by, string $itemId, string $what, string $note): MoneyApproval
    {
        return DB::transaction(function () use ($by, $itemId, $what, $note): MoneyApproval {
            $item = $this->rows->lockItem($itemId);
            $payeeId = $this->payee($item);
            $this->people->assertNotOwn($by, $payeeId);
            $this->assertIsPossible($item, $what);

            return $this->people->ask(self::KIND, $item->id, $item->amount_taka, $by, $note, $payeeId, payload: $this->facts($item, $what));
        }, 3);
    }

    /**
     * @throws PaymentProblem nothing_waits, own_money, second_person_same, asker_may_not, item_moved (409)
     * @throws AuthorizationException
     */
    public function decide(User $by, MoneyApproval $asked, bool $agrees): void
    {
        DB::transaction(function () use ($by, $asked, $agrees): void {
            $item = $this->rows->lockItem($asked->subject_id);
            $row = $this->people->decide($asked->id, $by, $agrees);
            if (! $agrees) {
                return;
            }
            $what = $row->payload['what'] ?? null;
            if (! is_string($what) || TwoPeople::hash($row->payload) !== TwoPeople::hash($this->facts($item, $what))) {
                throw new PaymentProblem('nothing_waits');
            }
            $this->assertIsPossible($item, $what);
            $what === self::FAILED ? $this->fail($item, $by) : $this->takeBack($item, $by);
            WithdrawalMoved::afterCommit($item->withdrawal_request_id);
        }, 3);
    }

    private function fail(PayoutItem $item, User $by): void
    {
        $entryId = $this->postings->payoutRefused('payout_item', $item->id, $item->doctor_id, $item->amount_taka, $by->id);
        $item->forceFill(['status' => 'failed', 'journal_entry_id' => $entryId, 'marked_by' => $by->id, 'marked_at' => $this->clock->now()])->save();
        WithdrawalRequest::query()->findOrFail($item->withdrawal_request_id)->forceFill(['status' => 'failed'])->save();
        $this->audit->audit('payout_item.failed', $item, ['status' => 'pending'], ['status' => 'failed', 'doctor_id' => $item->doctor_id, 'amount_taka' => $item->amount_taka]);
        $this->end->whenDone($item->payout_run_id);
    }

    /** The item and its request stay "paid": they were. What came back stands beside it. */
    private function takeBack(PayoutItem $item, User $by): void
    {
        $now = $this->clock->now();
        $entryId = $this->postings->payoutReturned($item->id, $item->doctor_id, $item->amount_taka, $by->id);
        $item->forceFill(['returned_at' => $now, 'return_entry_id' => $entryId])->save();
        $this->audit->audit('payout_item.returned', $item, after: ['returned_at' => $now, 'doctor_id' => $item->doctor_id, 'amount_taka' => $item->amount_taka]);
    }

    private function assertIsPossible(PayoutItem $item, string $what): void
    {
        $isPossible = match ($what) {
            self::FAILED => $item->status === 'pending' && $item->run()->value('status') === 'approved',
            self::RETURNED => $item->status === 'paid' && $item->returned_at === null,
            default => false,
        };
        if (! $isPossible) {
            throw new PaymentProblem('item_moved');
        }
    }

    private function payee(PayoutItem $item): string
    {
        return $this->doctors->of([$item->doctor_id])[$item->doctor_id]->userId;
    }

    /** @return array{what: string, taka: int, reference: string|null} the yes of the second person counts for this and nothing else */
    private function facts(PayoutItem $item, string $what): array
    {
        return ['what' => $what, 'taka' => $item->amount_taka, 'reference' => $item->reference];
    }
}
