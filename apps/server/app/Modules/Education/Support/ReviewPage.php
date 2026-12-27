<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Directory\VideoDoctor;
use App\Core\Http\ETag;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReview;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\Request;

/**
 * The props of the approval page (types/admin-videos.d.ts: VideoReviewPageProps): the queue, and one open video with everything the
 * decision needs. An id that does not wait for approval opens nothing, and the page does not say why.
 */
final class ReviewPage
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly VideoPublishers $publishers,
        private readonly FilmPreview $preview,
        private readonly StaffNames $names,
        private readonly DoctorIdentityCheck $identity,
    ) {}

    public static function href(string $videoId): string
    {
        return PublicUrl::to("/admin/videos/review?video={$videoId}");
    }

    /** @return array<string, mixed> */
    public function props(Request $request, User $staff): array
    {
        $page = ListQuery::from($request)->defaultSort('submitted_at')->cursor(HealthVideo::query()->with('topic')->where('status', 'in_review')
            ->withExists([
                'reviews as was_sent_back' => fn ($query) => $query->where('decision', HealthVideoReview::SENT_BACK),
                // The video itself forgets it with the next approval.
                'statements as was_taken_off' => fn ($query) => $query->whereNotNull('taken_off_at'),
            ]));
        $asked = $request->query('video');
        $open = is_string($asked) ? $this->waiting($staff, $asked) : null;
        $doctors = $this->publishers->doctors([...$page->data, ...($open === null ? [] : [$open])]);

        return [
            'queue' => $page->through(fn (HealthVideo $video): array => [
                'title' => $video->title,
                'href' => self::href($video->id),
                'doctor' => ['title' => ($doctors[$video->doctor_id] ?? null)?->title, 'name' => ($doctors[$video->doctor_id] ?? null)->name ?? ''],
                'topic' => VideoTopics::name($video->topic),
                'language' => $video->language,
                'seconds' => (int) $video->duration_seconds,
                'submittedAt' => $video->submitted_at?->toIso8601ZuluString(),
                'isAgain' => $video->getAttribute('was_sent_back') === true || $video->getAttribute('was_taken_off') === true || self::wasTakenOff($video),
            ])->toArray(),
            'open' => $open === null ? null : $this->open($open, $staff, $doctors),
        ];
    }

    private function waiting(User $staff, string $id): ?HealthVideo
    {
        try {
            $video = $this->rows->find($staff, $id, 'decide');
        } catch (ModelNotFoundException) {
            return null;
        }

        return $video->status === 'in_review' ? $video : null;
    }

    /**
     * @param  array<string, VideoDoctor>  $doctors
     * @return array<string, mixed>
     */
    private function open(HealthVideo $video, User $staff, array $doctors): array
    {
        $doctor = $doctors[(string) $video->doctor_id];
        $isSelf = $this->identity->isSelf($staff, $doctor->id);
        $rounds = $video->reviews()->orderByDesc('decided_at')->orderByDesc('id')->get()->all();
        $names = $isSelf ? [] : $this->names->of([$video->unpublished_by, ...array_column($rounds, 'reviewer_id')]);
        $stopped = KnownFilm::stopped($video);
        $promisedAt = $video->statements()->where('source_file_id', $video->source_file_id)->orderByDesc('accepted_at')->first()?->accepted_at;

        return [
            'version' => ETag::forModel($video),
            'title' => $video->title,
            'description' => $video->description,
            'topic' => VideoTopics::name($video->topic),
            'language' => $video->language,
            'seconds' => (int) $video->duration_seconds,
            'doctor' => [
                'title' => $doctor->title, 'name' => $doctor->name, 'bmdcNumber' => $doctor->bmdcNumber, 'photoSmallUrl' => $doctor->photoSmallUrl,
                'registeredUntil' => $doctor->registeredUntil?->toDateString(), 'isListed' => $doctor->isListed,
            ],
            'preview' => $this->preview->props($video, VideoSide::Company),
            'submittedAt' => $video->submitted_at?->toIso8601ZuluString(),
            'promisedAt' => ($promisedAt ?? $video->submitted_at)?->toIso8601ZuluString(),
            'website' => ['isAllowed' => $video->public_allowed, 'lacksCaptions' => $video->has_speech && $video->caption_file_id === null],
            'takenOffBefore' => self::wasTakenOff($video) ? [
                'by' => $isSelf ? null : LibraryPages::by($video->unpublished_by, $names),
                'reason' => (string) $video->unpublish_reason,
                'at' => $video->unpublished_at?->toIso8601ZuluString(),
            ] : null,
            // The same film came back after another one was approved: `takenOffBefore` has forgotten it.
            'sameFilmTakenOffAt' => KnownFilm::takenOffHere($video, isLastShown: self::wasTakenOff($video))?->toIso8601ZuluString(),
            // In other videos.
            'isKnownFilm' => $stopped !== [],
            'isClosedFilm' => in_array('person_shown', array_column($stopped, 'what'), true),
            'stillLive' => array_map(LibraryPages::other(...), KnownFilm::stillLive($video)),
            'rounds' => LibraryPages::rounds($rounds, $names, KnownFilm::roundsOfFilm($video)),
            'checks' => array_map(fn (string $key): array => ['key' => $key, 'text' => Words::get("videos_common.check.{$key}")], ReviewChecks::KEYS),
            'answer' => $isSelf ? null : VideoSide::Company->to($video->id, 'review'),
            'page' => VideoSide::Company->to($video->id),
        ];
    }

    /** By staff or by the server: what the doctor alone took off is no warning. Whoever made a company video is staff too. */
    public static function wasTakenOff(HealthVideo $video): bool
    {
        return $video->unpublished_at !== null && ($video->publisher_type === 'company' || $video->unpublished_by !== $video->uploaded_by);
    }
}
