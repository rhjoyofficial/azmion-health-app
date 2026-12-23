<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Schedule;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\ExceptionKind;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Support\CalendarChange;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\WeeklyPlan;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A leave, a break, extra hours or, by staff, a blocked time (plan-WP-11 decisions 32, 35 and 39). An absence is saved even
 * when patients are booked inside it: they keep their time and are in the answer. Extra hours never lie over working hours
 * or over other extra hours, and they are for the main speciality of the doctor unless they name another own one.
 *
 * @phpstan-import-type KeptSlot from ReconcileSlots
 */
final readonly class AddScheduleException
{
    /** So many exceptions that are not over one doctor may have: the page shows them all, and the slot rule reads them all. */
    public const int MAX_COMING = 200;

    public function __construct(private Clock $clock, private WeeklyPlan $plan, private CalendarChange $change, private AuditLogger $audit) {}

    /**
     * @param  array{kind: ExceptionKind, starts_at: CarbonImmutable, ends_at: CarbonImmutable, note: string|null, slot_minutes: int|null, modes: list<string>|null, speciality_id: string|null}  $values
     * @return array{exception: ScheduleException, version: int, kept: list<KeptSlot>, made: int, withdrawn: int}
     *
     * @throws DoctorProblem
     */
    public function handle(string $doctorId, array $values, User $actor, ?string $reason = null): array
    {
        $kind = $values['kind'];
        if ($kind === ExceptionKind::Blocked && ! CalendarChange::isStaff($actor)) {
            throw new DoctorProblem('staff_only', 403, 'kind', 'schedule');
        }

        return DB::transaction(function () use ($doctorId, $values, $kind, $actor, $reason): array {
            CalendarLock::take($doctorId);
            $doctor = $this->change->doctor($doctorId);
            $this->assertMayBeAdded($doctorId, $values);
            $keptBefore = $this->change->keptBefore($doctorId);

            $now = $this->clock->now();
            $exception = ScheduleException::query()->create([
                ...$values, 'doctor_id' => $doctorId, 'kind' => $kind->value, 'created_by' => $actor->id, 'created_at' => $now, 'updated_at' => $now,
            ]);
            if ($kind === ExceptionKind::ExtraHours) {
                $this->plan->assertExtraHoursStandFree($doctorId, 'starts_at');
            }

            $answer = $this->change->finish($doctor, $actor, match ($kind) {
                ExceptionKind::ExtraHours => 'plan_edit',
                ExceptionKind::Blocked => 'blocked',
                // A break is a short leave: the doctor is away.
                default => 'leave',
            }, $keptBefore, $kind === ExceptionKind::ExtraHours ? null : [$values['starts_at'], $values['ends_at']]);

            // The words of the note stay out of the log, even as a hash: it may say why somebody is ill.
            $this->audit->audit('schedule.exception_added', $exception, [], [
                'doctor_id' => $doctorId, 'kind' => $kind->value, 'starts_at' => $values['starts_at'], 'ends_at' => $values['ends_at'],
                'slot_minutes' => $values['slot_minutes'], 'modes' => $values['modes'], 'speciality_id' => $values['speciality_id'],
                'has_note' => $values['note'] !== null,
                'made_count' => $answer['made'], 'withdrawn_count' => $answer['withdrawn'], 'kept_count' => count($answer['kept']),
            ], $reason);

            return ['exception' => $exception, ...$answer];
        }, 3);
    }

    /** @param  array{kind: ExceptionKind, starts_at: CarbonImmutable, ends_at: CarbonImmutable, note: string|null, slot_minutes: int|null, modes: list<string>|null, speciality_id: string|null}  $values */
    private function assertMayBeAdded(string $doctorId, array $values): void
    {
        $now = $this->clock->now();
        if ($values['starts_at'] <= $now) {
            throw new DoctorProblem('starts_in_past', 422, 'starts_at', 'schedule');
        }

        $coming = fn () => ScheduleException::query()->where('doctor_id', $doctorId)->where('ends_at', '>', $now);
        // The same leave twice, from a second click: taking one away would then not give the times back.
        if ($coming()->where('kind', $values['kind']->value)->where('starts_at', $values['starts_at'])->where('ends_at', $values['ends_at'])->exists()) {
            throw new DoctorProblem('already_there', 409, 'starts_at', 'schedule');
        }
        if ($coming()->count() >= self::MAX_COMING) {
            throw new DoctorProblem('too_many', 409, 'form', 'schedule');
        }
        if ($values['kind'] === ExceptionKind::ExtraHours
            && $coming()->where('kind', ExceptionKind::ExtraHours->value)->where('starts_at', '<', $values['ends_at'])->where('ends_at', '>', $values['starts_at'])->exists()) {
            throw new DoctorProblem('overlaps_working_hours', 422, 'starts_at', 'schedule');
        }
        if ($values['speciality_id'] !== null) {
            $this->plan->assertOwnActiveSpeciality($doctorId, $values['speciality_id'], 'speciality_id');
        }
    }
}
