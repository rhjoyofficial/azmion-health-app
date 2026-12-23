<?php

declare(strict_types=1);

namespace App\Modules\Payments\Actions\Fees;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Foundation\Support\AuthProblem;
use App\Modules\Payments\Models\FeeSchedule;
use App\Modules\Payments\Support\FeeDeskGuard;
use App\Modules\Payments\Support\FeeKey;
use App\Modules\Payments\Support\FeeRows;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * Takes back a price that has not started (plan-WP-11 decision 26): its row goes, and the price before it runs on without an
 * end. A price that has started is history and is only ever followed by another one.
 */
final class WithdrawFutureFee
{
    public function __construct(
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
        private readonly FeeRows $rows,
        private readonly FeeDeskGuard $desk,
    ) {}

    /**
     * @throws AuthProblem step_up_required
     * @throws DoctorProblem own_record, fee_already_started, fee_just_changed
     * @throws ModelNotFoundException<FeeSchedule>
     */
    public function handle(User $actor, string $feeId, string $reason): void
    {
        $this->desk->assertFresh();
        DB::transaction(function () use ($actor, $feeId, $reason): void {
            // Its key never changes, so it may be read before the locks.
            $fee = FeeSchedule::query()->findOrFail($feeId);
            $key = new FeeKey($fee->speciality_id, $fee->booking_kind, $fee->mode, $fee->doctor_id);
            if ($key->doctorId !== null) {
                FeeRows::lockDoctor($key->doctorId);
                $this->desk->assertNotOwn($actor, $key->doctorId);
            }
            $this->rows->lockKey($key);

            $now = $this->clock->now();
            $fee = FeeSchedule::query()->find($feeId) ?? throw new DoctorProblem('fee_just_changed', 409, namespace: 'fees');
            if ($fee->valid_from <= $now) {
                throw new DoctorProblem('fee_already_started', 409, namespace: 'fees');
            }

            $start = FeeRows::text($fee->valid_from);
            DB::table('fee_schedules')->where('id', $fee->id)->delete();
            DB::update('UPDATE fee_schedules SET valid_to = NULL, updated_at = ?::timestamptz
                WHERE speciality_id = ?::uuid AND booking_kind = ? AND mode = ? AND doctor_id IS NOT DISTINCT FROM ?::uuid AND valid_to = ?::timestamptz',
                [FeeRows::text($now), $key->specialityId, $key->bookingKind, $key->mode, $key->doctorId, $start]);
            $this->audit->audit('fee_schedule.future_withdrawn', $fee, [
                'fee_taka' => $fee->fee_taka, 'speciality_id' => $key->specialityId, 'doctor_id' => $key->doctorId,
                'booking_kind' => $key->bookingKind, 'mode' => $key->mode, 'valid_from' => $start,
            ], [], $reason);
        }, 3);
    }
}
