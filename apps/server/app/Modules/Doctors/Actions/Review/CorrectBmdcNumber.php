<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Sample\SampleMode;
use App\Core\Sample\SampleModeRefusal;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\BmdcNumber;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\RegistrationNumber;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use App\Modules\Foundation\Support\StaffBmdcReader;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * A BMDC number that was typed wrong and seen only after the approval (plan-WP-11 decision 47 and the route table). The
 * number is what the public checks a doctor by, so it takes the key, a fresh confirmation and a reason, and another working
 * doctor's number is refused by the database, however it is written. Two people who correct one doctor meet on the version.
 */
final class CorrectBmdcNumber
{
    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly StaffBmdcReader $staff,
        private readonly SampleMode $sample,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @return bool the accepted registration shows this number, or none; false: it must be renewed or checked again
     *
     * @throws DoctorProblem|StaleWrite
     */
    public function handle(User $actor, string $doctorId, string $typed, string $reason, ?string $version): bool
    {
        $this->guard->check($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
        $reason = ReviewGuard::reason($reason);
        $number = BmdcNumber::tryFrom($typed) ?? throw new DoctorProblem('bmdc_number_wrong', 422, 'bmdc_number', 'doctors_admin');

        try {
            return DB::transaction(function () use ($actor, $doctorId, $number, $reason, $version): bool {
                ETag::check('doctors', $doctorId, $version);
                $doctor = Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
                $this->guard->stillHolds($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);
                $this->notSelf->assertNotSelf($actor, $doctorId);
                // The number may also not become the reader's own: that would hide who this record belongs to.
                if ($this->staff->keyFor($actor) === $number->key()) {
                    throw new DoctorProblem('own_record', 403);
                }
                if (! in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true)) {
                    throw new DoctorProblem('doctor_not_approved', 409, namespace: 'doctors_admin');
                }
                try {
                    $this->sample->assertBmdcAllowed($number->value, $doctor->is_sample);
                } catch (SampleModeRefusal) {
                    throw new DoctorProblem('bmdc_sample_only', 422, 'bmdc_number', 'doctors_admin');
                }
                $before = $doctor->bmdc_number;
                if ($before !== $number->value) {
                    $doctor->update(['bmdc_number' => $number->value]);
                    $this->audit->audit('doctor.bmdc_corrected', $doctor, ['bmdc_number' => $before], ['bmdc_number' => $number->value], $reason);
                    ETag::touch('doctors', $doctorId);
                }

                return ! RegistrationNumber::differs($doctor);
            }, 3);
        } catch (UniqueConstraintViolationException $e) {
            throw str_contains($e->getMessage(), 'doctors_bmdc_number_key_unique')
                ? new DoctorProblem('bmdc_number_in_use', 409, 'bmdc_number', 'doctors_admin')
                : $e;
        }
    }
}
