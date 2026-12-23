<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Models\User;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\DoctorNotices;
use App\Modules\Doctors\Support\DoctorProblem;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\ReviewGuard;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Facades\DB;

/**
 * Yes or no to a new bio or photo of a doctor who works here (plan-WP-11 decision 47): the public sees the old ones until
 * then. The change that waits holds the whole wanted text of both bios (an empty one means "no bio"); only a photo that is
 * not there means "the photo stays". The picture that lost is deleted after the commit, so a rolled back decision never
 * leaves a profile without its photo.
 */
final class DecideProfileChange
{
    public function __construct(
        private readonly ReviewGuard $guard,
        private readonly NotSelfRule $notSelf,
        private readonly FileStore $files,
        private readonly AuditLogger $audit,
    ) {}

    /** @throws DoctorProblem|StaleWrite */
    public function handle(User $actor, string $doctorId, bool $accept, ?string $reason, ?string $version): void
    {
        $this->guard->check($actor, PermissionKeys::DOCTOR_APPLICATIONS_DECIDE, stepUp: false);
        // Accepted without a word, or with one for the log; a no always says why.
        $reason = $accept && trim((string) $reason) === '' ? null : ReviewGuard::reason($reason);

        DB::transaction(function () use ($actor, $doctorId, $accept, $reason, $version): void {
            ETag::check('doctors', $doctorId, $version);
            $doctor = Doctor::query()->whereNull('erased_at')->findOrFail($doctorId);
            $this->notSelf->assertNotSelf($actor, $doctorId);
            if ($doctor->pending_submitted_at === null) {
                throw new DoctorProblem('no_profile_change', 409, namespace: 'doctors_admin');
            }

            $newPhoto = $doctor->pending_photo_file_id;
            $lost = $newPhoto === null ? null : ($accept ? $doctor->photo_file_id : $newPhoto);
            $before = ['bio_en' => $doctor->bio_en, 'bio_bn' => $doctor->bio_bn, 'photo_file_id' => $doctor->photo_file_id];
            $doctor->fill([
                ...($accept ? [
                    'bio_en' => self::text($doctor->pending_bio_en), 'bio_bn' => self::text($doctor->pending_bio_bn),
                    'photo_file_id' => $newPhoto ?? $doctor->photo_file_id,
                ] : []),
                'pending_bio_en' => null, 'pending_bio_bn' => null, 'pending_photo_file_id' => null, 'pending_submitted_at' => null,
            ])->save();
            $this->audit->audit('doctor.profile_change_decided', $doctor, $before, [
                'bio_en' => $doctor->bio_en, 'bio_bn' => $doctor->bio_bn, 'photo_file_id' => $doctor->photo_file_id, 'is_accepted' => $accept,
            ], $reason);
            ETag::touch('doctors', $doctorId);

            DoctorNotices::sendAfterCommit($doctor->user_id, 'doctor.profile_change_decided');
            if ($lost !== null && $lost !== $doctor->photo_file_id) {
                DB::afterCommit(function () use ($lost): void {
                    $file = StoredFile::query()->find($lost);
                    if ($file !== null) {
                        $this->files->delete($file, 'profile change decided');
                    }
                });
            }
        }, 3);
    }

    private static function text(?string $bio): ?string
    {
        return trim((string) $bio) === '' ? null : $bio;
    }
}
