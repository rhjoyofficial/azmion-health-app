<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Schedule;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Models\DoctorCalendar;
use App\Modules\Doctors\Support\CalendarChange;
use App\Modules\Doctors\Support\CalendarLock;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\WeeklyPlan;
use Illuminate\Support\Facades\DB;

/**
 * Saves the whole weekly plan of a doctor from one day on (plan-WP-11 decisions 32, 35 and 39), for the doctor and, with a
 * reason, for staff. The version is compared after the calendar lock, so of two saves from one page the second is refused.
 * No consult moves: a time a patient holds or has booked outside the new hours stands and is in the answer.
 *
 * @phpstan-import-type Block from WeeklyPlan
 * @phpstan-import-type CalendarAnswer from CalendarChange
 */
final readonly class SaveWeeklyPlan
{
    public function __construct(private WeeklyPlan $plan, private CalendarChange $change, private AuditLogger $audit) {}

    /**
     * @param  list<Block>  $blocks  checked by the request: marks of 5 minutes, whole consults, no two over each other
     * @param  string|null  $sentVersion  as the page sent it back
     * @return CalendarAnswer
     *
     * @throws StaleWrite|DoctorProblem
     */
    public function handle(string $doctorId, string $effectiveFrom, array $blocks, ?string $sentVersion, User $actor, ?string $reason = null): array
    {
        return DB::transaction(function () use ($doctorId, $effectiveFrom, $blocks, $sentVersion, $actor, $reason): array {
            CalendarLock::check($doctorId, $sentVersion);
            $doctor = $this->change->doctor($doctorId);
            $keptBefore = $this->change->keptBefore($doctorId);
            $before = $this->plan->from($doctorId, $effectiveFrom);

            $this->plan->replaceFrom($doctorId, $effectiveFrom, $blocks);
            $answer = $this->change->finish($doctor, $actor, 'plan_edit', $keptBefore);

            $calendar = DoctorCalendar::query()->findOrFail($doctorId);
            $this->audit->audit('schedule.plan_saved', $calendar, ['blocks' => $before], [
                'effective_from' => $effectiveFrom, 'blocks' => $this->plan->from($doctorId, $effectiveFrom), 'version' => $answer['version'],
                'made_count' => $answer['made'], 'withdrawn_count' => $answer['withdrawn'], 'kept_count' => count($answer['kept']),
            ], $reason);

            return $answer;
        }, 3);
    }
}
