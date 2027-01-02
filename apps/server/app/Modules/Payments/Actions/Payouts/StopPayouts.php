<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Payouts;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Payments\Contracts\DoctorPayees;
use App\Modules\Payments\Models\PayoutHold;
use App\Modules\Payments\Support\TwoPeople;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * No batch takes money of this doctor any more until two people let it go on (plan-WP-13, `payout_holds`). The system does it when number and
 * second step of the login were both changed (RT-05), one person of finance does it by hand. To stop is always quick, to go on is not.
 */
final readonly class StopPayouts
{
    public function __construct(private DoctorPayees $doctors, private TwoPeople $people, private AuditLogger $audit, private Clock $clock) {}

    /** @param string $note why, for the log of who did what */
    public function byHand(User $by, string $doctorId, string $note): void
    {
        $this->open($doctorId, PayoutHold::BY_HAND, $by, $note);
    }

    public function afterRecovery(string $doctorId): void
    {
        $this->open($doctorId, PayoutHold::RECOVERY, null, null);
    }

    private function open(string $doctorId, string $reason, ?User $by, ?string $note): void
    {
        DB::transaction(function () use ($doctorId, $reason, $by, $note): void {
            // The same row that a batch holds: it is made before this or sees it (M14).
            $doctor = $this->doctors->lock([$doctorId])[$doctorId] ?? throw new NotFoundHttpException;
            if ($by !== null) {
                $this->people->assertNotOwn($by, $doctor->userId);
            }
            if (PayoutHold::query()->where('doctor_id', $doctorId)->where('reason', $reason)->whereNull('lifted_at')->exists()) {
                return;
            }
            $hold = PayoutHold::query()->create(['doctor_id' => $doctorId, 'reason' => $reason, 'opened_at' => $this->clock->now(), 'opened_by' => $by?->id]);
            $this->audit->audit('payout_hold.opened', $hold, after: ['doctor_id' => $doctorId, 'kind' => $reason], reason: $note);
        }, 3);
    }
}
