<?php

declare(strict_types=1);

namespace App\Modules\Payments\Support;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Models\PayoutItem;
use App\Modules\Payments\Models\PayoutRun;

/** A batch is over with its last item, whether that was paid or failed. The caller holds the row of the batch. */
final readonly class EndRun
{
    public function __construct(private AuditLogger $audit, private Clock $clock) {}

    public function whenDone(string $runId): void
    {
        if (PayoutItem::query()->where('payout_run_id', $runId)->where('status', 'pending')->exists()) {
            return;
        }
        $run = PayoutRun::query()->findOrFail($runId);
        $run->forceFill(['status' => 'paid', 'paid_at' => $this->clock->now()])->save();
        $this->audit->audit('payout_run.done', $run, ['status' => 'approved'], ['status' => 'paid', 'total_taka' => $run->total_taka]);
    }
}
