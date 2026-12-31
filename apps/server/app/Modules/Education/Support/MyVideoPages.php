<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\VideoDoctors;
use App\Core\Http\ETag;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Ids\SystemActor;
use App\Core\Settings\SettingsService;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Doctors\Enums\DoctorStatus;
use App\Modules\Doctors\Support\OwnDoctor;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReview;
use App\Modules\Education\Models\HealthVideoRun;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;

/** The props of the doctor's two pages, exactly as types/console-videos.d.ts names them. */
final class MyVideoPages
{
    public function __construct(
        private readonly VideoRows $rows,
        private readonly OwnDoctor $own,
        private readonly FilmPage $film,
        private readonly FilmPreview $preview,
        private readonly UnfinishedVideos $unfinished,
        private readonly VideoDoctors $doctors,
        private readonly SettingsService $settings,
    ) {}

    /** @return array<string, mixed> */
    public function index(Request $request, User $user): array
    {
        $doctorId = $this->rows->doctorId($user);
        $page = ListQuery::from($request)->filters(['state' => self::stateFilter(...)])->defaultSort('-updated_at')
            ->cursor(HealthVideo::query()->with('topic')->where('doctor_id', $doctorId));
        $covers = VideoCovers::addresses(VideoSide::Doctor, array_values(array_filter($page->data, fn (HealthVideo $video): bool => ! $video->isFilmGone())));

        $isSuspended = $this->isSuspended($user);
        $now = $this->unfinished->of($user->id);
        $max = $this->unfinished->max();
        $state = $request->query('filter')['state'] ?? null;

        return [
            'videos' => $page->through(fn (HealthVideo $video): array => [
                'title' => $video->title,
                'href' => VideoSide::Doctor->to($video->id),
                'state' => $video->status,
                'topic' => VideoTopics::name($video->topic),
                'language' => $video->language,
                'seconds' => $video->duration_seconds,
                'coverUrl' => $covers[$video->id] ?? null,
                'changedAt' => $video->updated_at->toIso8601ZuluString(),
                'publishedAt' => $video->published_at?->toIso8601ZuluString(),
                'views' => $video->published_at === null ? null : $video->play_count,
            ])->toArray(),
            'filters' => ['state' => $state],
            'isSuspended' => $isSuspended,
            'create' => $isSuspended || $now >= $max ? null : $this->newVideo(VideoSide::Doctor),
            'unfinished' => ['now' => $now, 'max' => $max],
        ];
    }

    /** @return array<string, mixed> */
    public function show(HealthVideo $video, User $user): array
    {
        $side = VideoSide::Doctor;
        $id = $video->id;
        $isGone = $video->isFilmGone();
        $isSuspended = $this->isSuspended($user);
        $run = $video->status === 'processing' ? FilmPage::run($video) : null;
        $isListed = ($this->doctors->named([(string) $video->doctor_id], app()->getLocale())[(string) $video->doctor_id] ?? null)->isListed ?? false;
        $mayChange = ! $isSuspended && ! $isGone && ! in_array($video->status, ['in_review', 'published'], true);
        $on = fn (bool $may, string $what = ''): ?string => $may ? $side->to($id, $what) : null;

        $isTakenOffShown = $video->status === 'unpublished'
            || ($video->unpublished_at !== null && $video->unpublished_by !== $user->id && self::isPutRight($video, $video->unpublished_at));

        return [
            'state' => $video->status,
            'version' => ETag::forModel($video),
            'text' => self::text($video),
            'topics' => VideoTopics::choices($video->topic_id),
            'film' => $this->film->status($video),
            'limits' => $this->film->limits(),
            'preview' => $this->preview->props($video, $side),
            'website' => [
                'isAllowed' => $video->public_allowed,
                'isPublicNow' => $video->is_public && $isListed,
                'needsCaptions' => $video->has_speech && $video->caption_file_id === null,
            ],
            'sentBack' => $this->sentBack($video),
            'takenOff' => $video->unpublished_at !== null && $isTakenOffShown ? [
                'by' => match ($video->unpublished_by) {
                    null, SystemActor::ID => 'system',
                    $user->id => 'me',
                    default => 'staff',
                },
                'reason' => (string) $video->unpublish_reason,
                'at' => $video->unpublished_at->toIso8601ZuluString(),
            ] : null,
            'officeSaid' => self::officeSaid($video),
            'personShown' => $video->person_shown_at === null ? null
                : ['reason' => $video->person_shown_reason, 'at' => $video->person_shown_at->toIso8601ZuluString()],
            'submittedAt' => $video->submitted_at?->toIso8601ZuluString(),
            'publishedAt' => $video->published_at?->toIso8601ZuluString(),
            'views' => $video->published_at === null ? null : $video->play_count,
            'isHiddenWithDoctor' => $video->status === 'published' && ! $isListed,
            'submit' => $video->status === 'ready' && ! $isSuspended ? [
                'url' => $side->to($id, 'submit'),
                'wordingVersion' => VideoPromises::VERSION,
                'promises' => self::promises(),
                // The setting and nothing else: never that THIS film is known (decision 34).
                'needsApproval' => $this->settings->bool('videos.doctor_needs_approval'),
            ] : null,
            'actions' => [
                'save' => $on($mayChange),
                'upload' => $mayChange && self::takesFilm($video) ? FilmPage::uploadUrls($side, $id) : null,
                'anotherFilm' => $on($mayChange && $this->hasFilmToThrowAway($video), 'another-film'),
                'cover' => $on($mayChange, 'cover'),
                'captions' => $on($mayChange, 'captions'),
                'filmCover' => $on($mayChange && self::hasOwnCover($video), 'cover'),
                'removeCaptions' => $on($mayChange && $video->caption_file_id !== null, 'captions'),
                // A film that is gone is never published again: a yes would promise what cannot happen.
                'website' => $on(! $isGone, 'public-allowed'),
                'takeBack' => $on($video->status === 'in_review', 'take-back'),
                'withdraw' => $on($video->status === 'published', 'withdraw'),
                'remove' => $on($mayChange && ! VideoDeletion::wasSent($video)
                    && ! in_array($run?->status, HealthVideoRun::ACTIVE, true)),
                'back' => $side->list(),
            ],
        ];
    }

    /**
     * What the reviewer wants put right. The row forgets it when the doctor opens the video again, just when it is needed; the
     * review keeps it.
     *
     * @return array{note: string, at: string}|null
     */
    private function sentBack(HealthVideo $video): ?array
    {
        if ($video->status === 'rejected') {
            return $video->review_note === null || $video->reviewed_at === null ? null
                : ['note' => $video->review_note, 'at' => $video->reviewed_at->toIso8601ZuluString()];
        }
        $last = in_array($video->status, VideoStates::UNFINISHED, true)
            ? $video->reviews()->orderByDesc('decided_at')->orderByDesc('id')->first() : null;

        return $last !== null && $last->decision === HealthVideoReview::SENT_BACK && $last->note !== null && self::isPutRight($video, $last->decided_at)
            ? ['note' => $last->note, 'at' => $last->decided_at->toIso8601ZuluString()] : null;
    }

    /** The doctor has the video back since then and has not sent it again. */
    private static function isPutRight(HealthVideo $video, CarbonImmutable $since): bool
    {
        return in_array($video->status, VideoStates::UNFINISHED, true) && ($video->submitted_at === null || $video->submitted_at <= $since);
    }

    /** @return array{url: string, topics: list<array{id: string, name: array{bn: string, en: string}}>, limits: array{maxMb: int, maxMinutes: int, uploadHours: int}} */
    public function newVideo(VideoSide $side): array
    {
        return ['url' => $side->list(), 'topics' => VideoTopics::choices(), 'limits' => $this->film->limits()];
    }

    /** @return array{title: string, description: string|null, topicId: string, language: string, hasSpeech: bool} */
    public static function text(HealthVideo $video): array
    {
        return ['title' => $video->title, 'description' => $video->description, 'topicId' => $video->topic_id, 'language' => $video->language, 'hasSpeech' => $video->has_speech];
    }

    /** @return list<array{key: string, text: string}> */
    public static function promises(): array
    {
        return array_map(fn (string $key): array => ['key' => $key, 'text' => Words::get("videos_common.promise.{$key}")], VideoPromises::KEYS);
    }

    /** A film may be sent: none is there yet, or the server never got the last one whole. */
    public static function takesFilm(HealthVideo $video): bool
    {
        return $video->status === 'draft' || ($video->status === 'failed' && $video->source_file_id === null);
    }

    /** What "another film" can throw away: a stored film, or one that is on its way. */
    public function hasFilmToThrowAway(HealthVideo $video): bool
    {
        return $video->status === 'draft'
            ? $this->film->openUpload($video) !== null
            : VideoStates::mayMove($video->publisher_type, $video->status, 'draft');
    }

    /** @param  Builder<covariant Model>  $query */
    public static function stateFilter(Builder $query, string $state): void
    {
        if (! in_array($state, VideoStates::ALL, true)) {
            throw InvalidListQuery::filter('state', 'There is no such state.');
        }
        $query->where('status', $state);
    }

    private function isSuspended(User $user): bool
    {
        return $this->own->get($user)->status === DoctorStatus::Suspended->value;
    }

    /** Is there a picture out of the film to go back to? A film from before the migration 023120 has none that is known. */
    public static function hasOwnCover(HealthVideo $video): bool
    {
        return $video->film_cover_file_id !== null && $video->cover_file_id !== $video->film_cover_file_id;
    }

    /**
     * Why the office judged against a video that its doctor had taken off alone: the reason of the row is the doctor's own then. Not that
     * somebody reported it. Gone when the video is published again.
     *
     * @return array{reason: string, at: string}|null
     */
    private static function officeSaid(HealthVideo $video): ?array
    {
        if ($video->unpublished_at === null || $video->unpublished_by !== $video->uploaded_by) {
            return null;
        }
        $answer = $video->reports()->where('status', 'actioned')->where('handled_at', '>=', $video->unpublished_at)->orderByDesc('handled_at')->first();

        return $answer?->handled_at === null ? null : ['reason' => (string) $answer->action_note, 'at' => $answer->handled_at->toIso8601ZuluString()];
    }
}
