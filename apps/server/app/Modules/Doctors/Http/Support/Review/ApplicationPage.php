<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Core\Files\Models\StoredFile;
use App\Core\Http\PublicUrl;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Core\Time\DhakaTime;
use App\Models\User;
use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Http\Support\CredentialFileAnswer;
use App\Modules\Doctors\Models\Doctor;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Doctors\Support\ApprovalChecklist;
use App\Modules\Doctors\Support\ApprovalRound;
use App\Modules\Doctors\Support\CredentialChoice;
use App\Modules\Doctors\Support\DoctorConsentStatus;
use App\Modules\Doctors\Support\DoctorRows;
use App\Modules\Doctors\Support\ErasureHold;
use App\Modules\Doctors\Support\NotSelfRule;
use App\Modules\Doctors\Support\NumberClash;
use App\Modules\Doctors\Support\RejectionDays;
use App\Modules\Foundation\Support\PermissionKeys;
use Illuminate\Support\Arr;

/**
 * AD-11: everything a reviewer needs to judge one application, and no byte of a document (plan-WP-11 decisions 11, 20, 21).
 * The contact phone is never here. When the application is the reader's own, the page shows what the reader sent and
 * nothing of what the colleagues did with it (R9, M1), and every button is gone.
 */
final class ApplicationPage
{
    public function __construct(
        private readonly NotSelfRule $notSelf,
        private readonly SettingsService $settings,
        private readonly CredentialFileAnswer $answer,
        private readonly CredentialRows $credentials,
        private readonly ApprovalChecklist $checklist,
        private readonly DoctorConsentStatus $consent,
        private readonly ErasureHold $hold,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  string  $version  of the row, read BEFORE the row and its documents: a page may carry an older version than what it
     *                           shows (its save is refused), never a newer one (it would accept what nobody saw)
     * @return array<string, mixed> `DoctorApplicationPageProps`
     */
    public function props(User $reader, Doctor $doctor, string $version): array
    {
        $isOwn = $this->notSelf->isSelf($reader, $doctor->id);
        $base = "/admin/doctor-applications/{$doctor->id}";
        $canDecide = ! $isOwn && in_array($doctor->status, DecideApplication::OPEN, true);
        $photo = $doctor->photo_file_id === null ? null : StoredFile::query()->find($doctor->photo_file_id);

        return [
            'version' => $version,
            'status' => $doctor->status,
            'submittedAt' => ReviewWords::time($doctor->submitted_at),
            'reviewerName' => $isOwn ? null : (ApplicationQueue::reviewers([$doctor->id])[$doctor->id] ?? null),
            'hasNumberClash' => ! $isOwn && NumberClash::among([$doctor->id]) !== [],
            'applicant' => [
                'fullName' => $doctor->full_name,
                'title' => $doctor->title,
                'bmdcNumber' => $doctor->bmdc_number,
                'sex' => $doctor->sex,
                'languages' => $doctor->languages ?? [],
                'bioBn' => $doctor->bio_bn,
                'bioEn' => $doctor->bio_en,
                'photoUrl' => $photo === null ? null : $this->answer->link($reader, $photo),
                'isSample' => $doctor->is_sample,
            ],
            'qualifications' => ReviewWords::degrees($doctor->id),
            'specialities' => ReviewWords::specialities([$doctor->id])[$doctor->id] ?? [],
            'credentials' => $this->credentials->of($reader, $doctor, $isOwn),
            'missingDocuments' => $this->credentials->missing($doctor),
            'isConsentCurrent' => $this->consent->isCurrent($doctor->id),
            'checklist' => $this->checklist->forPage(),
            'reviews' => $isOwn ? [] : ReviewRows::of($doctor->id),
            'secondApproval' => $canDecide ? $this->secondApproval($reader, $doctor) : null,
            'isOwnApplication' => $isOwn,
            'retention' => $isOwn ? null : $this->retention($doctor, $base),
            'actions' => [
                'startReview' => $canDecide && $doctor->status === DoctorStatus::Applied->value ? PublicUrl::to("{$base}/start-review") : null,
                'decide' => $canDecide ? ReviewWords::write("{$base}/decision") : null,
                // The two keys of AccountCard, which stands on that page and does the reset (decisions 4 and 50).
                'resetSecondStep' => ! $isOwn && DoctorRows::staffHolds($reader, PermissionKeys::SECOND_STEP_RESET, PermissionKeys::ROLES_MANAGE)
                    ? PublicUrl::to("/admin/doctors/{$doctor->id}") : null,
                'back' => PublicUrl::to('/admin/doctor-applications'),
            ],
        ];
    }

    /**
     * Who approved first, and what that person typed for each document that still waits: it counts where the second one leaves a
     * document out, so the second one must see it.
     *
     * @return array{firstApprovedBy: string|null, isFirstApprover: bool, firstChoices: list<array<string, string|null>>}|null
     */
    private function secondApproval(User $reader, Doctor $doctor): ?array
    {
        if ($this->settings->fresh('doctors.approval.second_approver') !== true) {
            return null;
        }
        $earlier = ApprovalRound::of($doctor->id);
        $first = $earlier[0]->reviewer_id ?? null;
        $choices = ApprovalRound::choices($earlier, $doctor->id);
        $given = DoctorCredential::query()->whereKey(array_keys($choices))->get()->keyBy('id');

        return [
            'firstApprovedBy' => $first === null ? null : (ReviewWords::people([$first])[$first] ?? null),
            'isFirstApprover' => $first === $reader->id,
            'firstChoices' => array_values(Arr::map($choices, fn (CredentialChoice $choice, string $id): array => [
                'credentialId' => $id,
                'decision' => $choice->isVerified ? 'verified' : 'rejected',
                // A day left out is the one the doctor gave, as the decision takes it.
                'issuedOn' => $choice->isVerified ? $choice->issuedOn ?? ReviewWords::day($given->get($id)?->issued_on) : null,
                'expiresOn' => $choice->isVerified ? $choice->expiresOn ?? ReviewWords::day($given->get($id)?->expires_on) : null,
            ])),
        ];
    }

    /** @return array<string, mixed>|null */
    private function retention(Doctor $doctor, string $base): ?array
    {
        $days = RejectionDays::of($doctor->id, $this->settings);
        if ($days === null) {
            return null;
        }
        $by = $doctor->retention_override_by;

        return [
            'rejectedAt' => ReviewWords::time($days->rejectedAt),
            'reapplyFrom' => ReviewWords::time($days->reapplyFrom),
            'eraseAfter' => ReviewWords::time($days->eraseAfter),
            'latestEraseAfter' => ReviewWords::time($days->latestEraseAfter),
            'notErasedYet' => $this->isOverdue($doctor, $days),
            'changed' => $by === null ? null : ['by' => ReviewWords::people([$by])[$by] ?? '', 'reason' => (string) $doctor->retention_override_reason],
            'save' => ReviewWords::write("{$base}/retention"),
        ];
    }

    /**
     * Its day is there and it cannot go, or its day is over and it is still there. The page says that and never why: a hold may
     * stand on somebody who has nothing to do with this application (lead, 23 Dec 2026).
     */
    private function isOverdue(Doctor $doctor, RejectionDays $days): bool
    {
        $day = DhakaTime::date($days->eraseAfter);
        $today = DhakaTime::date($this->clock->now());

        return $day < $today || ($day === $today && $this->hold->blocks($doctor->user_id));
    }
}
