<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Schedule;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Policies\SchedulePolicy;
use App\Modules\Doctors\Support\CalendarChange;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorProblem;
use Illuminate\Support\Facades\DB;

/**
 * Takes a leave, a break, extra hours or a block away (plan-WP-11 decisions 35 and 39): the times inside come back, or, for
 * extra hours, go. What is over stays as it was, and only staff lift what staff blocked. The row is read under the lock and
 * through its doctor, so an id of another doctor is not found.
 *
 * @phpstan-import-type CalendarAnswer from CalendarChange
 */
final readonly class RemoveScheduleException
{
    public function __construct(private Clock $clock, private CalendarChange $change, private AuditLogger $audit) {}

    /**
     * @return CalendarAnswer
     *
     * @throws DoctorProblem 409 `not_removable`
     */
    public function handle(string $doctorId, string $exceptionId, User $actor, ?string $reason = null): array
    {
        return DB::transaction(function () use ($doctorId, $exceptionId, $actor, $reason): array {
            CalendarLock::take($doctorId);
            $doctor = $this->change->doctor($doctorId);
            $exception = ScheduleException::query()->where('doctor_id', $doctorId)->whereKey($exceptionId)->firstOrFail();
            if (! SchedulePolicy::mayRemove(CalendarChange::isStaff($actor), $exception->kind, $exception->ends_at, $this->clock->now())) {
                throw new DoctorProblem('not_removable', 409, 'form', 'schedule');
            }
            $keptBefore = $this->change->keptBefore($doctorId);

            $exception->delete();
            $answer = $this->change->finish($doctor, $actor, 'plan_edit', $keptBefore);

            $this->audit->audit('schedule.exception_removed', $exception, [
                'doctor_id' => $doctorId, 'kind' => $exception->kind, 'starts_at' => $exception->starts_at, 'ends_at' => $exception->ends_at,
                'slot_minutes' => $exception->slot_minutes, 'modes' => $exception->modes, 'speciality_id' => $exception->speciality_id,
                'has_note' => $exception->note !== null,
            ], ['made_count' => $answer['made'], 'withdrawn_count' => $answer['withdrawn'], 'kept_count' => count($answer['kept'])], $reason);

            return $answer;
        }, 3);
    }
}
