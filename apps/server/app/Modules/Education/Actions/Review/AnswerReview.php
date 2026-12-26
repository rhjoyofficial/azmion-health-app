<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Review;

use App\Core\Audit\AuditLogger;
use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Http\ETag;
use App\Core\Http\StaleWrite;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Models\HealthVideoReview;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\ReviewChecks;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * The answer of a reviewer to a doctor's video (plan-WP-23 decisions 14, 15 and 31): what is approved is what was seen, so the
 * version of the page comes back and an old one is refused; nobody decides about an own video; and the answer and its row in
 * health_video_reviews stand or fall together (the database asks at the commit).
 *
 * The note stands on the video, where the doctor reads it, and in the review. The audit row and the notice do not hold it.
 */
final class AnswerReview
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly DoctorIdentityCheck $identity,
        private readonly ShownPerson $shown,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<array-key, mixed>  $checks
     * @param  string|null  $note  for the staff only: it stands in the review
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `own_video`; 409 `already_decided`, `video_state_changed`, `film_closed`; 422 `checks_missing`
     * @throws StaleWrite 409 or 412: taken back, changed or sent again meanwhile
     */
    public function approve(User $staff, string $videoId, array $checks, ?string $note, ?string $version): void
    {
        $this->answer($staff, $videoId, HealthVideoReview::APPROVED, $checks, $note, false, $version);
    }

    /**
     * @param  array<array-key, mixed>  $checks
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `own_video`; 409 `already_decided`, `video_state_changed`; 422 `note_missing`
     * @throws StaleWrite 409 or 412
     */
    public function sendBack(User $staff, string $videoId, array $checks, ?string $note, bool $isPersonShown, ?string $version): void
    {
        $this->answer($staff, $videoId, HealthVideoReview::SENT_BACK, $checks, $note, $isPersonShown, $version);
    }

    /** @param  array<array-key, mixed>  $checks */
    private function answer(User $staff, string $videoId, string $decision, array $checks, ?string $note, bool $isPersonShown, ?string $version): void
    {
        $isApproved = $decision === HealthVideoReview::APPROVED;

        DB::transaction(function () use ($staff, $videoId, $decision, $isApproved, $checks, $note, $isPersonShown, $version): void {
            $video = $this->rows->lockWithoutVersion($staff, $videoId, 'decide');
            if ($this->identity->isSelf($staff, (string) $video->doctor_id)) {
                throw VideoProblem::of('own_video');
            }
            if (in_array($video->status, ['published', 'rejected', 'unpublished'], true)) {
                // Before the version: "somebody was faster" helps more than "the page is old".
                throw VideoProblem::of('already_decided');
            }
            $seen = ETag::check('health_videos', $video->id, $version);
            if ($video->status !== 'in_review') {
                throw VideoProblem::of('video_state_changed');
            }
            if ($isApproved && KnownFilm::isClosedNow($video)) {
                // Also when it was marked while this video waited: then only "send back" is left.
                throw VideoProblem::of('film_closed');
            }
            if ($isApproved && ReviewChecks::missing($checks) !== []) {
                throw VideoProblem::of('checks_missing', 'checks', ['missing' => ReviewChecks::missing($checks)]);
            }
            if (! $isApproved && $note === null) {
                throw VideoProblem::of('note_missing', 'note');
            }

            $to = $isApproved ? 'published' : 'rejected';
            VideoStates::assertMove($video, $to);
            // One moment for both rows, to the microsecond.
            $at = $this->clock->now();
            HealthVideoReview::query()->create([
                'video_id' => $video->id, 'row_version' => $seen, 'source_file_id' => $video->source_file_id, 'reviewer_id' => $staff->id,
                'decision' => $decision, 'checks' => ReviewChecks::row($checks), 'note' => $note, 'decided_at' => $at,
            ]);
            $video->update([
                'status' => $to, 'reviewed_by' => $staff->id, 'reviewed_at' => $at,
                ...($isApproved
                    ? ['review_note' => null, 'published_at' => $at, 'unpublished_at' => null, 'unpublished_by' => null, 'unpublish_reason' => null]
                    : ['review_note' => $note]),
            ]);

            $this->audit->audit($isApproved ? 'video.approved' : 'video.sent_back', $video, ['status' => 'in_review'], ['status' => $to]);
            if ($isPersonShown) {
                $this->shown->mark($video);
            }
            VideoNotices::toDoctor($video, $isApproved ? VideoNotices::APPROVED : VideoNotices::SENT_BACK);
        }, 2);
    }
}
