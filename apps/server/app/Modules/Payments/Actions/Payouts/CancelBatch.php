<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Models\User;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Support\PaymentProblem;
use App\Modules\Payments\Support\PayoutRows;
use Illuminate\Support\Facades\DB;

/**
 * A draft is dropped: its requests are approved as before and may go into the next batch. Only a draft. Once a batch is approved the money may be
 * on its way, so nobody takes it back as a whole.
 */
final readonly class CancelBatch
{
    public function __construct(private PayoutRows $rows, private AuditLogger $audit) {}

    /** @throws PaymentProblem batch_moved (409) */
    public function handle(User $by, string $runId): void
    {
        DB::transaction(function () use ($by, $runId): void {
            $requests = $this->rows->lockRequests(PayoutItem::query()->where('payout_run_id', $runId)->pluck('withdrawal_request_id')->all());
            $run = $this->rows->lockRun($runId);
            $items = PayoutItem::query()->where('payout_run_id', $runId)->orderBy('id')->get();
            if ($run->status !== 'draft' || $items->pluck('withdrawal_request_id')->diff($requests->modelKeys())->isNotEmpty()) {
                throw new PaymentProblem('batch_moved');
            }
            foreach ($items as $item) {
                // The rows of the items go, what was in the batch stays readable here.
                $this->audit->audit('payout_item.dropped', $item, ['status' => $item->status],
                    ['payout_run_id' => $run->id, 'withdrawal_request_id' => $item->withdrawal_request_id, 'doctor_id' => $item->doctor_id, 'amount_taka' => $item->amount_taka]);
                $requests->get($item->withdrawal_request_id)?->forceFill(['status' => 'approved', 'payout_item_id' => null])->save();
                $item->delete();
            }
            $was = $run->total_taka;
            $run->forceFill(['status' => 'cancelled', 'total_taka' => 0])->save();
            $this->audit->audit('payout_run.cancelled', $run, ['status' => 'draft', 'total_taka' => $was], ['status' => 'cancelled', 'total_taka' => 0, 'by_user_id' => $by->id]);
        }, 3);
    }
}
