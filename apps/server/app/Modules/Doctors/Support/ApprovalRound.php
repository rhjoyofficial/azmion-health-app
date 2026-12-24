<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Support;

use App\Modules\Doctors\Actions\Review\DecideApplication;
use App\Modules\Doctors\Enums\CredentialStatus;
use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Models\DoctorCredential;
use App\Modules\Foundation\Support\PermissionKeys;

/**
 * The approvals of an application that count towards the second one (plan-WP-11 decision 21): since the newest submission,
 * compared in SQL with microseconds, and only of people who may still approve. Two pairs of eyes mean two people of today: the
 * yes of somebody whose account was closed or whose role was taken away is worth nothing (review of W11-B, M4). The decision
 * and the page ask the same question here.
 */
final class ApprovalRound
{
    /** @return list<DoctorApprovalReview> oldest first */
    public static function of(string $doctorId): array
    {
        $reviews = DoctorApprovalReview::query()->where('doctor_id', $doctorId)->where('decision', DecideApplication::APPROVE)
            ->whereRaw('decided_at >= (SELECT d.submitted_at FROM doctors d WHERE d.id = doctor_approval_reviews.doctor_id)')
            ->orderBy('decided_at')->orderBy('id')->get();
        $holders = LiveStaffKey::among(array_values(array_unique($reviews->pluck('reviewer_id')->all())), PermissionKeys::DOCTOR_APPLICATIONS_DECIDE);

        return array_values($reviews->filter(fn (DoctorApprovalReview $review): bool => in_array($review->reviewer_id, $holders, true))->all());
    }

    /**
     * What the earlier ones chose, for the documents that still wait: one that was decided meanwhile stands as it is.
     *
     * @param  list<DoctorApprovalReview>  $reviews
     * @return array<string, CredentialChoice> by the id of the document
     */
    public static function choices(array $reviews, string $doctorId): array
    {
        $stored = [];
        foreach ($reviews as $review) {
            $stored = [...$stored, ...(array) data_get($review->checklist, 'credentials', [])];
        }
        $waiting = DoctorCredential::query()->where('doctor_id', $doctorId)->where('status', CredentialStatus::Pending->value)
            ->whereKey(array_keys($stored))->pluck('id')->all();

        return array_map(CredentialChoice::from(...), array_intersect_key($stored, array_flip($waiting)));
    }
}
