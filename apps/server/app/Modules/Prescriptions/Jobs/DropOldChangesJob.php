<?php

declare(strict_types=1);

namespace App\Modules\Prescriptions\Jobs;

use App\Core\Audit\AuditLogger;
use App\Core\Queues\QueueName;
use App\Core\Time\Clock;
use App\Modules\Prescriptions\Actions\Drafts\DropDraft;
use App\Modules\Prescriptions\Models\PrescriptionVersion;
use App\Modules\Prescriptions\Support\RxLocks;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Every hour: a change of a signed prescription that nobody signed is deleted a day after the last word (plan-WP-17 decision 26). The
 * signed version was valid all the time and stays so. The first draft of a consult is never touched: it is the doctor's work.
 */
final class DropOldChangesJob implements ShouldQueue
{
    use Queueable;

    private const int HOURS = 24;

    private const int AT_ONCE = 500;

    public int $timeout = 300;

    public function __construct()
    {
        $this->onQueue(QueueName::Maintenance);
    }

    public function handle(RxLocks $locks, DropDraft $drafts, AuditLogger $audit, Clock $clock): void
    {
        $old = $clock->now()->subHours(self::HOURS);
        $changes = PrescriptionVersion::query()->where('status', 'draft')->where('version_no', '>', 1)->where('updated_at', '<=', $old->format('Y-m-d H:i:s.uP'))
            ->orderBy('updated_at')->limit(self::AT_ONCE)->with('prescription:id,person_id,consult_id')->get();
        foreach ($changes as $change) {
            try {
                DB::transaction(function () use ($change, $old, $locks, $drafts, $audit): void {
                    $locks->person($change->prescription->person_id);
                    $locks->consult($change->prescription->consult_id);
                    $prescription = $locks->prescription($change->prescription_id);
                    // Asked again behind the locks: the doctor may be back at it, or has signed it.
                    $still = $prescription->versions->firstWhere('id', $change->id);
                    if ($still === null || $still->status !== 'draft' || $still->updated_at->greaterThan($old) || $prescription->status === 'draft') {
                        return;
                    }
                    $audit->audit('prescription.change_dropped', $still, ['status' => 'draft', 'version_no' => $still->version_no]);
                    $drafts->handle($prescription);
                }, 3);
            } catch (Throwable $fault) {
                report($fault);
            }
        }
    }
}
