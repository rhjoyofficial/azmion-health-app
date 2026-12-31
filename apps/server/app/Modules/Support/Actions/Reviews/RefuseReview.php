<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Support\ReviewDesk;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/** A review is not shown, or not any more, and why (plan-WP-15 decision 36). Who did it stands in the overview of the admins. */
final class RefuseReview
{
    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** One that waits. @throws SupportProblem */
    public function refuse(User $staff, string $id, string $why): void
    {
        $this->end($staff, $id, $why, 'pending');
    }

    /** One that is public. @throws SupportProblem */
    public function takeDown(User $staff, string $id, string $why): void
    {
        $this->end($staff, $id, $why, 'approved');
    }

    /** @param  'pending'|'approved'  $from */
    private function end(User $staff, string $id, string $why, string $from): void
    {
        DB::transaction(function () use ($staff, $id, $why, $from): void {
            $review = ReviewDesk::lock($staff, $id);
            if ($review->status !== $from) {
                throw new SupportProblem('review_decided');
            }
            $now = $this->clock->now();
            $review->update([
                'status' => 'rejected', 'moderated_by' => $staff->id, 'moderated_at' => $now, 'reject_reason' => $why, 'comment' => null, 'words_left_out' => null,
                'taken_down_at' => $from === 'approved' ? $now : null,
            ]);
            $this->audit->audit($from === 'approved' ? 'support.review_taken_down' : 'support.review_refused', $review, ['status' => $from], ['status' => 'rejected', 'reject_reason' => $why]);
        }, 3);
    }
}
