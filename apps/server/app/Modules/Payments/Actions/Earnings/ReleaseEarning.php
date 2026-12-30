<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Earnings;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Modules\Payments\Contracts\BookingDebts;
use App\Modules\Payments\Contracts\ConsultEnds;
use App\Modules\Payments\Contracts\EarningHolds;
use App\Modules\Payments\Models\DoctorEarning;
use App\Modules\Payments\Support\Postings;
use Illuminate\Support\Facades\DB;

/**
 * One share goes from "waiting" to "ready to withdraw" (plan-WP-13 decision 37, P13). Its day has come, the consult is still earned, no refund
 * is owed on the booking and nobody holds it. What was taken back before is not released.
 *
 * Lock order: the booking, the share, the books. A refund takes the booking first too, so it finds the share before the release (and takes from
 * 2100) or after it (and takes from 2110), never in between (M11).
 */
final readonly class ReleaseEarning
{
    public function __construct(
        private BookingDebts $bookings,
        private ConsultEnds $ends,
        private EarningHolds $holds,
        private Postings $postings,
        private AuditLogger $audit,
        private Clock $clock,
    ) {}

    /** @return bool false: it waits on, or it was released before */
    public function handle(string $earningId): bool
    {
        $bookingId = DoctorEarning::query()->findOrFail($earningId)->booking_id;

        return DB::transaction(function () use ($earningId, $bookingId): bool {
            if ($bookingId !== null && ! $this->mayGo($bookingId)) {
                return false;
            }
            // Written, not only locked: a row that is only locked does not stop the later one at REPEATABLE READ.
            DoctorEarning::query()->whereKey($earningId)->toBase()->update(['updated_at' => DB::raw('updated_at')]);
            $earning = DoctorEarning::query()->findOrFail($earningId);
            $now = $this->clock->now();
            if ($earning->released_at !== null || $earning->ended_at !== null || $earning->release_at === null || $earning->release_at->greaterThan($now)) {
                return false;
            }

            return $this->release($earning) > 0;
        }, 3);
    }

    /**
     * Only the books and the row. The caller holds the booking and the share, and knows why it may go.
     *
     * @return int what the doctor can withdraw now
     */
    public function release(DoctorEarning $earning): int
    {
        $now = $this->clock->now();
        $left = $earning->share_taka - $earning->clawed_back_taka;
        // Nothing left: the row is closed without an entry, so nobody asks about it again.
        $entryId = $left === 0 ? null : $this->postings->earningsReleased($earning->id, $earning->doctor_id, $left);
        $earning->forceFill(['released_at' => $now, 'released_entry_id' => $entryId])->save();
        $this->audit->audit('doctor_earning.released', $earning, ['released_at' => null], ['released_at' => $now, 'left_taka' => $left, 'doctor_id' => $earning->doctor_id]);

        return $left;
    }

    private function mayGo(string $bookingId): bool
    {
        $debt = $this->bookings->lock($bookingId);

        return $debt !== null && ($debt->refundBp === null || $debt->isSettled)
            && isset($this->ends->of([$bookingId])[$bookingId])
            && ! $this->holds->of($bookingId);
    }
}
