<?php

declare(strict_types=1);

use App\Modules\Education\Actions\Upload\EndUpload;
use App\Modules\Education\Models\HealthVideoUpload;
use App\Modules\Education\Support\VideoNotices;
use App\Modules\Education\Support\VideoStates;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\AccessFixtures;
use Tests\Support\VideoFixtures;
use Tests\Support\VideoPagesContract;

/*
 * What the four groups of WP-23a call from each other: the notices, the end of an upload, the fixtures and the contracts of the
 * pages. Each works from the first day, so that no group waits for another one.
 */

beforeEach(fn () => VideoFixtures::boot());

afterEach(fn () => File::deleteDirectory(config()->string('core.films.folder')));

it('tells the doctor of the video, with the id and nothing else, and nobody about a company video', function (string $template): void {
    $doctor = VideoFixtures::doctor();
    $video = VideoFixtures::video($doctor, 'ready');
    $company = VideoFixtures::company('published');

    VideoNotices::toDoctor($video, $template);
    VideoNotices::toDoctor($company, $template);

    expect(VideoFixtures::notices(VideoFixtures::login($doctor), $template))->toBe(1)
        ->and(DB::table('notifications')->where('template_key', $template)->count())->toBe(1)
        ->and(json_decode((string) DB::table('notifications')->where('template_key', $template)->value('data'), true))->toEqualCanonicalizing(['type' => 'health_video', 'id' => $video->id]);
})->with(['doctor.video_ready', 'doctor.video_failed', 'doctor.video_approved', 'doctor.video_sent_back', 'doctor.video_taken_off']);

it('tells every member of staff who may decide, and no other', function (): void {
    [$lead, $editor] = [AccessFixtures::staff(['ML']), AccessFixtures::staff(['CE'])];

    VideoNotices::toReviewers(VideoFixtures::video(VideoFixtures::doctor(), 'in_review'));

    expect([VideoFixtures::notices($lead, VideoNotices::WAITING), VideoFixtures::notices($editor, VideoNotices::WAITING)])->toBe([1, 0]);
});

it('sends nothing when the change is rolled back', function (): void {
    $doctor = VideoFixtures::doctor();
    DB::beginTransaction();
    VideoNotices::toDoctor(VideoFixtures::video($doctor, 'ready'), VideoNotices::READY);
    DB::rollBack();

    expect(VideoFixtures::notices(VideoFixtures::login($doctor), VideoNotices::READY))->toBe(0);
});

it('ends the upload that is under way and leaves the ones before alone', function (): void {
    $video = VideoFixtures::withoutFilm(VideoFixtures::doctor());
    $used = VideoFixtures::upload($video, status: 'used');
    $open = VideoFixtures::upload($video, over: ['waiting_since' => now()]);
    VideoFixtures::pieces($open, 1, 3);

    app(EndUpload::class)->ofVideo($video->id);
    app(EndUpload::class)->ofVideo($video->id);

    expect([$used->refresh()->status, $open->refresh()->status, $open->waiting_since])->toBe(['used', 'ended', null]);
});

it('cuts a film into the pieces the fixtures count with', function (): void {
    expect(HealthVideoUpload::PIECE_BYTES)->toBe(VideoFixtures::PIECE);
});

it('has fixtures for every state, a run in every state, a promise and a review', function (): void {
    $doctor = VideoFixtures::doctor();
    foreach (VideoStates::ALL as $state) {
        expect(VideoFixtures::video($doctor, $state)->status)->toBe($state);
    }
    foreach (['waiting', 'cutting', 'done', 'failed'] as $status) {
        expect(VideoFixtures::run(VideoFixtures::video($doctor, 'processing'), $status)->status)->toBe($status);
    }
    $video = VideoFixtures::video($doctor, 'in_review');
    expect(VideoFixtures::promise($video)->source_file_id)->toBe($video->source_file_id)
        ->and(VideoFixtures::review($video, 'sent_back')->decision)->toBe('sent_back');
});

it('reads the contract of every page, and says what does not fit', function (): void {
    expect(VideoPagesContract::components())->toBe(['console/videos/index', 'console/videos/edit',
        'admin/videos/index', 'admin/videos/show', 'admin/videos/review', 'admin/videos/topics', 'admin/videos/reports', 'patient/videos/index', 'patient/videos/show'])
        ->and(VideoPagesContract::typeMismatches('VideoPlay', ['standard' => '/a', 'lowData' => '/b']))->toBe([])
        ->and(VideoPagesContract::typeMismatches('VideoPlay', ['standard' => '/a', 'expiresAt' => 'x']))->toBe(['VideoPlay: missing lowData', 'VideoPlay: extra expiresAt'])
        ->and(VideoPagesContract::mismatches('admin/videos/topics', ['topics' => [['key' => 'x']], 'actions' => ['create' => '/', 'back' => '/']]))
        ->toContain('VideoTopicsPageProps.topics[0]: missing save');
});
