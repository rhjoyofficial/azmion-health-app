<?php

declare(strict_types=1);

use App\Core\Files\FileStore;
use App\Core\Files\Models\StoredFile;
use App\Core\Files\ObjectPath;
use App\Core\Ids\SystemActor;
use App\Models\User;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Education\Actions\StoreVideoCover;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoReport;
use App\Modules\Education\Policies\HealthVideoPolicy;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoFiles;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\AccessFixtures;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\ContentFixtures;
use Tests\Support\VideoFixtures;

/*
 * A film that shows a person who may not be shown (plan-WP-23 decision 31): from the mark on nobody plays it, its files go after the
 * commit and again every hour until they are gone, the row and the proof stay, an open report does not hold it and a legal hold
 * does. Real Garage S3 for the cover and the subtitles, test buckets only.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::login($this->doctor);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

/** Marks the video as the answer of the staff does, without running the job. */
function shownPersonMark(HealthVideo $video): HealthVideo
{
    Queue::fake();
    DB::transaction(fn () => app(ShownPerson::class)->mark($video));

    return $video->refresh();
}

function shownPersonRemove(): void
{
    app()->call([new RemoveShownFilmsJob, 'handle']);
}

/** @param list<string> $ids */
function shownPersonLive(array $ids): int
{
    return StoredFile::query()->whereIn('id', $ids)->whereNull('deleted_at')->count();
}

/** @return list<string> what this person may still see or play of the film */
function shownPersonSees(User $user, HealthVideo $video): array
{
    return array_values(array_filter(['watchOwn', 'watch', 'seeCover'], fn (string $ability): bool => $user->can($ability, $video)));
}

it('closes the film for the doctor and the staff at the mark, before a file is gone', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    $lead = AccessFixtures::staff(['ML']);
    expect(shownPersonSees($this->login, $video))->toBe(['watchOwn'])
        ->and(shownPersonSees($lead, $video))->toBe(['watch', 'seeCover']);

    shownPersonMark($video);

    expect($video->isFilmGone())->toBeTrue()
        ->and($video->files_removed_at)->toBeNull()
        ->and(shownPersonSees($this->login, $video))->toBe([])
        ->and(shownPersonSees($lead, $video))->toBe([])
        // The page stays: the doctor reads why.
        ->and($this->login->can('viewOwn', $video))->toBeTrue()
        ->and($lead->can('readContent', $video))->toBeTrue()
        ->and(DB::table('audit_logs')->where('subject_id', $video->id)->where('action', 'video.person_shown')->count())->toBe(1);
})->with(['rejected', 'unpublished']);

it('closes a company film too', function (): void {
    $video = shownPersonMark(VideoFixtures::company('unpublished'));

    expect(shownPersonSees(AccessFixtures::staff(['CE']), $video))->toBe([]);
});

it('knows every ability that opens a film', function (): void {
    // A new ability that lets somebody play or see the film belongs into shownPersonSees().
    expect(HealthVideoPolicy::ABILITIES)->toBe([
        'viewOwn', 'watchOwn', 'changeOwn', 'view', 'readContent', 'readHistory', 'seeCover', 'changeCompany', 'moderate', 'decide', 'watch',
    ]);
});

it('lets nobody change a marked video or bring it back, with words', function (): void {
    $video = shownPersonMark(VideoFixtures::video($this->doctor, 'rejected'));

    expect(VideoFixtures::refusal(fn () => VideoStates::assertChangeable($video)))->toBe('film_gone')
        ->and(VideoFixtures::refusal(fn () => VideoStates::assertMove($video, 'ready')))->toBe('film_gone')
        ->and(VideoFixtures::refusal(fn () => VideoStates::assertMove($video, 'draft')))->toBe('film_gone');
});

it('sends the job when the mark is written, and not when it was rolled back', function (): void {
    Queue::fake();
    $video = VideoFixtures::video($this->doctor, 'rejected');

    DB::beginTransaction();
    app(ShownPerson::class)->mark($video);
    Queue::assertNothingPushed();
    DB::rollBack();
    Queue::assertNothingPushed();

    DB::transaction(fn () => app(ShownPerson::class)->mark($video->refresh()));
    Queue::assertPushedOn('media', RemoveShownFilmsJob::class);
});

it('removes every file, keeps the row, the proof and the SHA-256, and does nothing the second time', function (): void {
    $cover = app(StoreVideoCover::class)->handle('0194b3a0-0000-7000-8000-0000000000aa', ContentFixtures::png(1280, 720), SystemActor::ID);
    $captions = app(FileStore::class)->storeGenerated(ObjectPath::healthVideoCaptions('0194b3a0-0000-7000-8000-0000000000aa'), "WEBVTT\n", 'text/vtt');
    $video = VideoFixtures::video($this->doctor, 'rejected', ['cover_file_id' => $cover->id, 'caption_file_id' => $captions->id]);
    VideoFixtures::promise($video);
    // A piece the clean-up after the upload could not delete.
    $pieces = VideoFixtures::pieces(VideoFixtures::upload($video, status: 'used'), 2);
    HealthVideoReport::factory()->create(['video_id' => $video->id]);
    $files = [...app(VideoFiles::class)->ofFilm($video), ...array_values($pieces)];
    $sha = DB::scalar("SELECT encode(sha256, 'hex') FROM files WHERE id = ?", [$video->source_file_id]);
    expect(count($files))->toBe(8)->and(shownPersonLive($files))->toBe(8);

    shownPersonMark($video);
    expect(shownPersonLive($files))->toBe(8);
    shownPersonRemove();

    $video->refresh();
    expect(shownPersonLive($files))->toBe(0)
        ->and($video->status)->toBe('rejected')
        ->and($video->files_removed_at)->not->toBeNull()
        ->and($video->source_removed_at)->not->toBeNull()
        ->and($video->cover_file_id)->toBeNull()
        ->and($video->caption_file_id)->toBeNull()
        ->and($video->renditions()->count())->toBe(0)
        ->and($video->statements()->count())->toBe(1)
        ->and($video->reviews()->sole()->source_file_id)->toBe($video->source_file_id)
        ->and(DB::scalar("SELECT encode(sha256, 'hex') FROM files WHERE id = ?", [$video->source_file_id]))->toBe($sha)
        ->and($video->reports()->where('status', 'open')->count())->toBe(1);

    $rows = DB::table('audit_logs')->count();
    shownPersonRemove();
    expect(DB::table('audit_logs')->count())->toBe($rows)
        ->and(DB::table('audit_logs')->where('subject_id', $video->id)->where('action', 'video.files_removed')->count())->toBe(1);
});

it('touches no film without the mark', function (): void {
    $video = VideoFixtures::video($this->doctor, 'rejected');
    shownPersonRemove();

    expect(shownPersonLive(app(VideoFiles::class)->ofFilm($video)))->toBe(3)
        ->and($video->refresh()->files_removed_at)->toBeNull();
});

it('waits for a legal hold on the person behind the number of the uploader, and goes on when it ends', function (): void {
    $video = VideoFixtures::video($this->doctor, 'unpublished');
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($this->login);
    $hold = LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);
    $files = app(VideoFiles::class)->ofFilm($video);
    shownPersonMark($video);

    shownPersonRemove();
    expect(shownPersonLive($files))->toBe(3)
        ->and($video->refresh()->files_removed_at)->toBeNull()
        // Kept, and still seen by nobody.
        ->and(shownPersonSees($this->login, $video))->toBe([]);

    $hold->forceFill(['released_at' => now(), 'released_by' => $hold->placed_by, 'release_reason' => 'The court has closed the case.'])->save();
    shownPersonRemove();
    expect(shownPersonLive($files))->toBe(0)
        ->and($video->refresh()->files_removed_at)->not->toBeNull();
});

it('reports a film the store cannot remove, goes on with the others, and tries it again', function (): void {
    $broken = VideoFixtures::video($this->doctor, 'rejected');
    $fine = VideoFixtures::video($this->doctor, 'unpublished');
    shownPersonMark($broken);
    shownPersonMark($fine);
    Exceptions::fake();
    $isDown = true;
    DB::listen(function (QueryExecuted $query) use ($broken, &$isDown): void {
        if ($isDown && str_starts_with($query->sql, 'update "files"') && in_array($broken->source_file_id, $query->bindings, true)) {
            throw new RuntimeException('the storage is down');
        }
    });

    shownPersonRemove();
    expect($broken->refresh()->files_removed_at)->toBeNull()
        ->and($broken->renditions()->count())->toBe(2)
        ->and($fine->refresh()->files_removed_at)->not->toBeNull();
    Exceptions::assertReported(fn (RuntimeException $failed): bool => $failed->getMessage() === 'the storage is down');

    $isDown = false;
    shownPersonRemove();
    expect($broken->refresh()->files_removed_at)->not->toBeNull();
});

it('runs every hour besides', function (): void {
    $events = collect(app(Schedule::class)->events())->filter(fn (Event $event): bool => $event->description === RemoveShownFilmsJob::class)->values();

    expect($events)->toHaveCount(1)
        ->and($events[0]->expression)->toBe('20 * * * *')
        ->and($events[0]->withoutOverlapping)->toBeTrue();
});
