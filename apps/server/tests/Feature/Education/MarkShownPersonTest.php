<?php

declare(strict_types=1);

use App\Core\Files\Models\StoredFile;
use App\Modules\Accounts\Models\LegalHold;
use App\Modules\Education\Actions\Staff\MarkShownPerson;
use App\Modules\Education\Jobs\RemoveShownFilmsJob;
use App\Modules\Education\Models\HealthVideo;
use App\Modules\Education\Models\HealthVideoStatement;
use App\Modules\Education\Support\FilmRemoval;
use App\Modules\Education\Support\ShownPerson;
use App\Modules\Education\Support\VideoFiles;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoPromises;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\ApplicationErasureFixtures;
use Tests\Support\VideoFixtures;

/*
 * "A person is shown who may not be shown", said about a video that is off already (plan-WP-23 decision 31): the doctor took it off
 * alone, or staff learned it later. POST /admin/videos/{video}/person-shown.
 */

beforeEach(function (): void {
    VideoFixtures::boot();
    Queue::fake();
    $this->doctor = VideoFixtures::doctor();
    $this->login = VideoFixtures::login($this->doctor);
});

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

const MARK_REASON = 'A patient on the ward is in the picture.';

/** @param array<string, mixed> $body @param array<string, string> $headers */
function markShown(HealthVideo $video, array $body = [], array $headers = []): int
{
    return VideoFixtures::send('POST', "/admin/videos/{$video->id}/person-shown", $body, $headers)->getStatusCode();
}

function markShownAudits(HealthVideo $video): int
{
    return DB::table('audit_logs')->where('subject_id', $video->id)->where('action', 'video.person_shown')->count();
}

it('marks a video of a doctor that is off, tells the doctor once, and sends the files away', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    VideoFixtures::onAdmin('ML');

    expect(markShown($video, ['reason' => '  '.MARK_REASON.' '], ['If-Match' => VideoFixtures::version($video)]))->toBe(303);

    $video->refresh();
    expect($video->status)->toBe($state)
        ->and($video->person_shown_at)->not->toBeNull()
        ->and($video->person_shown_reason)->toBe(MARK_REASON)
        ->and($video->isFilmGone())->toBeTrue()
        ->and($this->login->can('watchOwn', $video))->toBeFalse()
        ->and(markShownAudits($video))->toBe(1)
        // The words stand in the row, not in the audit, which nobody can clean.
        ->and((string) json_encode(DB::table('audit_logs')->where('subject_id', $video->id)->get()))->not->toContain('ward')
        ->and(VideoFixtures::notices($this->login, VideoNotices::TAKEN_OFF))->toBe(1);
    Queue::assertPushedOn('media', RemoveShownFilmsJob::class);
})->with(['rejected', 'unpublished']);

it('is done once when it is sent twice, also with the page as it was', function (): void {
    $video = VideoFixtures::video($this->doctor, 'unpublished');
    $body = ['reason' => MARK_REASON, 'version' => VideoFixtures::version($video)];
    VideoFixtures::onAdmin('ML');

    expect(markShown($video, $body))->toBe(303);
    $marked = $video->refresh()->person_shown_at;
    expect(markShown($video, ['reason' => 'Another reason'] + $body))->toBe(303);

    $video->refresh();
    expect($video->person_shown_at)->toEqual($marked)
        ->and($video->person_shown_reason)->toBe(MARK_REASON)
        ->and(markShownAudits($video))->toBe(1)
        ->and(VideoFixtures::notices($this->login, VideoNotices::TAKEN_OFF))->toBe(1);
    Queue::assertPushedTimes(RemoveShownFilmsJob::class, 1);
});

it('refuses an old page, no version, and a reason that is too short or too long', function (): void {
    $video = VideoFixtures::video($this->doctor, 'unpublished');
    $old = VideoFixtures::version($video);
    DB::table('health_videos')->where('id', $video->id)->update(['title' => 'Other words']);
    $now = VideoFixtures::version($video);
    VideoFixtures::onAdmin('ML');

    expect(markShown($video, ['reason' => MARK_REASON], ['If-Match' => $old]))->toBe(412)
        ->and(markShown($video, ['reason' => MARK_REASON, 'version' => $old]))->toBe(409)
        ->and(markShown($video, ['reason' => MARK_REASON]))->toBe(409)
        ->and(markShown($video, ['version' => $now]))->toBe(422)
        ->and(markShown($video, ['reason' => ' abc ', 'version' => $now]))->toBe(422)
        ->and(markShown($video, ['reason' => str_repeat('a', 501), 'version' => $now]))->toBe(422)
        ->and($video->refresh()->person_shown_at)->toBeNull();
    Queue::assertNothingPushed();
});

it('takes a reason of several lines, and none with signs nobody sees', function (string $reason, int $status): void {
    $video = VideoFixtures::video($this->doctor, 'unpublished');
    VideoFixtures::onAdmin('ML');

    expect(markShown($video, ['reason' => $reason, 'version' => VideoFixtures::version($video)]))->toBe($status)
        ->and($video->refresh()->person_shown_reason)->toBe($status === 303 ? $reason : null)
        ->and($video->person_shown_at !== null)->toBe($status === 303);
})->with([
    'two lines' => ["A patient is shown\nin bed 4", 303],
    'a NUL, where the database would cut the text' => ["A pat\u{0000}ient is shown", 422],
    'a sign that turns the direction' => ["A patient \u{202E}nwohs si", 422],
    'a control sign' => ["A patient\u{0007} is shown", 422],
]);

it('refuses a video that is not off, with one code', function (string $state): void {
    $video = VideoFixtures::video($this->doctor, $state);
    VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$video->id}/person-shown", ['reason' => MARK_REASON, 'version' => VideoFixtures::version($video)])
        ->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect($video->refresh()->person_shown_at)->toBeNull();
})->with(['draft', 'failed', 'ready', 'in_review', 'published']);

it('marks a film that was sent before while the doctor has it back, and sends the video back with it', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    VideoFixtures::promise($video);
    $lead = VideoFixtures::onAdmin('ML');
    // The doctor's own again (decision 32): the staff see no title and no film, and can still close it.
    expect($lead->can('readContent', $video))->toBeFalse()->and($lead->can('watch', $video))->toBeFalse();

    expect(markShown($video, ['reason' => MARK_REASON], ['If-Match' => VideoFixtures::version($video)]))->toBe(303);

    $video->refresh();
    $audit = DB::table('audit_logs')->where('subject_id', $video->id)->where('action', 'video.person_shown')->sole();
    expect($video->status)->toBe('rejected')
        ->and($video->person_shown_reason)->toBe(MARK_REASON)
        // No reviewer said it: the note and the names of a review stay empty.
        ->and([$video->review_note, $video->reviewed_by, $video->reviewed_at])->toBe([null, null, null])
        ->and($this->login->can('watchOwn', $video))->toBeFalse()
        ->and(json_decode((string) $audit->before, true)['status'])->toBe('ready')
        ->and(json_decode((string) $audit->after, true)['status'])->toBe('rejected')
        ->and(VideoFixtures::notices($this->login, VideoNotices::TAKEN_OFF))->toBe(1);
    Queue::assertPushedOn('media', RemoveShownFilmsJob::class);

    app()->call([new RemoveShownFilmsJob, 'handle']);
    expect($video->refresh()->files_removed_at)->not->toBeNull();
});

it('leaves a film alone that was never sent, also when another film of the same video was', function (): void {
    $video = VideoFixtures::video($this->doctor, 'ready');
    HealthVideoStatement::query()->create(['video_id' => $video->id, 'user_id' => $video->uploaded_by, 'source_file_id' => VideoFixtures::file(),
        'wording_version' => VideoPromises::VERSION, 'accepted_at' => now()]);
    VideoFixtures::onAdmin('ML');

    VideoFixtures::send('POST', "/admin/videos/{$video->id}/person-shown", ['reason' => MARK_REASON, 'version' => VideoFixtures::version($video)])
        ->assertStatus(409)->assertJsonPath('code', 'video_state_changed');
    expect($video->refresh()->person_shown_at)->toBeNull()->and($video->status)->toBe('ready');
});

it('has one answer to "may it be said of this video", for the button and for the Action', function (): void {
    foreach (['draft', 'failed', 'ready', 'in_review', 'published'] as $state) {
        expect([$state, ShownPerson::mayBeSaidOf(VideoFixtures::video($this->doctor, $state))])->toBe([$state, false]);
    }
    foreach (['rejected', 'unpublished'] as $state) {
        expect([$state, ShownPerson::mayBeSaidOf(VideoFixtures::video($this->doctor, $state))])->toBe([$state, true]);
    }
    $video = VideoFixtures::video($this->doctor, 'ready');
    VideoFixtures::promise($video);
    expect(ShownPerson::mayBeSaidOf($video))->toBeTrue();

    DB::transaction(fn () => app(ShownPerson::class)->mark($video, MARK_REASON));
    expect(ShownPerson::mayBeSaidOf($video->refresh()))->toBeFalse();
});

it('is for whoever may take the video off: a content editor has the company videos', function (): void {
    $doctors = VideoFixtures::video($this->doctor, 'unpublished');
    $companys = VideoFixtures::company('unpublished');
    VideoFixtures::onAdmin('CE');

    expect(markShown($doctors, ['reason' => MARK_REASON, 'version' => VideoFixtures::version($doctors)]))->toBe(404)
        // Not there before anything else is said about the form.
        ->and(markShown($doctors))->toBe(404)
        ->and(markShown($companys, ['reason' => MARK_REASON, 'version' => VideoFixtures::version($companys)]))->toBe(303)
        ->and($companys->refresh()->person_shown_at)->not->toBeNull()
        ->and($doctors->refresh()->person_shown_at)->toBeNull();

    VideoFixtures::onAdmin('OPS');
    expect(markShown($companys, ['reason' => MARK_REASON]))->toBe(403);
});

it('closes the film under a legal hold as well, and keeps its files', function (): void {
    $video = VideoFixtures::video($this->doctor, 'unpublished');
    $patient = ApplicationErasureFixtures::patientWithTheNumberOf($this->login);
    LegalHold::factory()->create(['person_id' => DB::table('persons')->where('user_id', $patient->id)->value('id')]);
    $lead = VideoFixtures::onAdmin('ML');
    app(MarkShownPerson::class)->handle($lead, $video->id, MARK_REASON, VideoFixtures::version($video));

    app()->call([new RemoveShownFilmsJob, 'handle']);

    $files = app(VideoFiles::class)->ofFilm($video->refresh());
    expect($this->login->can('watchOwn', $video))->toBeFalse()
        ->and($lead->can('watch', $video))->toBeFalse()
        ->and($files)->toHaveCount(3)
        ->and(StoredFile::query()->whereIn('id', $files)->whereNotNull('deleted_at')->count())->toBe(0);
});

it('still marks a video whose files the clean-up took meanwhile, with the page as it was', function (): void {
    $video = VideoFixtures::video($this->doctor, 'rejected');
    $version = VideoFixtures::version($video);
    expect(app(FilmRemoval::class)->remove($video->id, 'unused', fn (): bool => true))->toBeTrue()
        ->and(VideoFixtures::version($video))->not->toBe($version);
    VideoFixtures::onAdmin('ML');

    expect(markShown($video, ['reason' => MARK_REASON, 'version' => $version]))->toBe(303)
        ->and($video->refresh()->person_shown_at)->not->toBeNull()
        ->and($video->files_removed_at)->not->toBeNull();
});
