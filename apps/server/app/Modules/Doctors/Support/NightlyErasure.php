<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Actions\Review\EraseDoctorApplication;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Enums\ErasureOutcome;
use App\Modules\Doctors\Models\Doctor;
use Closure;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * What the two night jobs share (plan-WP-11 decisions 11 and 19): doctor by doctor, each in a transaction of its own, so one
 * that fails stops no other. Operations hear once of each application that is still there after its day. Run twice it finds
 * nothing the second time.
 */
final class NightlyErasure
{
    private const int AT_ONCE = 200;

    private const array NONE = ['erased' => 0, 'kept' => 0, 'failed' => 0];

    public function __construct(
        private readonly EraseDoctorApplication $erase,
        private readonly ErasureDay $day,
        private readonly LeftDoctorData $left,
    ) {}

    /** Doctors who left while something stopped the removal of their working data that day. */
    public function removeLeft(string $line): void
    {
        $counts = self::NONE;
        foreach (LeftDoctorData::waiting() as $doctorId) {
            $this->one($doctorId, fn (): ErasureOutcome => $this->left->handle($doctorId), $counts, 'doctor');
        }
        Log::info($line, $counts);
    }

    public function run(string $line, DoctorStatus ...$statuses): void
    {
        $run = (string) Str::uuid7();
        $counts = self::NONE;
        $statuses = array_map(fn (DoctorStatus $status): string => $status->value, array_values($statuses));
        Doctor::query()->whereIn('status', $statuses)->whereNull('erased_at')->chunkById(self::AT_ONCE, function ($doctors) use ($run, &$counts): void {
            foreach ($doctors as $doctor) {
                // A first look without a lock; the one that counts comes under it.
                $this->one($doctor->id, fn (): ErasureOutcome => $this->day->run($doctor, $run) === null
                    ? ErasureOutcome::NotDue
                    : $this->erase->handle($doctor->id, fn (Doctor $now) => $this->day->run($now, $run)), $counts);
            }
        });
        Log::info($line, $counts);
    }

    /**
     * @param  Closure(): ErasureOutcome  $erase
     * @param  array{erased: int, kept: int, failed: int}  $counts
     * @param  'doctor_application'|'doctor'  $what
     */
    private function one(string $doctorId, Closure $erase, array &$counts, string $what = 'doctor_application'): void
    {
        try {
            $outcome = $erase();
        } catch (Throwable $e) {
            report($e);
            $outcome = null;
        }
        if ($outcome === ErasureOutcome::NotDue) {
            return;
        }
        $counts[$outcome === null ? 'failed' : $outcome->value]++;
        if ($outcome === ErasureOutcome::Erased) {
            return;
        }
        try {
            OperationsNotices::notErased($doctorId, $what);
        } catch (Throwable $e) {
            report($e);
        }
    }
}
