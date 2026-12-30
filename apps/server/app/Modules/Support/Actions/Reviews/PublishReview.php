<?php

declare(strict_types=1);

namespace App\Modules\Support\Actions\Reviews;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Support\Support\ReviewDesk;
use App\Modules\Support\Support\SupportProblem;
use Illuminate\Support\Facades\DB;

/**
 * A person of ours publishes a review (plan-WP-15 decision 36). The public words are taken from the kept ones here: no page sends any, so
 * nobody can change one. Also from a refusal that was a mistake. For the doctor's own words it means "read", they are never public.
 */
final class PublishReview
{
    public function __construct(private readonly AuditLogger $audit, private readonly Clock $clock) {}

    /** @throws SupportProblem */
    public function withWords(User $staff, string $id): void
    {
        $this->publish($staff, $id, null);
    }

    /**
     * The stars alone. Of a review that is public already the words go away, and do not come back.
     *
     * @param  string  $why  one of ReviewReasons::WORDS_LEFT_OUT
     *
     * @throws SupportProblem
     */
    public function starsOnly(User $staff, string $id, string $why): void
    {
        $this->publish($staff, $id, $why);
    }

    private function publish(User $staff, string $id, ?string $why): void
    {
        DB::transaction(function () use ($staff, $id, $why): void {
            $review = ReviewDesk::lock($staff, $id);
            if ($why !== null && ($review->author_side !== 'patient' || $review->comment_enc === null)) {
                throw new SupportProblem('review_no_words');
            }
            if ($review->status === 'approved' && ($why === null || $review->comment === null)) {
                throw new SupportProblem('review_decided');
            }
            $before = $review->status;
            $review->update([
                'status' => 'approved', 'moderated_by' => $staff->id, 'moderated_at' => $this->clock->now(), 'reject_reason' => null, 'taken_down_at' => null,
                'comment' => $why === null && $review->author_side === 'patient' ? $review->comment_enc : null, 'words_left_out' => $why,
            ]);
            $this->audit->audit($why === null ? 'support.review_published' : 'support.review_stars_published', $review, ['status' => $before], ['status' => 'approved', 'words_left_out' => $why]);
        }, 3);
    }
}
