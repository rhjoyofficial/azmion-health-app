<?php

declare(strict_types=1);

namespace App\Modules\Admin\Actions\Quality;

use App\Core\Audit\AuditLogger;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Admin\Models\QualityReview;
use App\Modules\Admin\Support\PatientOfConsult;
use App\Modules\Admin\Support\ReviewRefused;
use App\Modules\Calls\Contracts\OwnConsults;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/** A medical lead has judged a consult (plan-WP-16 decision 38). The points are the share of what could be reached, 0 to 100, and stay. */
final class FinishReview
{
    public const array ANSWERS = ['no' => 0, 'partly' => 1, 'yes' => 2];

    public function __construct(
        private readonly OwnConsults $own,
        private readonly PassReviewOn $passOn,
        private readonly AuditLogger $audit,
        private readonly Clock $clock,
    ) {}

    /**
     * @param  array<string, string>  $scores  an answer to every question of this review
     *
     * @throws ModelNotFoundException of somebody else, or none
     * @throws ReviewRefused already_done (409), questions_missing (422), own_review (403): it was given to another one
     */
    public function handle(User $reviewer, string $reviewId, array $scores, ?string $remark): QualityReview
    {
        $done = DB::transaction(function () use ($reviewer, $reviewId, $scores, $remark): ?QualityReview {
            $isErased = PatientOfConsult::isErased((string) QualityReview::query()->whereKey($reviewId)->where('reviewer_id', $reviewer->id)->valueOrFail('consult_id'));
            $review = QualityReview::query()->whereKey($reviewId)->where('reviewer_id', $reviewer->id)->lockForUpdate()->firstOrFail();
            if ($review->status === 'done') {
                throw new ReviewRefused('already_done', 409);
            }
            if ($this->own->isOwn($reviewer, $review->consult_id)) {
                return null;
            }
            $answers = [];
            foreach ($review->criteria as $question) {
                $answers[$question] = $scores[$question] ?? throw new ReviewRefused('questions_missing', 422);
            }
            if (count($scores) !== count($answers) || array_diff($answers, array_keys(self::ANSWERS)) !== []) {
                throw new ReviewRefused('questions_missing', 422);
            }
            $reached = array_sum(array_map(static fn (string $answer): int => self::ANSWERS[$answer], $answers));
            $review->forceFill([
                'scores' => $answers, 'total_score' => intdiv(200 * $reached + 2 * count($answers), 4 * count($answers)), 'comments_enc' => $isErased ? null : $remark, 'status' => 'done', 'done_at' => $this->clock->now(),
            ])->save();
            $this->audit->audit('quality_review.done', $review, [], ['total_score' => $review->total_score]);

            return $review;
        }, 3);
        if ($done === null) {
            $this->passOn->one($reviewId);

            throw new ReviewRefused('own_review', 403);
        }

        return $done;
    }
}
