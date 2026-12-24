<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Schedule;

use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\RemoveScheduleException;
use App\Modules\Doctors\Actions\Schedule\SaveWeeklyPlan;
use App\Modules\Doctors\Http\Requests\Schedule\AddExceptionRequest;
use App\Modules\Doctors\Http\Requests\Schedule\RemoveExceptionRequest;
use App\Modules\Doctors\Http\Requests\Schedule\WeeklyPlanRequest;
use App\Modules\Doctors\Http\Support\CalendarToast;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The tab `schedule` of AD-12: staff change the calendar of a doctor with the same Actions, a reason and a notice to the
 * doctor (plan-WP-11 decision 39). The tab itself is shown by the doctor page, which asks Http\Support\WeeklyPlanProps.
 */
final class AdminScheduleController
{
    public function update(WeeklyPlanRequest $request, Doctor $doctor, SaveWeeklyPlan $save): RedirectResponse
    {
        $answer = $save->handle($doctor->id, $request->effectiveFrom(), $request->blocks(), $request->sentVersion(), self::user($request), $request->reason());

        return CalendarToast::back('schedule.toast.plan_saved', count($answer['kept']));
    }

    public function addException(AddExceptionRequest $request, Doctor $doctor, AddScheduleException $add): RedirectResponse
    {
        $answer = $add->handle($doctor->id, $request->values(), self::user($request), $request->reason());

        return CalendarToast::back('schedule.toast.exception_added', count($answer['kept']));
    }

    public function removeException(RemoveExceptionRequest $request, Doctor $doctor, ScheduleException $exception, RemoveScheduleException $remove): RedirectResponse
    {
        $answer = $remove->handle($doctor->id, $exception->id, self::user($request), $request->reason());

        return CalendarToast::back('schedule.toast.exception_removed', count($answer['kept']));
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
