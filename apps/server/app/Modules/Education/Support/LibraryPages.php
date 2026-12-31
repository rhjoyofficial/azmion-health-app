<?php

declare(strict_types=1);

namespace App\Modules\Education\Support;

use App\Core\Directory\DoctorIdentityCheck;
use App\Core\Http\ETag;
use App\Core\Http\InvalidListQuery;
use App\Core\Http\ListQuery;
use App\Core\Http\PublicUrl;
use App\Core\Ids\SystemActor;
use App\Core\Ui\Words;
use App\Models\User;
use App\Modules\Education\Actions\Staff\SwitchWebsite;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReview;
use App\Modules\Education\Models\HealthVideoRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The props of the library of the staff, exactly as types/admin-videos.d.ts names them. HealthVideoPolicy says what a reader gets of
 * which video; here a no is a null (plan-WP-23 decision 32).
 */
final class LibraryPages
{
    public function __construct(
        private readonly FilmPage $film,
        private readonly FilmPreview $preview,
        private readonly VideoPublishers $publishers,
        private readonly StaffNames $names,
        private readonly DoctorIdentityCheck $identity,
        private readonly MyVideoPages $forms,
        private readonly UnfinishedVideos $unfinished,
    ) {}

    /** @return array<string, mixed> */
    public function index(Request $request, User $staff): array
    {
        $page = ListQuery::from($request)
            ->filters(['state' => MyVideoPages::stateFilter(...), 'publisher' => self::publisherFilter(...), 'topic' => self::topicFilter(...)])
            ->defaultSort('-created_at')->cursor(HealthVideo::query()->with('topic'));
        $doctors = $this->publishers->doctors($page->data);
        $covers = VideoCovers::addresses(VideoSide::Company, array_values(array_filter($page->data, fn (HealthVideo $video): bool => $staff->can('seeCover', $video))));
        $stuck = $this->film->stuck($page->data);
        $unfinished = $staff->can(VideoKeys::UPLOAD_COMPANY) ? ['now' => $this->unfinished->of($staff->id), 'max' => $this->unfinished->max()] : null;
        /** @var array<string, string> $asked */
        $asked = $request->query('filter') ?? [];

        return [
            'videos' => $page->through(function (HealthVideo $video) use ($doctors, $covers, $stuck): array {
                $isOpen = $video->isOpenToStaff();
                $wasPublished = $isOpen && $video->published_at !== null;

                return [
                    'title' => $isOpen ? $video->title : null,
                    'href' => VideoSide::Company->to($video->id),
                    'state' => $video->status,
                    'publisher' => VideoPublishers::line($video, $doctors),
                    'topic' => $isOpen ? VideoTopics::name($video->topic) : null,
                    'language' => $isOpen ? $video->language : null,
                    'seconds' => $video->duration_seconds,
                    'coverUrl' => $covers[$video->id] ?? null,
                    'createdAt' => $video->created_at->toIso8601ZuluString(),
                    'publishedAt' => $wasPublished ? $video->published_at->toIso8601ZuluString() : null,
                    'views' => $wasPublished ? $video->play_count : null,
                    'isPublic' => $video->is_public,
                    'stuck' => $stuck[$video->id] ?? null,
                    'waitsForStaff' => FilmPage::waitsForStaff($video),
                ];
            })->toArray(),
            'filters' => ['state' => $asked['state'] ?? null, 'publisher' => $asked['publisher'] ?? null, 'topic' => $asked['topic'] ?? null],
            'topics' => VideoTopics::all(),
            'create' => $unfinished !== null && $unfinished['now'] < $unfinished['max'] ? $this->forms->newVideo(VideoSide::Company) : null,
            'unfinished' => $unfinished,
            'review' => $staff->can(VideoKeys::DECIDE) ? self::review() : null,
            'topicsHref' => $staff->can(VideoKeys::TOPICS) ? PublicUrl::to('/admin/videos/topics') : null,
        ];
    }

    /** @return array<string, mixed> */
    public function show(HealthVideo $video, User $staff): array
    {
        $side = VideoSide::Company;
        $isOpen = $staff->can('readContent', $video);
        $isDoctors = $video->doctor_id !== null;
        $decides = $isDoctors && $staff->can('decide', $video);
        // Asked once for the page: whoever is the doctor of the video reads no name of a colleague.
        $isSelf = $video->doctor_id !== null && $this->identity->isSelf($staff, $video->doctor_id);
        $mayReadReasons = ! $isDoctors || $decides;
        $rounds = $decides && $isOpen ? $video->reviews()->orderByDesc('decided_at')->orderByDesc('id')->get()->all() : [];
        $names = $isSelf ? [] : $this->names->of([$video->unpublished_by, ...array_column($rounds, 'reviewer_id')]);
        $stopped = $isDoctors ? [] : KnownFilm::stopped($video);
        $upload = $this->mayUpload($video, $staff) ? FilmPage::uploadUrls($side, $video->id) : null;

        return [
            'state' => $video->status,
            'version' => ETag::forModel($video),
            'publisher' => VideoPublishers::line($video, $this->publishers->doctors([$video])),
            'text' => $isOpen ? MyVideoPages::text($video) : null,
            'topics' => match (true) {
                $this->mayChange($video, $staff) => VideoTopics::choices($video->topic_id),
                $isOpen => [['id' => $video->topic_id, 'name' => VideoTopics::name($video->topic)]],
                default => [],
            },
            'film' => $this->film->status($video, $isOpen, $staff),
            'failedBecauseForStaff' => $this->film->failedForStaff($video),
            'stuck' => $this->film->stuck([$video])[$video->id] ?? null,
            'limits' => $this->film->limits(),
            'preview' => $staff->can('watch', $video) ? $this->preview->props($video, $side) : null,
            'isPublic' => $video->is_public,
            'websiteLacks' => $video->status === 'published' ? SwitchWebsite::lacks($video) : [],
            'submittedAt' => $isOpen ? $video->submitted_at?->toIso8601ZuluString() : null,
            'publishedAt' => $isOpen ? $video->published_at?->toIso8601ZuluString() : null,
            'views' => $isOpen && $video->published_at !== null ? $video->play_count : null,
            'takenOff' => $video->status === 'unpublished' && $video->unpublished_at !== null ? [
                'by' => $isSelf ? null : self::by($video->unpublished_by, $names),
                'reason' => $mayReadReasons ? (string) $video->unpublish_reason : null,
                'at' => $video->unpublished_at->toIso8601ZuluString(),
            ] : null,
            'personShown' => $video->person_shown_at === null ? null : [
                'reason' => $mayReadReasons ? $video->person_shown_reason : null,
                'at' => $video->person_shown_at->toIso8601ZuluString(),
                // The same harm under another title. Staff decide about each one; nothing goes by itself (decision 18).
                'stillLive' => array_map(self::other(...), KnownFilm::stillLive($video)),
            ],
            // Nobody looked at a company film before it was seen; about a doctor's film the approval page says it.
            'sameFilm' => array_map(fn (array $one): array => ['what' => $one['what'], ...self::other($one['video'])], $stopped),
            // Which film a doctor tries now is the doctor's own until the video is sent.
            'sameFilmTakenOffAt' => $isOpen ? KnownFilm::takenOffHere($video, isLastShown: $video->status === 'unpublished' && ReviewPage::wasTakenOff($video))?->toIso8601ZuluString() : null,
            'rounds' => $decides ? self::rounds($rounds, $names, $rounds === [] ? [] : KnownFilm::roundsOfFilm($video)) : null,
            'actions' => $this->actions($video, $staff, $upload, in_array('person_shown', array_column($stopped, 'what'), true)),
        ];
    }

    /**
     * @param  array<array-key, HealthVideoReview>  $rounds
     * @param  array<string, string>  $names
     * @param  list<string>  $ofThisFilm  the rounds about the film that is in the video now
     * @return list<array{decision: string, by: string|null, at: string, isSameFilm: bool, note: string|null}>
     */
    public static function rounds(array $rounds, array $names, array $ofThisFilm): array
    {
        return array_values(array_map(fn (HealthVideoReview $round): array => [
            'decision' => $round->decision, 'by' => $names[$round->reviewer_id] ?? null, 'at' => $round->decided_at->toIso8601ZuluString(),
            'isSameFilm' => in_array($round->id, $ofThisFilm, true), 'note' => $round->note,
        ], $rounds));
    }

    /**
     * Who took a video off. Nobody: the server did, when the doctor had left.
     *
     * @param  array<string, string>  $names
     */
    public static function by(?string $userId, array $names): ?string
    {
        return $userId === null || $userId === SystemActor::ID ? Words::get('admin_settings.system_actor') : ($names[$userId] ?? null);
    }

    /** @return array{title: string|null, href: string} no title while its doctor works on it (decision 32) */
    public static function other(HealthVideo $video): array
    {
        return ['title' => $video->isOpenToStaff() ? $video->title : null, 'href' => VideoSide::Company->to($video->id)];
    }

    /**
     * @param  array{open: string, state: string, piece: string, complete: string}|null  $upload
     * @param  bool  $isClosedFilm  another video with this very film was marked
     * @return array<string, mixed>
     */
    private function actions(HealthVideo $video, User $staff, ?array $upload, bool $isClosedFilm): array
    {
        $run = $video->status === 'processing' ? FilmPage::run($video) : null;
        $mayChange = $this->mayChange($video, $staff);
        $moderates = $staff->can('moderate', $video);
        $isCompany = $video->publisher_type === 'company';
        $on = fn (bool $may, string $what = ''): ?string => $may ? VideoSide::Company->to($video->id, $what) : null;

        return [
            'back' => VideoSide::Company->list(),
            'history' => $on($staff->can('readHistory', $video), 'history'),
            'review' => $video->status === 'in_review' && $staff->can('decide', $video) ? ReviewPage::href($video->id) : null,
            'save' => $on($mayChange),
            'upload' => $upload,
            'promises' => $upload === null ? null : ['wordingVersion' => VideoPromises::VERSION, 'items' => MyVideoPages::promises()],
            'anotherFilm' => $on($mayChange && $this->forms->hasFilmToThrowAway($video), 'another-film'),
            'cover' => $on($mayChange, 'cover'),
            'captions' => $on($mayChange, 'captions'),
            'filmCover' => $on($mayChange && MyVideoPages::hasOwnCover($video), 'cover'),
            'removeCaptions' => $on($mayChange && $video->caption_file_id !== null, 'captions'),
            'website' => $on($staff->can(VideoKeys::EDIT_WEBSITE) && $video->status === 'published', 'public'),
            'tryAgain' => $on($moderates && $video->status === 'failed' && $video->fail_code !== FailCode::FilmClosed->value && $video->source_file_id !== null && $video->source_removed_at === null, 'run/try-again'),
            'giveUp' => $on($moderates && $run !== null, 'run/give-up'),
            'unpublish' => $on($moderates && $video->status === 'published', 'unpublish'),
            'markPersonShown' => $on($moderates && ShownPerson::mayBeSaidOf($video), 'person-shown'),
            'publishAgain' => $on($moderates && $isCompany && $video->status === 'unpublished' && ! $video->isFilmGone() && ! $isClosedFilm, 'publish-again'),
            'remove' => $on($mayChange && $video->published_at === null && ($run === null || ! in_array($run->status, HealthVideoRun::UNFINISHED, true))),
        ];
    }

    private function mayChange(HealthVideo $video, User $staff): bool
    {
        return ! $video->isFilmGone() && $staff->can('changeCompany', $video);
    }

    private function mayUpload(HealthVideo $video, User $staff): bool
    {
        return MyVideoPages::takesFilm($video) && $this->mayChange($video, $staff);
    }

    /** @return array{href: string, waiting: int, oldestAt: string|null} */
    private static function review(): array
    {
        $waiting = VideosThatWait::query();
        $oldest = (clone $waiting)->orderBy('submitted_at')->orderBy('id')->first();

        return ['href' => PublicUrl::to('/admin/videos/review'), 'waiting' => $waiting->count(), 'oldestAt' => $oldest?->submitted_at?->toIso8601ZuluString()];
    }

    /** @param  Builder<covariant Model>  $query */
    private static function publisherFilter(Builder $query, string $publisher): void
    {
        if (! in_array($publisher, ['doctor', 'company'], true)) {
            throw InvalidListQuery::filter('publisher', 'Send doctor or company.');
        }
        $query->where('publisher_type', $publisher);
    }

    /**
     * A doctor's video that was not sent is not found by its topic: the answer would tell it (decision 32).
     *
     * @param  Builder<covariant Model>  $query
     */
    private static function topicFilter(Builder $query, string $topicId): void
    {
        if (! Str::isUuid($topicId)) {
            throw InvalidListQuery::filter('topic', 'There is no such topic.');
        }
        $query->whereIn('id', HealthVideo::query()->openToStaff()->where('topic_id', $topicId)->select('id'));
    }
}
