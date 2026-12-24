<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Events\DoctorStatusChanged;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;

/**
 * "I am looking at this one" (plan-WP-11 decision 20): the application moves to `under_review` and the queue shows who
 * pressed the button. It is a courtesy between colleagues and no lock: anybody with the key may still decide.
 */
final class StartReview
{
    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $reviewer, string $doctorId, ?string $version): void
    {
        $this->guard->check($reviewer, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, stepUp: false);

        DB::transaction(function () use ($reviewer, $doctorId, $version): void {
            ETag::check('doctors', $doctorId, $version);
            $this->guard->stillHolds($reviewer, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
            $doctor = Doctor::query()->whereNull('erased_at')->where('status', '<>', DoctorStatus::Draft->value)->findOrFail($doctorId);
            $this->notSelf->assertNotSelf($reviewer, $doctorId);
            if ($doctor->status !== DoctorStatus::Applied->value) {
                throw new DoctorProblem('application_not_waiting', 409, namespace: 'doctors_admin');
            }

            $doctor->transitionTo(DoctorStatus::UnderReview, null, $reviewer);
            $this->audit->audit('doctor.status_changed', $doctor, ['status' => DoctorStatus::Applied->value], ['status' => $doctor->status]);
            ETag::touch('doctors', $doctorId);
            event(new DoctorStatusChanged($doctorId, DoctorStatus::Applied->value, $doctor->status));
        }, 3);
    }
}
