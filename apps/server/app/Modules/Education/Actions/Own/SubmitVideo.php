<?php

declare(strict_types=1);

namespace App\Modules\Education\Actions\Own;

use App\Core\Audit\AuditLogger;
use App\Core\Http\StaleWrite;
use App\Core\Settings\SettingsService;
use App\Core\Time\Clock;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Support\KnownFilm;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoProblem;
use App\Modules\Education\Support\VideoPromises;
use App\Modules\Education\Support\VideoRows;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;

/**
 * "Send" (plan-WP-23 decisions 12, 16, 18 and 34): the three promises for this film, and then a person looks at it. While approval
 * is switched off the video is published at once, but never one that staff took off or sent back, and never a film they refused
 * under any title. The doctor reads the new state and no reason.
 */
final class SubmitVideo
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly SettingsService $settings,
        private readonly Clock $clock,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<array-key, mixed>  $promises
     *
     * @throws ModelNotFoundException 404
     * @throws VideoProblem 403 `doctor_suspended`; 409 `video_state_changed`, `film_gone`, `wording_changed`; 422 `promises_missing`
     * @throws StaleWrite 409 or 412
     */
    public function handle(User $doctor, string $videoId, array $promises, string $wordingVersion, bool $isPublicAllowed, ?string $version): void
    {
        DB::transaction(function () use ($doctor, $videoId, $promises, $wordingVersion, $isPublicAllowed, $version): void {
            $this->rows->assertMayPublish($doctor);
            $video = $this->rows->lock($doctor, $videoId, 'changeOwn', $version);
            if ($video->status !== 'ready') {
                throw VideoProblem::of($video->isFilmGone() ? 'film_gone' : 'video_state_changed');
            }
            VideoPromises::assertGiven($promises, $wordingVersion);

            // Sent once more with the same film and the same words: the promise it has stays the proof.
            HealthVideoStatement::query()->firstOrCreate(
                ['video_id' => $video->id, 'source_file_id' => $video->source_file_id, 'wording_version' => $wordingVersion],
                ['user_id' => $doctor->id, 'accepted_at' => $this->clock->now()],
            );

            $needsPerson = $this->needsPerson($video);
            $now = $this->clock->now();
            $to = $needsPerson ? 'in_review' : 'published';
            VideoStates::assertMove($video, $to);
            $wasAllowed = $video->public_allowed;
            $video->update([
                'status' => $to, 'submitted_at' => $now, 'public_allowed' => $isPublicAllowed,
                ...($needsPerson ? [] : ['published_at' => $now, 'unpublished_at' => null, 'unpublished_by' => null, 'unpublish_reason' => null]),
            ]);

            if ($wasAllowed !== $isPublicAllowed) {
                $this->audit->audit($isPublicAllowed ? 'video.website_allowed' : 'video.website_refused', $video,
                    ['public_allowed' => $wasAllowed], ['public_allowed' => $isPublicAllowed]);
            }
            $this->audit->audit('video.submitted', $video, ['status' => 'ready'], ['status' => $to]);
            if ($needsPerson) {
                VideoNotices::toReviewers($video);
            } else {
                $this->audit->audit('video.published', $video, ['status' => 'ready'], ['status' => $to]);
            }
        }, 2);
    }

    /** The database asks the second question again; the third one only this class can ask (a film has no name). */
    private function needsPerson(HealthVideo $video): bool
    {
        return $this->settings->bool('videos.doctor_needs_approval')
            || DB::scalar('SELECT health_video_waits_for_person(id, uploaded_by, unpublished_by, unpublished_at) FROM health_videos WHERE id = ?::uuid', [$video->id]) === true
            // First the one that waits for a mark on its way: the database would refuse to publish such a film.
            || KnownFilm::isClosedNow($video)
            || KnownFilm::is($video);
    }
}
