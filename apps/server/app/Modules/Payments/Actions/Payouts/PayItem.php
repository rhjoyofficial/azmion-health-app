<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Events\WithdrawalMoved;
use App\Modules\Payments\Models\WithdrawalRequest;
use App\Modules\Payments\Support\EndRun;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutRows;
use App\Modules\Payments\Support\Postings;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;

/**
 * The bank has paid one item of an approved batch: written down with its reference (plan-WP-13 decision 40, P14). It is a fact and no decision, so
 * a hold that came after the approval does not refuse it; the page says that there is one.
 */
final readonly class PayItem
{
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
     * @param  string  $reference  the number of the transfer, as the bank or bKash gives it
     *
     * @throws PaymentProblem own_money, item_moved (409); reference_missing (422)
     */
    public function handle(User $by, string $itemId, string $reference): void
    {
        $reference = trim($reference);
        if ($reference === '') {
            throw new PaymentProblem('reference_missing', 422, 'reference');
        }
        DB::transaction(function () use ($by, $itemId, $reference): void {
            $item = $this->rows->lockItem($itemId);
            $this->people->assertNotOwn($by, $this->doctors->of([$item->doctor_id])[$item->doctor_id]->userId);
            if ($item->status !== 'pending' || $item->run()->value('status') !== 'approved') {
                throw new PaymentProblem('item_moved');
            }
            $entryId = $this->postings->payoutPaid($item->id, $item->doctor_id, $item->amount_taka, $by->id);
            $item->forceFill(['status' => 'paid', 'reference' => $reference, 'journal_entry_id' => $entryId, 'marked_by' => $by->id, 'marked_at' => $this->clock->now()])->save();
            WithdrawalRequest::query()->findOrFail($item->withdrawal_request_id)->forceFill(['status' => 'paid'])->save();
            $this->audit->audit('payout_item.paid', $item, ['status' => 'pending'], ['status' => 'paid', 'doctor_id' => $item->doctor_id, 'amount_taka' => $item->amount_taka, 'reference' => $reference]);
            $this->end->whenDone($item->payout_run_id);
            WithdrawalMoved::afterCommit($item->withdrawal_request_id);
        }, 3);
    }
}
