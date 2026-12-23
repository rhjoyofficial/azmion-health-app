<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Jobs;

use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

/**
 * Brings one doctor's slots up to date (plan-WP-11 decision 37): the night run queues one per approved doctor, the first fee
 * of a speciality one per doctor it touches. Running it twice changes nothing.
 *
 * At most one waits per doctor. The mark is given back when the job STARTS, not when it ends: a fee saved while the job is
 * already reading must get a run of its own. The calendar lock keeps two runs of one doctor apart.
 */
final class ReconcileDoctorSlotsJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> spec/01 section 7 */
    public array $backoff = [60, 300, 900];

    /** Seconds after which a lost mark no longer keeps the doctor's next job away. */
    public int $uniqueFor = 600;

    public function __construct(public readonly string $doctorId) {}

    /**
     * Queues the job for these doctors once the open transaction has committed. The way to queue it from an Action: queued
     * earlier, it could run before the commit, or be dropped for a waiting one that does.
     *
     * @param  list<string>  $doctorIds
     */
    public static function queueFor(array $doctorIds): void
    {
        DB::afterCommit(function () use ($doctorIds): void {
            foreach ($doctorIds as $doctorId) {
                self::dispatch($doctorId);
            }
        });
    }

    public function uniqueId(): string
    {
        return $this->doctorId;
    }

    public function handle(ReconcileSlots $reconcile): void
    {
        DB::transaction(function () use ($reconcile): void {
            // A sample doctor may be gone by the time the job runs.
            if (DB::table('doctors')->where('id', $this->doctorId)->exists()) {
                $reconcile->handle($this->doctorId);
            }
        }, 3);
    }
}
