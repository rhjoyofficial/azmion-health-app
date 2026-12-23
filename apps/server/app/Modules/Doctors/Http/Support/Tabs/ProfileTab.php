<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Tabs;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\UpdateDoctorIdentity;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Http\Support\Review\ReviewWords;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\SpokenLanguages;
use Illuminate\Http\Request;

/**
 * AD-12, tab "profile" (plan-WP-11 decision 47): who the doctor is, and the change of the public words and photo that waits.
 * The number to call a doctor is never here: it is in the account card, for its own key.
 */
final class ProfileTab implements DoctorTab
{
    public function __construct(
        private readonly CredentialFileAnswer $answer,
        private readonly NotSelfRule $notSelf,
        private readonly SettingsService $settings,
    ) {}

    public function props(Request $request, User $reader, Doctor $doctor): array
    {
        $isOwn = $this->notSelf->isSelf($reader, $doctor->id);
        $canWrite = ! $isOwn && in_array($doctor->status, [DoctorStatus::Approved->value, DoctorStatus::Suspended->value], true);
        $base = "/admin/doctors/{$doctor->id}";

        return [
            'sex' => $doctor->sex,
            'languages' => $doctor->languages ?? [],
            'bioBn' => $doctor->bio_bn,
            'bioEn' => $doctor->bio_en,
            'photoUrl' => $this->photo($reader, $doctor->photo_file_id),
            'qualifications' => ReviewWords::degrees($doctor->id),
            'specialities' => ReviewWords::specialities([$doctor->id])[$doctor->id] ?? [],
            'pendingChange' => $doctor->pending_submitted_at === null ? null : [
                'bioBn' => $doctor->pending_bio_bn,
                'bioEn' => $doctor->pending_bio_en,
                'photoUrl' => $this->photo($reader, $doctor->pending_photo_file_id),
                'submittedAt' => ReviewWords::time($doctor->pending_submitted_at),
                'decideUrl' => $canWrite ? PublicUrl::to("{$base}/profile-change/decision") : null,
            ],
            'choices' => [
                'sexes' => UpdateDoctorIdentity::SEXES,
                'languages' => SpokenLanguages::CODES,
                'specialities' => ReviewWords::specialityChoices(),
                'maxSpecialities' => $this->settings->int('doctors.max_specialities'),
            ],
            'actions' => [
                'saveIdentity' => $canWrite ? PublicUrl::to("{$base}/identity") : null,
                'saveSpecialities' => $canWrite ? PublicUrl::to("{$base}/specialities") : null,
                'correctBmdc' => $canWrite ? ReviewWords::write("{$base}/bmdc") : null,
            ],
        ];
    }

    private function photo(User $reader, ?string $fileId): ?string
    {
        $file = $fileId === null ? null : StoredFile::query()->find($fileId);

        return $file === null ? null : $this->answer->link($reader, $file);
    }
}
