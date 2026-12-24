<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Application;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Events\DoctorApplicationSubmitted;
use App\Modules\Doctors\Support\ApplicationIncomplete;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Doctors\Support\RequiredDocuments;
use App\Modules\Doctors\Support\ReviewerNotices;
use Illuminate\Support\Facades\DB;

/**
 * Sends the application, the first time or again (plan-WP-11 decisions 9, 11 and 20). Everything is one transaction on the
 * locked `doctors` row: the parts are there, the consent row, the move to `applied`, and an exception a reviewer made for an
 * earlier rejection is spent. A second press finds the application sent and answers 409.
 */
final class SubmitApplication
{
    public function __construct(
        private readonly OwnDoctor $own,
        private readonly RequiredDocuments $required,
        private readonly RecordDoctorConsent $consent,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @throws DoctorProblem 409 `application_closed`, 422 `doctor_consent_required`
     * @throws ApplicationIncomplete 422, one line for each missing part
     */
    public function handle(User $user, int $consentVersion): void
    {
        DB::transaction(function () use ($user, $consentVersion): void {
            $doctor = $this->own->lockApplication($user);
            $hasSpeciality = DB::table('doctor_specialities as l')->join('specialities as s', 's.id', '=', 'l.speciality_id')
                ->where('l.doctor_id', $doctor->id)->where('l.is_primary', true)->where('s.is_active', true)->exists();
            $missing = $this->required->missingForSubmit($doctor->id);
            if (! $hasSpeciality || $missing->isNotEmpty()) {
                throw new ApplicationIncomplete($hasSpeciality, $missing);
            }

            $this->consent->withApplication($doctor, $user, $consentVersion);

            $before = ['status' => $doctor->status, 'submitted_at' => $doctor->submitted_at,
                'reapply_allowed_from' => $doctor->reapply_allowed_from, 'erase_after' => $doctor->erase_after];
            $doctor->fill([
                'submitted_at' => $this->clock->now(),
                // The four belong to one rejection; the database refuses them in any other status.
                'reapply_allowed_from' => null, 'erase_after' => null,
                'retention_override_by' => null, 'retention_override_reason' => null,
            ])->transitionTo(DoctorStatus::Applied, actor: $user);
            $this->audit->audit('doctor.application_submitted', $doctor, $before,
                ['status' => $doctor->status, 'submitted_at' => $doctor->submitted_at, 'reapply_allowed_from' => null, 'erase_after' => null]);

            event(new DoctorApplicationSubmitted($doctor->id));
            DoctorNotices::sendAfterCommit($user->id, 'doctor.application_received');
            ReviewerNotices::application();
        }, 3);
    }
}
