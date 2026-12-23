<?php

declare(strict_types=1);

namespace App\Modules\Doctors\Http\Support\Review;

use App\Modules\Doctors\Models\DoctorApprovalReview;
use App\Modules\Doctors\Support\ApprovalChecklist;

/** The decisions about an application (`ApprovalReview`), newest first, with the words of the checklist of that day. */
final class ReviewRows
{
    /** @return list<array<string, mixed>> */
    public static function of(string $doctorId): array
    {
        $reviews = DoctorApprovalReview::query()->where('doctor_id', $doctorId)->orderByDesc('decided_at')->orderByDesc('id')->get();
        $people = ReviewWords::people($reviews->pluck('reviewer_id')->all());

        return array_values($reviews->map(fn (DoctorApprovalReview $row): array => [
            'decision' => $row->decision,
            'reason' => $row->reason,
            'checklist' => ApprovalChecklist::shown((array) $row->checklist),
            'reviewerName' => $people[$row->reviewer_id] ?? '',
            'decidedAt' => ReviewWords::time($row->decided_at),
        ])->all());
    }
}
