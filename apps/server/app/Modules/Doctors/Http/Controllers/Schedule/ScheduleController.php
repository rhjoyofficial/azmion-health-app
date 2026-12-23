<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Schedule;

use App\Core\Http\PublicUrl;
use App\Models\User;
use App\Modules\Doctors\Actions\Schedule\AddScheduleException;
use App\Modules\Doctors\Actions\Schedule\PreviewWeeklyPlan;
use App\Modules\Doctors\Actions\Schedule\RemoveScheduleException;
use App\Modules\Doctors\Actions\Schedule\SaveWeeklyPlan;
use App\Modules\Doctors\Http\Requests\Schedule\AddExceptionRequest;
use App\Modules\Doctors\Http\Requests\Schedule\RemoveExceptionRequest;
use App\Modules\Doctors\Http\Requests\Schedule\WeeklyPlanRequest;
use App\Modules\Doctors\Http\Support\CalendarToast;
use App\Modules\Doctors\Http\Support\WeeklyPlanProps;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\ScheduleException;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorRows;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response;

/**
 * DC-17, the doctor's own weekly schedule and days off (plan-WP-11 decisions 32 and 35, the route table). There is no id of
 * a doctor in any address here: the calendar is the one of the login.
 */
final class ScheduleController
{
    public const string PATH = '/console/schedule';

    public function index(Request $request, WeeklyPlanProps $props, DoctorConsentStatus $consent): Response
    {
        [$user, $doctor] = [self::user($request), self::ownDoctor($request)];
        $isConsentDue = $consent->currentVersion() !== null && ! $consent->isCurrent($doctor->id);
        // The page of the consent is group A's; without it there is nothing to open.
        $consentPage = Route::getRoutes()->getByName('console.consent.doctor');

        return Inertia::render('console/schedule/index', [
            'consentDueUrl' => $isConsentDue && $consentPage !== null ? PublicUrl::to('/'.$consentPage->uri()) : null,
            'plan' => $props->plan($doctor, $user, self::PATH),
            'actions' => [
                'preview' => PublicUrl::to(self::PATH.'/preview'),
                'save' => PublicUrl::to(self::PATH),
                'addException' => PublicUrl::to(self::PATH.'/exceptions'),
            ],
        ]);
    }

    /** `SchedulePreviewAnswer`; nothing is saved. */
    public function preview(WeeklyPlanRequest $request, PreviewWeeklyPlan $preview): JsonResponse
    {
        $changes = $preview->handle(self::ownDoctor($request)->id, $request->effectiveFrom(), $request->blocks());

        return new JsonResponse([
            'timesRemoved' => $changes['removed'], 'timesAdded' => $changes['added'], 'keptConsults' => WeeklyPlanProps::kept($changes['kept']),
        ]);
    }

    public function update(WeeklyPlanRequest $request, SaveWeeklyPlan $save): RedirectResponse
    {
        $answer = $save->handle(self::ownDoctor($request)->id, $request->effectiveFrom(), $request->blocks(), $request->sentVersion(), self::user($request));

        return CalendarToast::back('schedule.toast.plan_saved', count($answer['kept']));
    }

    public function addException(AddExceptionRequest $request, AddScheduleException $add): RedirectResponse
    {
        $answer = $add->handle(self::ownDoctor($request)->id, $request->values(), self::user($request));

        return CalendarToast::back('schedule.toast.exception_added', count($answer['kept']));
    }

    public function removeException(RemoveExceptionRequest $request, ScheduleException $exception, RemoveScheduleException $remove): RedirectResponse
    {
        $answer = $remove->handle(self::ownDoctor($request)->id, $exception->id, self::user($request));

        return CalendarToast::back('schedule.toast.exception_removed', count($answer['kept']));
    }

    private static function ownDoctor(Request $request): Doctor
    {
        return Doctor::query()->whereIn('id', DoctorRows::ownIds(self::user($request)))->firstOrFail();
    }

    private static function user(Request $request): User
    {
        $user = $request->user();

        return $user instanceof User ? $user : abort(401);
    }
}
