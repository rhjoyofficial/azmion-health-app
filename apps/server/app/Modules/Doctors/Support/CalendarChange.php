<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\ReconcileSlots;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Events\DoctorScheduleClashFound;
use App\Modules\Doctors\Models\Doctor;
use Carbon\CarbonImmutable;

/**
 * What every change of a weekly plan, a leave or an exception has in common (plan-WP-11 decisions 31, 35 and 39): who may
 * still have a calendar, and, after the rows are written, the slots, the new version, the hint about consults that stand
 * outside the hours and the notice to a doctor whose calendar staff changed. The Action owns the transaction and the lock.
 *
 * @phpstan-import-type KeptSlot from ReconcileSlots
 *
 * @phpstan-type CalendarAnswer array{version: int, kept: list<KeptSlot>, made: int, withdrawn: int}
 */
final readonly class CalendarChange
{
    public const string NOTICE = 'doctor.schedule_changed_by_staff';

    public function __construct(private ReconcileSlots $reconcile, private KeptTimes $keptTimes) {}

    /**
     * The doctor, read after the calendar lock: a doctor who left a moment ago has no calendar to change. A suspended one
     * has: the times wait, blocked, for the reinstatement.
     *
     * @throws DoctorProblem 409 `not_practising`
     */
    public function doctor(string $doctorId): Doctor
    {
        $doctor = Doctor::query()->whereKey($doctorId)->firstOrFail();
        if (! in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)) {
            throw new DoctorProblem('not_practising', 409, 'form', 'schedule');
        }

        return $doctor;
    }

    /** @return list<string> the consults outside the hours before the change; read under the lock, before the rows are written */
    public function keptBefore(string $doctorId): array
    {
        return $this->keptTimes->ids($doctorId);
    }

    /**
     * Ends the change. The hint names the consults this change put outside the hours; for an absence also the ones inside it
     * that stood outside the hours already, because now the doctor is away.
     *
     * @param  list<string>  $keptBefore
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}|null  $absence
     * @return CalendarAnswer
     */
    public function finish(Doctor $doctor, User $actor, string $cause, array $keptBefore, ?array $absence = null): array
    {
        $changes = $this->reconcile->handle($doctor->id);
        $version = CalendarLock::raise($doctor->id);

        $clashes = array_filter($changes['kept'], fn (array $slot): bool => ! in_array($slot['id'], $keptBefore, true)
            || ($absence !== null && $slot['starts_at'] < $absence[1] && $slot['ends_at'] > $absence[0]));
        if ($clashes !== []) {
            event(new DoctorScheduleClashFound($doctor->id, $cause, array_values(array_column($clashes, 'id'))));
        }
        if (self::isStaff($actor)) {
            DoctorNotices::sendAfterCommit($doctor->user_id, self::NOTICE);
        }

        return ['version' => $version, 'kept' => $changes['kept'], 'made' => $changes['made'] + $changes['reopened'], 'withdrawn' => $changes['withdrawn']];
    }

    public static function isStaff(User $actor): bool
    {
        return $actor->account_kind === 'staff';
    }
}
