<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Controllers\Review;

use App\Core\Http\ETag;
use App\Core\Http\PublicUrl;
use App\Modules\Doctors\Actions\Review\ChangeDoctorPhone;
use App\Modules\Doctors\Actions\Review\FindDoctorByPhone;
use App\Modules\Doctors\Actions\Review\ResetDoctorSecondStep;
use App\Modules\Doctors\Actions\Review\UnlockDoctorLogin;
use App\Modules\Doctors\Http\Requests\Review\ChangeDoctorPhoneRequest;
use App\Modules\Doctors\Http\Requests\Review\FindDoctorRequest;
use App\Modules\Doctors\Http\Requests\Review\ResetDoctorSecondStepRequest;
use App\Modules\Doctors\Http\Requests\Review\UnlockDoctorLoginRequest;
use App\Modules\Doctors\Http\Support\Review\ReviewAnswer;
use Illuminate\Http\RedirectResponse;

/** AD-12, the card "account": the login of a doctor who lost the SIM or the PIN, or whose login was locked (plan-WP-11 decision 50). */
final class DoctorAccountController
{
    public function find(FindDoctorRequest $request, FindDoctorByPhone $find): RedirectResponse
    {
        $doctor = $find->handle(ReviewAnswer::reader($request), (string) $request->text('phone'), (string) $request->text('reason'));

        return new RedirectResponse(PublicUrl::to("/admin/doctors/{$doctor}"), 303);
    }

    public function phone(ChangeDoctorPhoneRequest $request, string $doctor, ChangeDoctorPhone $change): RedirectResponse
    {
        $isPaired = $change->handle(ReviewAnswer::reader($request), $doctor, (string) $request->text('phone'), (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}", $isPaired ? 'phone_changed_paired' : 'phone_changed');
    }

    public function resetSecondStep(ResetDoctorSecondStepRequest $request, string $doctor, ResetDoctorSecondStep $reset): RedirectResponse
    {
        $isPaired = $reset->handle(ReviewAnswer::reader($request), $doctor, (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}", $isPaired ? 'second_step_reset_paired' : 'second_step_reset');
    }

    public function unlock(UnlockDoctorLoginRequest $request, string $doctor, UnlockDoctorLogin $unlock): RedirectResponse
    {
        $unlock->handle(ReviewAnswer::reader($request), $doctor, (string) $request->text('reason'), ETag::sent($request));

        return ReviewAnswer::done("/admin/doctors/{$doctor}", 'login_unlocked');
    }
}
